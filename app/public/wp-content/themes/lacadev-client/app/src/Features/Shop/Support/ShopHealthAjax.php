<?php

/**
 * AJAX chỉ đọc thử kết nối báo giá trực tiếp tới từng hãng vận chuyển API.
 *
 * - Endpoint: `wp_ajax_lix_shop_health_test`.
 * - Bắt buộc `current_user_can('manage_woocommerce')` và `check_ajax_referer('lix_shop_health', 'nonce', false)`.
 * - Giới hạn 1 lần / hãng / 30 giây / user (transient).
 * - Gọi trực tiếp `$carrier->quote(LixPackage)` với gói mẫu dựng từ cài đặt kho (KHÔNG qua cache
 *   của shipping method, KHÔNG tạo vận đơn, KHÔNG thay đổi trạng thái cầu dao bằng tay).
 * - Thông báo lỗi được làm sạch, xoá mọi secret/header xác thực và cắt ≤ 200 ký tự.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Carriers\DhlClient;
use App\Features\Shop\Shipping\Carriers\UpsClient;
use App\Features\Shop\Shipping\Carriers\VtpClient;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\PackageBuilder;
use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

class ShopHealthAjax
{
    public const AJAX_ACTION = 'lix_shop_health_test';
    public const NONCE_ACTION = 'lix_shop_health';
    public const RATE_LIMIT_TTL = 30;
    public const GROUP = 'lix-shop';

    public function __construct()
    {
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'handleAjax']);
    }

    /**
     * Handler WordPress AJAX `lix_shop_health_test`.
     */
    public function handleAjax(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(
                [
                    'ok'      => false,
                    'ms'      => 0,
                    'message' => __('Bạn không có quyền thực hiện thao tác này.', 'laca'),
                ],
                403
            );
        }

        if (!check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(
                [
                    'ok'      => false,
                    'ms'      => 0,
                    'message' => __('Phiên làm việc đã hết hạn, vui lòng tải lại trang rồi thử lại.', 'laca'),
                ],
                403
            );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Đã xác thực nonce bằng check_ajax_referer ở trên.
        $carrier_id = isset($_POST['carrier']) ? sanitize_key(wp_unslash((string) $_POST['carrier'])) : '';
        $result = self::runTest($carrier_id, get_current_user_id());

        $http_status = (int) ($result['http_status'] ?? 200);
        unset($result['http_status']);

        if (!empty($result['ok'])) {
            wp_send_json_success($result, 200);
        }

        wp_send_json_error($result, $http_status);
    }

    /**
     * Thực thi kiểm tra kết nối chỉ đọc cho 1 hãng (tách riêng để kiểm thử độc lập).
     *
     * @return array<string, mixed>
     */
    public static function runTest(string $carrier_id, int $user_id = 0): array
    {
        $slug = sanitize_key($carrier_id);
        $carrier = CarrierRegistry::getApiCarrier($slug);
        if (!$carrier instanceof Carrier) {
            return [
                'ok'          => false,
                'ms'          => 0,
                'message'     => __('Hãng vận chuyển không hợp lệ hoặc không hỗ trợ kiểm tra kết nối.', 'laca'),
                'http_status' => 400,
            ];
        }

        if (!self::isCarrierEnabled($slug)) {
            return [
                'ok'          => false,
                'ms'          => 0,
                'message'     => __('Hãng vận chuyển này đang tắt trong cài đặt.', 'laca'),
                'http_status' => 400,
            ];
        }

        $rl_key = self::rateLimitKey($slug, $user_id > 0 ? $user_id : get_current_user_id());
        if (get_transient($rl_key)) {
            return [
                'ok'          => false,
                'ms'          => 0,
                'message'     => __('Vui lòng đợi 30 giây trước khi thử kết nối lại hãng này.', 'laca'),
                'http_status' => 429,
            ];
        }

        set_transient($rl_key, time(), self::RATE_LIMIT_TTL);

        // Kiểm tra cầu dao trước khi gọi (không reset hay bật thủ công).
        if (self::isCircuitOpen($slug)) {
            $msg = __('Cầu dao kết nối của hãng đang bật do lỗi mạng/máy chủ gần đây — hệ thống sẽ tự thử lại sau tối đa 5 phút.', 'laca');
            self::logResult($slug, false, 0, $msg);

            return [
                'ok'          => false,
                'ms'          => 0,
                'message'     => $msg,
                'http_status' => 200,
            ];
        }

        if (!$carrier->isReady()) {
            $msg = __('Hãng chưa cấu hình đủ thông tin (khoá API, kho gửi hoặc tỷ giá) nên chưa thể thử kết nối.', 'laca');
            self::logResult($slug, false, 0, $msg);

            return [
                'ok'          => false,
                'ms'          => 0,
                'message'     => $msg,
                'http_status' => 200,
            ];
        }

        $package = self::buildSamplePackage($slug);
        $last_http_code = 0;
        $last_http_error = '';

        $debug_listener = static function ($response) use (&$last_http_code, &$last_http_error): void {
            if (is_wp_error($response)) {
                $last_http_code = 0;
                $last_http_error = $response->get_error_message();
                return;
            }
            if (is_array($response)) {
                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code >= 400 || $last_http_code === 0) {
                    $last_http_code = $code;
                    $msg = (string) wp_remote_retrieve_response_message($response);
                    if ($code >= 400) {
                        $last_http_error = $msg;
                    }
                }
            }
        };

        $started = microtime(true);
        $rates = [];
        $thrown_message = '';

        add_action('http_api_debug', $debug_listener, 10, 1);
        try {
            $rates = $carrier->quote($package);
        } catch (Throwable $e) {
            $thrown_message = $e->getMessage();
        } finally {
            remove_action('http_api_debug', $debug_listener, 10);
        }

        $elapsed_ms = (int) round((microtime(true) - $started) * 1000);

        if (is_array($rates) && !empty($rates)) {
            $min_cost = null;
            foreach ($rates as $rate) {
                if ($rate instanceof Rate) {
                    if ($min_cost === null || $rate->cost < $min_cost) {
                        $min_cost = $rate->cost;
                    }
                }
            }

            $count = count($rates);
            $min_val = $min_cost ?? 0;
            $formatted_min = self::formatPriceText($min_val);
            $summary_text = sprintf(
                /* translators: 1: số gói cước trả về, 2: giá cước thấp nhất đã định dạng */
                _n(
                    'Trả về %1$d gói cước (thấp nhất: %2$s).',
                    'Trả về %1$d gói cước (thấp nhất: %2$s).',
                    $count,
                    'laca'
                ),
                $count,
                $formatted_min
            );

            self::logResult($slug, true, $elapsed_ms, sprintf('rates=%d min=%d', $count, $min_val));

            return [
                'ok'          => true,
                'ms'          => $elapsed_ms,
                'rates'       => [
                    'count'              => $count,
                    'min_cost'           => $min_val,
                    'min_cost_formatted' => $formatted_min,
                    'summary'            => $summary_text,
                ],
                'message'     => $summary_text,
                'http_status' => 200,
            ];
        }

        // Không nhận được gói cước → tổng hợp lý do đã làm sạch.
        if (self::isCircuitOpen($slug)) {
            $raw_err = $last_http_code >= 500
                ? sprintf(
                    /* translators: %d: mã lỗi HTTP từ máy chủ hãng */
                    __('Máy chủ hãng trả về lỗi HTTP %d; cầu dao tạm ngắt 5 phút đã bật.', 'laca'),
                    $last_http_code
                )
                : __('Không kết nối được tới máy chủ hãng; cầu dao tạm ngắt 5 phút đã bật.', 'laca');
        } elseif ($thrown_message !== '') {
            $raw_err = $thrown_message;
        } elseif ($last_http_code >= 400) {
            $raw_err = sprintf(
                /* translators: 1: mã lỗi HTTP, 2: mô tả ngắn từ HTTP */
                __('API hãng trả về lỗi HTTP %1$d %2$s.', 'laca'),
                $last_http_code,
                $last_http_error
            );
        } elseif ($last_http_error !== '') {
            $raw_err = $last_http_error;
        } else {
            $raw_err = __('Không nhận được gói cước nào từ hãng cho tuyến mẫu (kiểm tra khoá API, chế độ Sandbox và địa chỉ kho).', 'laca');
        }

        $clean_msg = self::sanitizeErrorMessage($raw_err);
        self::logResult($slug, false, $elapsed_ms, $clean_msg);

        return [
            'ok'          => false,
            'ms'          => $elapsed_ms,
            'message'     => $clean_msg,
            'http_status' => 200,
        ];
    }

    /**
     * Key transient giới hạn tần suất thử kết nối theo hãng & user.
     */
    public static function rateLimitKey(string $carrier_id, int $user_id): string
    {
        return Names::optionPrefix('health_rl_') . absint($user_id) . '_' . sanitize_key($carrier_id);
    }

    /**
     * Làm sạch thông báo lỗi: xoá mọi secret đã cấu hình, header xác thực và cắt tối đa 200 ký tự.
     */
    public static function sanitizeErrorMessage(string $raw): string
    {
        $text = wp_strip_all_tags($raw);
        $text = (string) preg_replace('/\s+/', ' ', trim($text));

        // Xoá các chuỗi xác thực phổ biến (Authorization, Bearer, Basic, Apikey, Token=...).
        $text = (string) preg_replace('/\bAuthorization\s*[:=]\s*\S+(?:\s+\S+)?/i', '[redacted]', $text);
        $text = (string) preg_replace('/\b(Bearer|Basic|Apikey)\s+[A-Za-z0-9._~+\/-]+=*/i', '$1 [redacted]', $text);
        $text = (string) preg_replace('/([?&](?:token|key|secret|api_key)=)[^&\s]+/i', '$1[redacted]', $text);

        // Xoá mọi giá trị secret thật đang cấu hình nếu tình cờ xuất hiện trong lỗi.
        $secrets = [
            ShopSettings::sepayApiKey(),
            ShopSettings::ghnToken(),
            ShopSettings::vtpToken(),
            ShopSettings::vtpPassword(),
            ShopSettings::dhlApiKey(),
            ShopSettings::dhlApiSecret(),
            ShopSettings::upsClientId(),
            ShopSettings::upsClientSecret(),
            (string) get_option(Names::option('ghn_webhook_secret'), ''),
            (string) get_option(Names::option('viettelpost_webhook_secret'), ''),
        ];

        foreach ($secrets as $secret) {
            $s = trim((string) $secret);
            if (strlen($s) >= 4) {
                $text = str_ireplace($s, '[redacted]', $text);
            }
        }

        $text = trim($text);
        if ($text === '') {
            $text = __('Không thể kết nối tới hãng vận chuyển.', 'laca');
        }

        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > 200) {
            $text = rtrim(mb_substr($text, 0, 197, 'UTF-8')) . '…';
        } elseif (strlen($text) > 200) {
            $text = rtrim(substr($text, 0, 197)) . '…';
        }

        return $text;
    }

    /**
     * Dựng gói hàng mẫu chỉ đọc từ cài đặt kho:
     * - Nội địa (`ghn`, `viettelpost`): kho → Hoàn Kiếm, Hà Nội (cố định).
     * - Quốc tế (`dhl`, `ups`): kho → New York 10001, US, 1 kg.
     */
    public static function buildSamplePackage(string $carrier_id): Package
    {
        $length = max(1, absint(ShopSettings::get('ship_box_length_cm', 20)));
        $width = max(1, absint(ShopSettings::get('ship_box_width_cm', 15)));
        $height = max(1, absint(ShopSettings::get('ship_box_height_cm', 10)));

        $is_intl = in_array($carrier_id, ['dhl', 'ups'], true);
        if ($is_intl) {
            $currency = class_exists(Money::class) ? Money::storeCurrency() : 'VND';
            $declared = $currency === 'VND' ? 500000 : 20;

            return new Package(
                1000,
                $length,
                $width,
                $height,
                $declared,
                'Test Customer',
                '+12125550100',
                '350 Fifth Avenue',
                0,
                null,
                '',
                [
                    [
                        'product_id'      => 0,
                        'name'            => 'Roasted Coffee Sample',
                        'qty'             => 1,
                        'weight_g'        => 1000,
                        'has_real_weight' => true,
                        'unit_value'      => $declared,
                        'hs_code'         => PackageBuilder::DEFAULT_HS_CODE,
                        'origin_country'  => PackageBuilder::DEFAULT_ORIGIN_COUNTRY,
                        'description_en'  => 'Roasted Coffee Beans',
                    ],
                ],
                [
                    'to_country'  => 'US',
                    'to_postcode' => '10001',
                    'to_city'     => 'New York',
                    'to_state'    => 'NY',
                    'currency'    => $currency,
                ]
            );
        }

        $item_weight = max(1, absint(ShopSettings::get('ship_default_item_weight_g', 250)));
        $pack_weight = max(0, absint(ShopSettings::get('ship_packaging_weight_g', 100)));
        $weight_g = max(1, $item_weight + $pack_weight);

        return new Package(
            $weight_g,
            $length,
            $width,
            $height,
            200000,
            'Khach thu nghiem',
            '0901234567',
            '1 Trang Tien, Hoan Kiem, Ha Noi',
            201,
            1488,
            '1A0101',
            [
                [
                    'product_id'      => 0,
                    'name'            => 'Sample Package',
                    'qty'             => 1,
                    'weight_g'        => $item_weight,
                    'has_real_weight' => true,
                    'unit_value'      => 200000,
                ],
            ],
            [
                'to_country' => 'VN',
                'to_city'    => 'Ha Noi',
                'currency'   => 'VND',
            ]
        );
    }

    private static function isCarrierEnabled(string $carrier_id): bool
    {
        switch ($carrier_id) {
            case 'ghn':
                return ShopSettings::isGhnEnabled();
            case 'viettelpost':
                return ShopSettings::isVtpEnabled();
            case 'dhl':
                return ShopSettings::isDhlEnabled();
            case 'ups':
                return ShopSettings::isUpsEnabled();
            default:
                return false;
        }
    }

    private static function isCircuitOpen(string $carrier_id): bool
    {
        if ($carrier_id === 'viettelpost' && class_exists(VtpClient::class)) {
            return VtpClient::isCircuitOpen();
        }
        if ($carrier_id === 'dhl' && class_exists(DhlClient::class)) {
            return DhlClient::isCircuitOpen();
        }
        if ($carrier_id === 'ups' && class_exists(UpsClient::class)) {
            return UpsClient::isCircuitOpen();
        }

        return false;
    }

    private static function formatPriceText(int $amount): string
    {
        if (function_exists('wc_price')) {
            return html_entity_decode(
                wp_strip_all_tags(wc_price($amount)),
                ENT_QUOTES,
                'UTF-8'
            );
        }

        return number_format_i18n($amount) . ' VND';
    }

    private static function logResult(string $carrier_id, bool $ok, int $ms, string $summary): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        wc_get_logger()->info(
            sprintf(
                'Health test carrier=%s ok=%s ms=%d detail=%s',
                $carrier_id,
                $ok ? 'yes' : 'no',
                $ms,
                self::sanitizeErrorMessage($summary)
            ),
            ['source' => self::GROUP]
        );
    }
}
