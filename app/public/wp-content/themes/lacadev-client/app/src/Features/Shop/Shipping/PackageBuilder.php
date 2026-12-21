<?php

/**
 * Dựng DTO `LixPackage` từ giỏ hàng (`WC_Shipping_Method`) hoặc từ `WC_Order` (nội địa VN & quốc tế).
 *
 * - Cân nặng: tổng (cân nặng sản phẩm đổi sang gram bằng `wc_get_weight`, hoặc
 *   `lix_ship_default_item_weight_g` nếu chưa nhập) × số lượng + `lix_ship_packaging_weight_g`.
 * - Cảnh báo sản phẩm thiếu cân nặng tối đa 1 lần/sản phẩm/ngày qua transient.
 * - Giá trị khai báo:
 *   + Nội địa VN: tổng tiền hàng sau giảm giá nếu bật bảo hiểm, ngược lại 0.
 *   + Quốc tế: luôn lấy tổng tiền hàng sau giảm giá phục vụ khai báo hải quan.
 * - Kiểm tra sẵn sàng hải quan trước khi tạo vận đơn quốc tế qua `customsProblems()`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

if (!defined('ABSPATH')) {
    exit;
}

class PackageBuilder
{
    /** @deprecated Dùng Names::orderMeta('ship_province_id'). */
    public const META_PROVINCE_ID = Names::ORDER_META['ship_province_id'];

    /** @deprecated Dùng Names::orderMeta('ship_district_id'). */
    public const META_DISTRICT_ID = Names::ORDER_META['ship_district_id'];

    /** @deprecated Dùng Names::orderMeta('ship_ward_code'). */
    public const META_WARD_CODE = Names::ORDER_META['ship_ward_code'];

    /** @deprecated Dùng Names::orderMeta('ship_address_mode'). */
    public const META_ADDRESS_MODE = Names::ORDER_META['ship_address_mode'];

    public const DEFAULT_HS_CODE = '090121';
    public const DEFAULT_ORIGIN_COUNTRY = 'VN';

    /**
     * Dựng `LixPackage` từ `$wc_package` trong `WC_Shipping_Method::calculate_shipping()`.
     *
     * @param array<string, mixed> $wc_package
     */
    public static function fromCart(array $wc_package): Package
    {
        $items = [];
        $items_weight = 0;

        $contents = isset($wc_package['contents']) && is_array($wc_package['contents']) ? $wc_package['contents'] : [];
        foreach ($contents as $cart_item) {
            $product = $cart_item['data'] ?? null;
            $qty = max(1, (int) ($cart_item['quantity'] ?? 1));
            $weight_info = self::resolveProductWeight($product instanceof WC_Product ? $product : null);
            $items_weight += $weight_info['weight_g'] * $qty;

            $line_total = isset($cart_item['line_total']) && is_numeric($cart_item['line_total'])
                ? (float) $cart_item['line_total']
                : ($product instanceof WC_Product ? ((float) $product->get_price() * $qty) : 0.0);
            $unit_value = max(0.0, $line_total / $qty);

            $customs = self::readProductCustomsMeta($product instanceof WC_Product ? $product : null);

            $items[] = [
                'product_id'      => $product instanceof WC_Product ? $product->get_id() : 0,
                'name'            => $product instanceof WC_Product ? $product->get_name() : __('Sản phẩm', 'laca'),
                'qty'             => $qty,
                'weight_g'        => $weight_info['weight_g'],
                'has_real_weight' => $weight_info['has_real_weight'],
                'unit_value'      => $unit_value,
                'hs_code'         => $customs['hs_code'],
                'origin_country'  => $customs['origin_country'],
                'description_en'  => $customs['description_en'],
            ];
        }

        $total_weight = $items_weight + self::packagingWeightGrams();

        $dest = isset($wc_package['destination']) && is_array($wc_package['destination']) ? $wc_package['destination'] : [];
        $country = strtoupper(sanitize_text_field((string) ($dest['country'] ?? 'VN')));
        if ($country === '') {
            $country = 'VN';
        }
        $is_intl = $country !== 'VN';

        $contents_cost = max(0, (int) round((float) ($wc_package['contents_cost'] ?? 0)));
        $declared = ($is_intl || self::isInsuranceEnabled()) ? $contents_cost : 0;

        $province_id = absint($dest[Names::checkoutField('province_id')] ?? 0);
        $district_id = absint($dest[Names::checkoutField('district_id')] ?? 0);
        $ward_code = sanitize_text_field((string) ($dest[Names::checkoutField('ward_code')] ?? ''));

        return new Package(
            $total_weight,
            self::boxLengthCm(),
            self::boxWidthCm(),
            self::boxHeightCm(),
            $declared,
            '',
            '',
            sanitize_text_field((string) ($dest['address'] ?? ($dest['address_1'] ?? ''))),
            $province_id,
            $district_id > 0 ? $district_id : null,
            $ward_code,
            $items,
            [
                'to_country'   => $country,
                'to_postcode'  => (string) ($dest['postcode'] ?? ''),
                'to_city'      => (string) ($dest['city'] ?? ''),
                'to_state'     => (string) ($dest['state'] ?? ''),
                'to_address_2' => (string) ($dest['address_2'] ?? ''),
                'currency'     => function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'VND',
            ]
        );
    }

    /**
     * Dựng `LixPackage` từ đơn hàng WooCommerce (cho phép admin ghi đè cân nặng/kích thước).
     *
     * @param WC_Order                  $order
     * @param array<string, mixed>|null $override Optional keys: weight_g, length_cm, width_cm, height_cm.
     */
    public static function fromOrder(WC_Order $order, ?array $override = null): Package
    {
        $items = [];
        $items_weight = 0;

        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $product = $item->get_product();
            $qty = max(1, (int) $item->get_quantity());
            $weight_info = self::resolveProductWeight($product instanceof WC_Product ? $product : null);
            $items_weight += $weight_info['weight_g'] * $qty;

            $line_total = max(0.0, (float) $item->get_total());
            $unit_value = $line_total / $qty;
            $customs = self::readProductCustomsMeta($product instanceof WC_Product ? $product : null);

            $items[] = [
                'product_id'      => $product instanceof WC_Product ? $product->get_id() : (int) $item->get_product_id(),
                'name'            => (string) $item->get_name(),
                'qty'             => $qty,
                'weight_g'        => $weight_info['weight_g'],
                'has_real_weight' => $weight_info['has_real_weight'],
                'unit_value'      => $unit_value,
                'hs_code'         => $customs['hs_code'],
                'origin_country'  => $customs['origin_country'],
                'description_en'  => $customs['description_en'],
            ];
        }

        $total_weight = $items_weight + self::packagingWeightGrams();
        $length = self::boxLengthCm();
        $width = self::boxWidthCm();
        $height = self::boxHeightCm();

        if (is_array($override)) {
            if (!empty($override['weight_g'])) {
                $total_weight = max(1, absint($override['weight_g']));
            }
            if (!empty($override['length_cm'])) {
                $length = max(1, absint($override['length_cm']));
            }
            if (!empty($override['width_cm'])) {
                $width = max(1, absint($override['width_cm']));
            }
            if (!empty($override['height_cm'])) {
                $height = max(1, absint($override['height_cm']));
            }
        }

        $use_shipping = trim((string) $order->get_shipping_address_1()) !== ''
            || trim((string) $order->get_shipping_country()) !== '';

        $to_country = strtoupper(trim((string) ($use_shipping ? $order->get_shipping_country() : $order->get_billing_country())));
        if ($to_country === '') {
            $to_country = strtoupper(trim((string) $order->get_billing_country()));
        }
        if ($to_country === '') {
            $to_country = 'VN';
        }
        $is_intl = $to_country !== 'VN';

        $goods_total = max(0.0, (float) $order->get_subtotal() - (float) $order->get_discount_total());
        $declared = ($is_intl || self::isInsuranceEnabled()) ? (int) round($goods_total) : 0;

        $to_name = trim($order->get_formatted_shipping_full_name());
        if ($to_name === '') {
            $to_name = trim($order->get_formatted_billing_full_name());
        }

        $to_phone = trim((string) $order->get_shipping_phone());
        if ($to_phone === '') {
            $to_phone = trim((string) $order->get_billing_phone());
        }

        $addr1 = trim((string) $order->get_shipping_address_1());
        $addr2 = trim((string) $order->get_shipping_address_2());
        if ($addr1 === '') {
            $addr1 = trim((string) $order->get_billing_address_1());
            $addr2 = trim((string) $order->get_billing_address_2());
        }
        $to_address = $is_intl ? $addr1 : trim($addr1 . ($addr2 !== '' ? ', ' . $addr2 : ''));

        $to_postcode = trim((string) ($use_shipping ? $order->get_shipping_postcode() : $order->get_billing_postcode()));
        if ($to_postcode === '') {
            $to_postcode = trim((string) $order->get_billing_postcode());
        }

        $to_city = trim((string) ($use_shipping ? $order->get_shipping_city() : $order->get_billing_city()));
        if ($to_city === '') {
            $to_city = trim((string) $order->get_billing_city());
        }

        $to_state = trim((string) ($use_shipping ? $order->get_shipping_state() : $order->get_billing_state()));
        if ($to_state === '') {
            $to_state = trim((string) $order->get_billing_state());
        }

        $to_company = trim((string) ($use_shipping ? $order->get_shipping_company() : $order->get_billing_company()));
        if ($to_company === '') {
            $to_company = trim((string) $order->get_billing_company());
        }

        $to_email = trim((string) $order->get_billing_email());

        $province_id = absint($order->get_meta(Names::orderMeta('ship_province_id')));
        $district_id = absint($order->get_meta(Names::orderMeta('ship_district_id')));
        $ward_code = sanitize_text_field((string) $order->get_meta(Names::orderMeta('ship_ward_code')));

        return new Package(
            $total_weight,
            $length,
            $width,
            $height,
            $declared,
            $to_name,
            $to_phone,
            $to_address,
            $province_id,
            $district_id > 0 ? $district_id : null,
            $ward_code,
            $items,
            [
                'to_country'   => $to_country,
                'to_postcode'  => $to_postcode,
                'to_city'      => $to_city,
                'to_state'     => $to_state,
                'to_address_2' => $addr2,
                'to_company'   => $to_company,
                'to_email'     => $to_email,
                'currency'     => (string) $order->get_currency(),
            ]
        );
    }

    /**
     * Kiểm tra điều kiện hải quan bắt buộc trước khi tạo vận đơn quốc tế.
     * Trả danh sách thông báo lỗi đã dịch (mảng rỗng = đủ điều kiện).
     *
     * @return string[]
     */
    public static function customsProblems(Package $package): array
    {
        if (!$package->is_international()) {
            return [];
        }

        $problems = [];

        foreach ($package->items as $item) {
            $name = sanitize_text_field((string) ($item['name'] ?? __('Sản phẩm', 'laca')));

            if (empty($item['has_real_weight'])) {
                $problems[] = sprintf(
                    /* translators: %s: tên sản phẩm */
                    __('Sản phẩm "%s" chưa nhập cân nặng thật.', 'laca'),
                    $name
                );
            }

            $desc_en = trim((string) ($item['description_en'] ?? ''));
            if ($desc_en === '') {
                $problems[] = sprintf(
                    /* translators: %s: tên sản phẩm */
                    __('Sản phẩm "%s" chưa nhập mô tả hải quan tiếng Anh.', 'laca'),
                    $name
                );
            }

            $hs_code = trim((string) ($item['hs_code'] ?? ''));
            if (!preg_match('/^\d{6,10}$/', $hs_code)) {
                $problems[] = sprintf(
                    /* translators: %s: tên sản phẩm */
                    __('Sản phẩm "%s" có mã HS không hợp lệ (cần 6–10 chữ số).', 'laca'),
                    $name
                );
            }
        }

        if (trim($package->to_city) === '') {
            $problems[] = __('Thiếu thành phố người nhận.', 'laca');
        }

        if (trim($package->to_phone) === '') {
            $problems[] = __('Thiếu số điện thoại người nhận.', 'laca');
        }

        if (self::isPostcodeRequired($package->to_country) && trim($package->to_postcode) === '') {
            $problems[] = __('Thiếu mã bưu chính (postcode) người nhận.', 'laca');
        }

        return $problems;
    }

    /**
     * Kiểm tra quốc gia có yêu cầu mã bưu chính (postcode) theo bảng locale của WooCommerce hay không.
     */
    public static function isPostcodeRequired(string $country_code): bool
    {
        $cc = strtoupper(trim($country_code));
        if ($cc === '') {
            return false;
        }

        if (function_exists('WC') && WC()->countries) {
            $locales = WC()->countries->get_country_locale();
            if (isset($locales[$cc]['postcode']['required'])) {
                return (bool) $locales[$cc]['postcode']['required'];
            }
            if (isset($locales['default']['postcode']['required'])) {
                return (bool) $locales['default']['postcode']['required'];
            }
        }

        return true;
    }

    /**
     * Đọc thông tin hải quan của sản phẩm từ Carbon Fields / post meta (có mặc định `090121` & `VN`).
     *
     * @return array{hs_code: string, origin_country: string, description_en: string}
     */
    public static function readProductCustomsMeta(?WC_Product $product): array
    {
        $pid = $product instanceof WC_Product ? $product->get_id() : 0;
        if ($product instanceof WC_Product && $product->is_type('variation') && $product->get_parent_id() > 0) {
            $pid = $product->get_parent_id();
        }

        $hs = '';
        $origin = '';
        $desc_en = '';

        if ($pid > 0) {
            $hs = self::readField($pid, Names::productMeta('hs_code'));
            $origin = self::readField($pid, Names::productMeta('origin_country'));
            $desc_en = self::readField($pid, Names::productMeta('customs_desc_en'));
        }

        $hs_trimmed = trim($hs);
        $origin_clean = strtoupper(trim($origin));

        return [
            'hs_code'        => $hs_trimmed !== '' ? $hs_trimmed : self::DEFAULT_HS_CODE,
            'origin_country' => strlen($origin_clean) === 2 ? $origin_clean : self::DEFAULT_ORIGIN_COUNTRY,
            'description_en' => sanitize_text_field(trim($desc_en)),
        ];
    }

    private static function readField(int $post_id, string $key): string
    {
        if (function_exists('getPostMeta')) {
            $val = getPostMeta($key, $post_id);
            if (is_scalar($val) && trim((string) $val) !== '') {
                return (string) $val;
            }
        } elseif (function_exists('carbon_get_post_meta')) {
            $val = carbon_get_post_meta($post_id, $key);
            if (is_scalar($val) && trim((string) $val) !== '') {
                return (string) $val;
            }
        }

        $raw = get_post_meta($post_id, '_' . $key, true);
        if (is_scalar($raw) && trim((string) $raw) !== '') {
            return (string) $raw;
        }

        $plain = get_post_meta($post_id, $key, true);

        return is_scalar($plain) ? (string) $plain : '';
    }

    /**
     * Cân nặng sản phẩm theo gram + cờ `has_real_weight`; rơi về mặc định + log warning tối đa 1 lần/ngày/sản phẩm.
     *
     * @return array{weight_g: int, has_real_weight: bool}
     */
    private static function resolveProductWeight(?WC_Product $product): array
    {
        if ($product instanceof WC_Product) {
            $raw_weight = $product->get_weight();
            if ($raw_weight !== '' && is_numeric($raw_weight) && (float) $raw_weight > 0) {
                $unit = (string) get_option('woocommerce_weight_unit', 'kg');
                $grams = (int) round((float) wc_get_weight((float) $raw_weight, 'g', $unit));
                if ($grams > 0) {
                    return [
                        'weight_g'        => $grams,
                        'has_real_weight' => true,
                    ];
                }
            }

            $pid = $product->get_id();
            $transient_key = Names::optionPrefix('ship_no_weight_') . $pid;
            if ($pid > 0 && !get_transient($transient_key)) {
                set_transient($transient_key, 1, DAY_IN_SECONDS);
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(
                        sprintf('Product #%d has no weight configured; falling back to default weight.', $pid),
                        ['source' => 'lix-shop']
                    );
                }
            }
        }

        return [
            'weight_g'        => max(1, absint(ShopSettings::get('ship_default_item_weight_g', 250))),
            'has_real_weight' => false,
        ];
    }

    private static function packagingWeightGrams(): int
    {
        return max(0, absint(ShopSettings::get('ship_packaging_weight_g', 100)));
    }

    private static function boxLengthCm(): int
    {
        return max(1, absint(ShopSettings::get('ship_box_length_cm', 20)));
    }

    private static function boxWidthCm(): int
    {
        return max(1, absint(ShopSettings::get('ship_box_width_cm', 15)));
    }

    private static function boxHeightCm(): int
    {
        return max(1, absint(ShopSettings::get('ship_box_height_cm', 10)));
    }

    private static function isInsuranceEnabled(): bool
    {
        return ShopSettings::get('ship_insurance', 'no') === 'yes';
    }
}
