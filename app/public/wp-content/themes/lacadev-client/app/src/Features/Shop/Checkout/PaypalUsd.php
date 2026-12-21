<?php

/**
 * Thu PayPal bằng USD khi cửa hàng tính giá VND (PayPal không nhận VND).
 *
 * Bật bằng setting `lix_shop_paypal_usd_enabled` + tỷ giá `lix_shop_usd_vnd_rate`, và chỉ
 * chạy khi tiền tệ cửa hàng là VND. Đơn WooCommerce vẫn lưu VND; chỉ yêu cầu gửi sang
 * PayPal được quy đổi.
 *
 * Bám vào WooCommerce PayPal Payments 4.2.x (đã khảo sát mã nguồn plugin):
 * - SDK v6 lấy currency thẳng từ get_woocommerce_currency(), không có filter → ép về SDK v5
 *   (`pre_option_woocommerce-ppcp-sdk-v6-eligible` = 'no'), rồi đổi `currency` của SDK v5
 *   qua `woocommerce_paypal_payments_localized_script_data`.
 * - Tạo đơn PayPal: `ppcp_create_order_request_body_data`; cập nhật đơn trước khi capture:
 *   `ppcp_patch_order_request_body_data`. Mỗi purchase unit chỉ gửi TỔNG tiền USD (bỏ items +
 *   breakdown) để không bao giờ lệch tổng do làm tròn. Tỷ giá được chốt trong session lúc tạo
 *   đơn PayPal và lưu vào đơn WC, nên lần patch dùng đúng tỷ giá đó (số tiền không đổi sau khi
 *   khách đã duyệt).
 * - Hoàn tiền: RefundProcessor của plugin gửi số VND, không có filter → tắt hoàn tiền qua API
 *   cho các cổng PayPal (admin hoàn tiền tay trên PayPal). Webhook PAYMENT.CAPTURE.REFUNDED tạo
 *   refund WC bằng số USD → quy đổi về VND trong `woocommerce_create_refund`.
 *
 * Giới hạn đã biết: capture ở trạng thái PENDING rồi hoàn tất qua webhook bị plugin từ chối
 * (so tiền tệ USD ≠ VND) → đơn giữ nguyên trạng thái, admin kiểm tra tay trên PayPal.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Checkout;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Order;
use WC_Order_Refund;

if (!defined('ABSPATH')) {
    exit;
}

class PaypalUsd
{
    public const TARGET_CURRENCY = 'USD';
    public const SOURCE_CURRENCY = 'VND';

    /** @deprecated Dùng Names::option('paypal_usd_rate'). */
    public const SESSION_RATE = Names::OPTIONS['paypal_usd_rate'];

    /** @deprecated Dùng Names::orderMeta('usd_vnd_rate'). */
    public const META_RATE = Names::ORDER_META['usd_vnd_rate'];

    /** @deprecated Dùng Names::orderMeta('paypal_usd_amount'). */
    public const META_USD_AMOUNT = Names::ORDER_META['paypal_usd_amount'];

    public function __construct()
    {
        if (!self::isActive()) {
            return;
        }

        add_filter('pre_option_woocommerce-ppcp-sdk-v6-eligible', [$this, 'forceSdkV5']);
        add_filter('woocommerce_paypal_payments_localized_script_data', [$this, 'filterScriptData']);
        add_filter('ppcp_create_order_request_body_data', [$this, 'filterCreateOrderBody'], 20, 1);
        add_filter('ppcp_patch_order_request_body_data', [$this, 'filterPatchBody'], 20, 1);
        add_filter('woocommerce_payment_gateway_supports', [$this, 'disableApiRefunds'], 20, 3);
        add_action('woocommerce_create_refund', [$this, 'convertWebhookRefund'], 10, 2);
        add_filter('woocommerce_gateway_description', [$this, 'appendUsdNote'], 20, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'saveOrderMeta'], 30, 2);
        add_action('woocommerce_payment_complete', [$this, 'addPaidNote'], 20, 1);
    }

    /**
     * Tính năng bật + tỷ giá hợp lệ + cửa hàng đang tính VND.
     */
    public static function isActive(): bool
    {
        if (ShopSettings::get('paypal_usd_enabled', 'no') !== 'yes') {
            return false;
        }

        return self::currentRate() > 0
            && strtoupper((string) get_option('woocommerce_currency')) === self::SOURCE_CURRENCY;
    }

    /**
     * Tỷ giá đang cấu hình (VND cho 1 USD).
     */
    public static function currentRate(): float
    {
        $rate = (float) ShopSettings::get('usd_vnd_rate', 0);

        return $rate > 0 ? $rate : 0.0;
    }

    /**
     * Quy đổi VND → USD, làm tròn 2 chữ số. Hàm thuần (dùng cho test).
     */
    public static function toUsd(float $vnd, float $rate): float
    {
        if ($vnd <= 0 || $rate <= 0) {
            return 0.0;
        }

        return round($vnd / $rate, 2);
    }

    /**
     * Quy đổi USD → VND (số nguyên). Hàm thuần (dùng cho test).
     */
    public static function toVnd(float $usd, float $rate): float
    {
        if ($usd <= 0 || $rate <= 0) {
            return 0.0;
        }

        return (float) round($usd * $rate);
    }

    /**
     * Quy đổi 1 purchase unit: amount → tổng USD, bỏ items + breakdown, đổi mọi Money VND
     * lồng bên trong (vd shipping options) sang USD. Hàm thuần (dùng cho test).
     *
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    public static function convertPurchaseUnit(array $unit, float $rate): array
    {
        if (!isset($unit['amount']) || !is_array($unit['amount'])) {
            return $unit;
        }

        if (strtoupper((string) ($unit['amount']['currency_code'] ?? '')) !== self::SOURCE_CURRENCY) {
            return $unit;
        }

        $total = self::toUsd((float) ($unit['amount']['value'] ?? 0), $rate);
        unset($unit['items']);
        $unit['amount'] = [
            'currency_code' => self::TARGET_CURRENCY,
            'value'         => number_format($total, 2, '.', ''),
        ];

        return self::convertNestedMoney($unit, $rate);
    }

    /**
     * Đổi mọi mảng dạng Money (`currency_code` = VND + `value`) sang USD, đệ quy.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function convertNestedMoney(array $data, float $rate): array
    {
        if (
            isset($data['currency_code'], $data['value'])
            && strtoupper((string) $data['currency_code']) === self::SOURCE_CURRENCY
        ) {
            $data['currency_code'] = self::TARGET_CURRENCY;
            $data['value'] = number_format(self::toUsd((float) $data['value'], $rate), 2, '.', '');

            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::convertNestedMoney($value, $rate);
            }
        }

        return $data;
    }

    /**
     * Quy đổi body tạo đơn PayPal. Hàm thuần (dùng cho test).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function convertCreateBody(array $body, float $rate): array
    {
        if (empty($body['purchase_units']) || !is_array($body['purchase_units'])) {
            return $body;
        }

        foreach ($body['purchase_units'] as $i => $unit) {
            if (is_array($unit)) {
                $body['purchase_units'][$i] = self::convertPurchaseUnit($unit, $rate);
            }
        }

        return $body;
    }

    /**
     * Quy đổi danh sách patch (value có thể là purchase unit hoặc amount). Hàm thuần.
     *
     * @param array<int, mixed> $patches
     * @return array<int, mixed>
     */
    public static function convertPatches(array $patches, float $rate): array
    {
        foreach ($patches as $i => $patch) {
            if (!is_array($patch) || !isset($patch['value']) || !is_array($patch['value'])) {
                continue;
            }

            $value = $patch['value'];
            if (isset($value['amount']) && is_array($value['amount'])) {
                $value = self::convertPurchaseUnit($value, $rate);
            } elseif (isset($value['currency_code'], $value['value'])) {
                $usd = self::toUsd((float) $value['value'], $rate);
                if (strtoupper((string) $value['currency_code']) === self::SOURCE_CURRENCY) {
                    $value = [
                        'currency_code' => self::TARGET_CURRENCY,
                        'value'         => number_format($usd, 2, '.', ''),
                    ];
                }
            } else {
                $value = self::convertNestedMoney($value, $rate);
            }

            $patches[$i]['value'] = $value;
        }

        return $patches;
    }

    /**
     * Tỷ giá chốt cho lần thanh toán hiện tại: session (lúc tạo đơn PayPal) → hiện tại.
     */
    private static function lockedRate(): float
    {
        if (function_exists('WC') && WC()->session) {
            $locked = (float) WC()->session->get(Names::option('paypal_usd_rate'));
            if ($locked > 0) {
                return $locked;
            }
        }

        return self::currentRate();
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public function forceSdkV5($value)
    {
        return 'no';
    }

    /**
     * Đổi currency của SDK v5 (URL script + dữ liệu JS) sang USD.
     *
     * @param mixed $data
     * @return mixed
     */
    public function filterScriptData($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        $data['currency'] = self::TARGET_CURRENCY;
        if (isset($data['url_params']) && is_array($data['url_params'])) {
            $data['url_params']['currency'] = self::TARGET_CURRENCY;
            $data['url'] = add_query_arg($data['url_params'], 'https://www.paypal.com/sdk/js');
        }

        return $data;
    }

    /**
     * @param mixed $data
     * @return mixed
     */
    public function filterCreateOrderBody($data)
    {
        if (!is_array($data)) {
            return $data;
        }

        $rate = self::currentRate();
        if (function_exists('WC') && WC()->session) {
            WC()->session->set(Names::option('paypal_usd_rate'), $rate);
        }

        return self::convertCreateBody($data, $rate);
    }

    /**
     * @param mixed $patches
     * @return mixed
     */
    public function filterPatchBody($patches)
    {
        if (!is_array($patches)) {
            return $patches;
        }

        return self::convertPatches($patches, self::lockedRate());
    }

    /**
     * Tắt hoàn tiền qua API cho các cổng PayPal (plugin sẽ gửi số VND → PayPal từ chối).
     *
     * @param bool   $supports
     * @param string $feature
     * @param mixed  $gateway
     */
    public function disableApiRefunds($supports, $feature, $gateway): bool
    {
        if ($feature !== 'refunds' || !is_object($gateway) || !isset($gateway->id)) {
            return (bool) $supports;
        }

        return in_array((string) $gateway->id, PaypalFee::gatewayIds(), true) ? false : (bool) $supports;
    }

    /**
     * Webhook PAYMENT.CAPTURE.REFUNDED của plugin tạo refund WC bằng số USD → đổi về VND.
     *
     * @param WC_Order_Refund      $refund
     * @param array<string, mixed> $args
     */
    public function convertWebhookRefund($refund, $args): void
    {
        if (!$refund instanceof WC_Order_Refund || !self::isPaypalWebhookRequest()) {
            return;
        }

        $order = wc_get_order($refund->get_parent_id());
        if (!$order instanceof WC_Order || !in_array((string) $order->get_payment_method(), PaypalFee::gatewayIds(), true)) {
            return;
        }

        $rate = (float) $order->get_meta(Names::orderMeta('usd_vnd_rate'));
        if ($rate <= 0) {
            return;
        }

        $usd = (float) $refund->get_amount();
        $vnd = self::toVnd($usd, $rate);
        $remaining = (float) $order->get_remaining_refund_amount() + $usd;
        $vnd = min($vnd, $remaining);
        if ($vnd <= 0) {
            return;
        }

        $refund->set_amount((string) $vnd);
        $refund->set_total($vnd * -1);
        $refund->set_reason(sprintf(
            /* translators: 1: số tiền USD, 2: tỷ giá */
            __('Hoàn tiền PayPal %1$s USD (quy đổi theo tỷ giá %2$s VND/USD).', 'laca'),
            number_format($usd, 2, '.', ''),
            wc_format_localized_decimal($rate)
        ));
    }

    private static function isPaypalWebhookRequest(): bool
    {
        if (!defined('REST_REQUEST') || !REST_REQUEST) {
            return false;
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $route = isset($_GET['rest_route']) ? sanitize_text_field(wp_unslash($_GET['rest_route'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        return strpos($uri, 'paypal/v1/incoming') !== false || strpos($route, 'paypal/v1/incoming') !== false;
    }

    /**
     * Ghi chú "≈ X USD sẽ được thu qua PayPal" dưới cổng PayPal ở checkout.
     *
     * @param string $description
     * @param string $gateway_id
     */
    public function appendUsdNote($description, $gateway_id): string
    {
        $description = (string) $description;
        if (!in_array((string) $gateway_id, PaypalFee::gatewayIds(), true)) {
            return $description;
        }

        if (!function_exists('WC') || !WC()->cart) {
            return $description;
        }

        $vnd = (float) WC()->cart->get_total('edit');
        $chosen = WC()->session ? (string) WC()->session->get('chosen_payment_method') : '';
        if ($chosen !== (string) $gateway_id) {
            // Tổng giỏ chưa gồm phí PayPal khi khách chưa chọn PayPal → cộng ước tính phí.
            $vnd += PaypalFee::compute($vnd, PaypalFee::feePercent(), 0);
        }

        $rate = self::currentRate();
        $usd = self::toUsd($vnd, $rate);
        if ($usd <= 0) {
            return $description;
        }

        $note = sprintf(
            /* translators: 1: số tiền USD, 2: tỷ giá VND/USD */
            __('PayPal sẽ thu khoảng %1$s USD (tỷ giá %2$s VND/USD).', 'laca'),
            number_format($usd, 2, '.', ','),
            number_format($rate, 0, ',', '.')
        );

        return $description . '<p class="lix-paypal-fee-note">' . esc_html($note) . '</p>';
    }

    /**
     * Lưu tỷ giá + số USD dự kiến vào đơn (HPOS-safe).
     *
     * @param WC_Order             $order
     * @param array<string, mixed> $data
     */
    public function saveOrderMeta($order, $data): void
    {
        if (!$order instanceof WC_Order || !in_array((string) $order->get_payment_method(), PaypalFee::gatewayIds(), true)) {
            return;
        }

        $rate = self::lockedRate();
        $order->update_meta_data(Names::orderMeta('usd_vnd_rate'), $rate);
        $order->update_meta_data(Names::orderMeta('paypal_usd_amount'), number_format(self::toUsd((float) $order->get_total(), $rate), 2, '.', ''));
    }

    /**
     * Ghi chú đơn sau khi PayPal thanh toán xong + xoá tỷ giá đã chốt trong session.
     *
     * @param int $order_id
     */
    public function addPaidNote($order_id): void
    {
        $order = wc_get_order((int) $order_id);
        if (!$order instanceof WC_Order || !in_array((string) $order->get_payment_method(), PaypalFee::gatewayIds(), true)) {
            return;
        }

        $usd = (string) $order->get_meta(Names::orderMeta('paypal_usd_amount'));
        $rate = (float) $order->get_meta(Names::orderMeta('usd_vnd_rate'));
        if ($usd !== '' && $rate > 0) {
            $order->add_order_note(sprintf(
                /* translators: 1: số tiền USD, 2: tỷ giá */
                __('Đã thu qua PayPal %1$s USD (tỷ giá %2$s VND/USD). Hoàn tiền: làm tay trên PayPal rồi tạo hoàn tiền thủ công trong đơn.', 'laca'),
                $usd,
                wc_format_localized_decimal($rate)
            ));
        }

        if (function_exists('WC') && WC()->session) {
            WC()->session->set(Names::option('paypal_usd_rate'), null);
        }
    }
}
