<?php

/**
 * Lớp cơ sở cho mọi phương thức vận chuyển API (`lix_ghn`, `lix_viettelpost`, `lix_dhl`, ...).
 *
 * - Hỗ trợ phạm vi nội địa (`domestic`: kiểm đích VN + mã địa chỉ hành chính) và quốc tế
 *   (`international`: kiểm quốc gia ≠ VN, không thuộc danh sách chặn, đủ city/postcode).
 * - Dùng chung cache transient 30 phút, báo giá qua `LixCarrier::quote()`, rate dự phòng và ngưỡng `free_over`.
 * - Lớp con khai báo `METHOD_ID`, `carrierId()`, `defaultTitle()`, `defaultDescription()`, `isSandbox()`,
 *   và ghi đè `scope()` thành `'international'` nếu là hãng quốc tế.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Methods;

use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Carriers\GhnAddress;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\PackageBuilder;
use App\Features\Shop\Support\Money;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Shipping_Method;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Shipping_Method')) {
    return;
}

abstract class ApiShippingMethod extends WC_Shipping_Method
{
    protected const CACHE_TTL = 30 * MINUTE_IN_SECONDS;
    protected const NEGATIVE_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

    abstract public static function methodId(): string;

    abstract protected function carrierId(): string;

    abstract protected function defaultTitle(): string;

    abstract protected function defaultDescription(): string;

    protected function scope(): string
    {
        return 'domestic';
    }

    protected function isSandbox(): bool
    {
        return false;
    }

    protected function fallbackDefault(): string
    {
        return $this->scope() === 'international' ? '' : '35000';
    }

    protected function fallbackDescription(): string
    {
        if ($this->scope() === 'international') {
            return __('Để trống hoặc nhập 0 để không thêm phí dự phòng khi API quốc tế lỗi (tránh thu thiếu cước quốc tế). Chỉ nhập số dương nếu muốn áp dụng phí dự phòng.', 'laca');
        }

        return __('Áp dụng khi API vận chuyển lỗi hoặc quá thời gian chờ để không chặn khách đặt hàng.', 'laca');
    }

    /**
     * @param int $instance_id
     */
    public function __construct($instance_id = 0)
    {
        $this->id = static::methodId();
        $this->instance_id = absint($instance_id);
        $this->method_title = $this->defaultTitle();
        $this->method_description = $this->defaultDescription();
        $this->supports = [
            'shipping-zones',
            'instance-settings',
            'instance-settings-modal',
        ];

        $this->initFormFields();
        $this->init_settings();

        $this->title = (string) $this->get_option('title', $this->defaultTitle());

        add_action('woocommerce_update_options_shipping_' . $this->id, [$this, 'process_admin_options']);
    }

    private function initFormFields(): void
    {
        $this->instance_form_fields = [
            'title'         => [
                'title'   => __('Tiêu đề hiển thị', 'laca'),
                'type'    => 'text',
                'default' => $this->defaultTitle(),
            ],
            'fallback_cost' => [
                'title'       => __('Phí vận chuyển dự phòng (VND)', 'laca'),
                'type'        => 'number',
                'description' => $this->fallbackDescription(),
                'default'     => $this->fallbackDefault(),
            ],
            'free_over'     => [
                'title'       => __('Miễn phí vận chuyển từ (VND)', 'laca'),
                'type'        => 'number',
                'description' => __('Đơn có tiền hàng từ mức này trở lên được miễn phí ship (nhập 0 để tắt).', 'laca'),
                'default'     => '0',
            ],
        ];
    }

    /**
     * Tạo key transient cache báo giá (gồm carrier id, địa chỉ, cân nặng/kích thước, khai giá, sandbox).
     */
    public static function quoteCacheKey(string $carrier_id, Package $package, bool $sandbox): string
    {
        return Names::optionPrefix('quote_') . sanitize_key($carrier_id) . '_' . md5(wp_json_encode([
            'carrier'   => sanitize_key($carrier_id),
            'country'   => $package->to_country,
            'postcode'  => $package->to_postcode,
            'city'      => $package->to_city,
            'ward'      => $package->to_ward_code,
            'district'  => $package->to_district_id,
            'province'  => $package->to_province_id,
            'weight'    => $package->weight_g,
            'dims'      => [$package->length_cm, $package->width_cm, $package->height_cm],
            'declared'  => $package->declared_value,
            'fx_rate'   => class_exists(Money::class) ? Money::usdVndRate() : 0.0,
            'surcharge' => ShopSettings::intlSurchargePct(),
            'sandbox'   => $sandbox,
        ]));
    }

    /**
     * Tính phí vận chuyển cho giỏ hàng.
     *
     * @param array<string, mixed> $package
     */
    public function calculate_shipping($package = []): void
    {
        $carrier_id = $this->carrierId();
        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier || !$carrier->isReady()) {
            return;
        }

        $dest = isset($package['destination']) && is_array($package['destination']) ? $package['destination'] : [];
        $country = strtoupper(trim((string) ($dest['country'] ?? '')));
        $is_intl_method = $this->scope() === 'international';

        if ($is_intl_method) {
            // Phương thức quốc tế: bỏ qua khi đích là VN / rỗng, nằm trong danh sách chặn hoặc thiếu city/postcode bắt buộc.
            if ($country === '' || $country === 'VN') {
                return;
            }
            if (in_array($country, ShopSettings::intlBlockedCountries(), true)) {
                return;
            }
            $city = trim((string) ($dest['city'] ?? ''));
            $postcode = trim((string) ($dest['postcode'] ?? ''));
            if ($city === '') {
                return;
            }
            if (PackageBuilder::isPostcodeRequired($country) && $postcode === '') {
                return;
            }
        } else {
            $ward_code = trim((string) ($dest[Names::checkoutField('ward_code')] ?? ''));
            $district_id = absint($dest[Names::checkoutField('district_id')] ?? 0);

            // Đích không phải VN hoặc chưa chọn đủ địa chỉ VN → không thêm rate.
            if ($country !== 'VN' || $ward_code === '' || (!GhnAddress::isNewMode() && $district_id <= 0)) {
                return;
            }
        }

        $lix_package = PackageBuilder::fromCart($package);
        $free_over = max(0, absint($this->get_option('free_over', 0)));
        $contents_cost = max(0.0, (float) ($package['contents_cost'] ?? 0));
        $is_free = $free_over > 0 && $contents_cost >= $free_over;

        $cache_key = self::quoteCacheKey($carrier_id, $lix_package, $this->isSandbox());
        $none_cache_key = $cache_key . '_none';
        $cached = get_transient($cache_key);
        $rates = null;

        if (is_array($cached) && !empty($cached)) {
            $rates = [];
            foreach ($cached as $row) {
                if (is_array($row)) {
                    $rates[] = new Rate(
                        (string) ($row['carrier'] ?? $carrier_id),
                        (string) ($row['service_code'] ?? ''),
                        (string) ($row['label'] ?? ''),
                        (int) ($row['cost'] ?? 0),
                        (string) ($row['eta_text'] ?? '')
                    );
                }
            }
        } elseif ($is_intl_method && get_transient($none_cache_key)) {
            // Negative-cache báo giá quốc tế (5 phút): bỏ qua gọi lại API khi vừa trả rỗng.
            $rates = [];
        } else {
            $rates = $carrier->quote($lix_package);

            if (!empty($rates)) {
                $to_cache = array_map(
                    static fn (Rate $r): array => [
                        'carrier'      => $r->carrier,
                        'service_code' => $r->service_code,
                        'label'        => $r->label,
                        'cost'         => $r->cost,
                        'eta_text'     => $r->eta_text,
                    ],
                    $rates
                );
                set_transient($cache_key, $to_cache, static::CACHE_TTL);
                if ($is_intl_method) {
                    delete_transient($none_cache_key);
                }
            } elseif ($is_intl_method) {
                set_transient($none_cache_key, 1, static::NEGATIVE_CACHE_TTL);
            }
        }

        if (!empty($rates)) {
            foreach ($rates as $rate) {
                $this->add_rate([
                    'id'        => $this->id . ':' . $rate->service_code,
                    'label'     => $this->title . ' – ' . $rate->label,
                    'cost'      => $is_free ? 0 : $rate->cost,
                    'meta_data' => [
                        Names::itemMeta('carrier') => $carrier_id,
                        Names::itemMeta('service') => $rate->service_code,
                    ],
                ]);
            }
            return;
        }

        // API lỗi hoặc không có dịch vụ → xử lý phí dự phòng theo phạm vi nội địa / quốc tế.
        if ($is_intl_method) {
            $raw_fallback = trim((string) $this->get_option('fallback_cost', ''));
            $fallback_cost = $raw_fallback !== '' ? max(0, absint($raw_fallback)) : 0;

            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf(
                        'International shipping quote (%s) returned no rates for country=%s city=%s postcode=%s; fallback=%d.',
                        $carrier_id,
                        $lix_package->to_country,
                        $lix_package->to_city,
                        $lix_package->to_postcode,
                        $fallback_cost
                    ),
                    ['source' => 'lix-shop']
                );
            }

            if ($fallback_cost <= 0) {
                return;
            }
        } else {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf(
                        'Shipping quote (%s) returned no rates for district=%d ward=%s; using fallback rate.',
                        $carrier_id,
                        (int) ($lix_package->to_district_id ?? 0),
                        $lix_package->to_ward_code
                    ),
                    ['source' => 'lix-shop']
                );
            }

            $fallback_cost = max(0, absint($this->get_option('fallback_cost', 35000)));
        }

        $this->add_rate([
            'id'        => $this->id . ':fallback',
            'label'     => $this->title,
            'cost'      => $is_free ? 0 : $fallback_cost,
            'meta_data' => [
                Names::itemMeta('carrier')  => $carrier_id,
                Names::itemMeta('fallback') => '1',
            ],
        ]);
    }
}
