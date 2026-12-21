<?php

/**
 * Trường chọn địa chỉ hành chính VN (Tỉnh/Thành → Quận/Huyện → Phường/Xã) ở checkout.
 *
 * - CHỈ kích hoạt field checkout khi `LixShopSettings::isVnAddressReady()` là true;
 *   khi chưa có nguồn master-data địa chỉ VN thì giữ nguyên hoàn toàn các field text mặc định của WC.
 * - Đăng ký 3 REST endpoint nội bộ (`lix/v1/address/provinces`, `districts`, `wards`)
 *   công khai qua filter `laca_rest_public_routes` kèm `Cache-Control: public, max-age=86400`.
 * - Lưu meta `_lix_ship_province_id`, `_lix_ship_district_id`, `_lix_ship_ward_code`,
 *   `_lix_ship_address_mode` lên đơn (HPOS-safe) và truyền vào `$package['destination']`
 *   để `LixGhnShippingMethod` báo giá đúng.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

use App\Features\Shop\Shipping\Carriers\GhnAddress;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

class VnAddressFields
{
    /** @deprecated Dùng Names::restNamespace(). */
    public const REST_NAMESPACE = Names::REST_NS_LEGACY;

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
        add_filter('laca_rest_public_routes', [$this, 'allowPublicRoutes']);

        // Các hook checkout tự kiểm tra LixShopSettings::isVnAddressReady() tại thời điểm chạy
        // để hỗ trợ bật/tắt động (và unit test không cần khởi tạo lại class).
        add_filter('woocommerce_checkout_fields', [$this, 'addCheckoutFields'], 20);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateCheckoutFields'], 10, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'saveOrderAddressMeta'], 15, 2);
        add_filter('woocommerce_cart_shipping_packages', [$this, 'injectShippingPackageDestination'], 20);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCheckoutConfig'], 30);
    }

    /**
     * Đăng ký 3 REST route lấy danh mục địa chỉ GHN (public, cache 24h).
     */
    public function registerRestRoutes(): void
    {
        foreach (Names::restNamespaces() as $ns) {
            register_rest_route(
                $ns,
                '/address/provinces',
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'restProvinces'],
                    'permission_callback' => '__return_true',
                ]
            );

            if (!GhnAddress::isNewMode()) {
                register_rest_route(
                    $ns,
                    '/address/districts',
                    [
                        'methods'             => WP_REST_Server::READABLE,
                        'callback'            => [$this, 'restDistricts'],
                        'permission_callback' => '__return_true',
                    ]
                );
            }

            register_rest_route(
                $ns,
                '/address/wards',
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'restWards'],
                    'permission_callback' => '__return_true',
                ]
            );
        }
    }

    /**
     * Whitelist các route địa chỉ qua cổng chặn REST khách của parent theme.
     *
     * @param string[] $routes
     * @return string[]
     */
    public function allowPublicRoutes(array $routes): array
    {
        foreach (Names::restNamespaces() as $ns) {
            $routes[] = '/' . $ns . '/address/provinces';
            if (!GhnAddress::isNewMode()) {
                $routes[] = '/' . $ns . '/address/districts';
            }
            $routes[] = '/' . $ns . '/address/wards';
        }

        return $routes;
    }

    public function restProvinces(): WP_REST_Response
    {
        $res = new WP_REST_Response(GhnAddress::provinces(), 200);
        $res->header('Cache-Control', 'public, max-age=86400');

        return $res;
    }

    public function restDistricts(WP_REST_Request $request): WP_REST_Response
    {
        $province_id = absint($request->get_param('province'));
        $res = new WP_REST_Response($province_id > 0 ? GhnAddress::districts($province_id) : [], 200);
        $res->header('Cache-Control', 'public, max-age=86400');

        return $res;
    }

    public function restWards(WP_REST_Request $request): WP_REST_Response
    {
        $parent_id = absint($request->get_param('parent'));
        $res = new WP_REST_Response($parent_id > 0 ? GhnAddress::wards($parent_id) : [], 200);
        $res->header('Cache-Control', 'public, max-age=86400');

        return $res;
    }

    /**
     * Thêm các ô select địa chỉ VN khi GHN đã sẵn sàng.
     *
     * @param array<string, array<string, array<string, mixed>>> $fields
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function addCheckoutFields(array $fields): array
    {
        if (!ShopSettings::isVnAddressReady()) {
            return $fields;
        }

        $province_field = Names::checkoutField('province');
        $district_field = Names::checkoutField('district');
        $ward_field = Names::checkoutField('ward');

        foreach (['billing', 'shipping'] as $group) {
            if (!isset($fields[$group]) || !is_array($fields[$group])) {
                continue;
            }

            $prefix = $group . '_';
            $province_key = $prefix . $province_field;
            $fields[$group][$province_key] = [
                'type'              => 'select',
                'label'             => __('Tỉnh / Thành phố', 'laca'),
                'required'          => false,
                'class'             => ['form-row-wide', 'lix-vn-field', 'lix-vn-field--province'],
                'priority'          => 62,
                'options'           => ['' => __('Chọn Tỉnh / Thành phố', 'laca')],
                'custom_attributes' => [
                    'data-initial-value' => $this->getInitialFieldValue($province_key),
                ],
            ];

            if (!GhnAddress::isNewMode()) {
                $district_key = $prefix . $district_field;
                $fields[$group][$district_key] = [
                    'type'              => 'select',
                    'label'             => __('Quận / Huyện', 'laca'),
                    'required'          => false,
                    'class'             => ['form-row-wide', 'lix-vn-field', 'lix-vn-field--district'],
                    'priority'          => 63,
                    'options'           => ['' => __('Chọn Quận / Huyện', 'laca')],
                    'custom_attributes' => [
                        'data-initial-value' => $this->getInitialFieldValue($district_key),
                    ],
                ];
            }

            $ward_key = $prefix . $ward_field;
            $fields[$group][$ward_key] = [
                'type'              => 'select',
                'label'             => __('Phường / Xã', 'laca'),
                'required'          => false,
                'class'             => ['form-row-wide', 'lix-vn-field', 'lix-vn-field--ward'],
                'priority'          => 64,
                'options'           => ['' => __('Chọn Phường / Xã', 'laca')],
                'custom_attributes' => [
                    'data-initial-value' => $this->getInitialFieldValue($ward_key),
                ],
            ];
        }

        return $fields;
    }

    /**
     * Kiểm tra hợp lệ phía máy chủ khi quốc gia giao/thanh toán là VN.
     *
     * @param array<string, mixed> $data
     * @param WP_Error             $errors
     */
    public function validateCheckoutFields($data, $errors): void
    {
        if (!ShopSettings::isVnAddressReady() || !$errors instanceof WP_Error) {
            return;
        }

        $ship_diff = !empty($data['ship_to_different_address']);
        $groups = $ship_diff ? ['billing', 'shipping'] : ['billing'];

        foreach ($groups as $group) {
            $country = strtoupper(sanitize_text_field((string) ($data[$group . '_country'] ?? '')));
            if ($country !== 'VN') {
                continue;
            }

            $province = absint($data[$group . '_' . Names::checkoutField('province')] ?? 0);
            $district = GhnAddress::isNewMode() ? 0 : absint($data[$group . '_' . Names::checkoutField('district')] ?? 0);
            $ward = sanitize_text_field((string) ($data[$group . '_' . Names::checkoutField('ward')] ?? ''));

            if ($province <= 0) {
                $errors->add('lix_vn_province_' . $group, __('Vui lòng chọn Tỉnh / Thành phố.', 'laca'));
                continue;
            }

            if (!GhnAddress::isNewMode() && $district <= 0) {
                $errors->add('lix_vn_district_' . $group, __('Vui lòng chọn Quận / Huyện.', 'laca'));
                continue;
            }

            $parent_id = GhnAddress::isNewMode() ? $province : $district;
            if ($ward === '' || !GhnAddress::isValidWard($parent_id, $ward)) {
                $errors->add('lix_vn_ward_' . $group, __('Vui lòng chọn Phường / Xã hợp lệ.', 'laca'));
            }
        }
    }

    /**
     * Lưu mã địa chỉ GHN lên meta đơn hàng (ưu tiên shipping nếu giao địa chỉ khác, ngược lại billing).
     *
     * @param WC_Order             $order
     * @param array<string, mixed> $data
     */
    public function saveOrderAddressMeta($order, $data): void
    {
        if (!ShopSettings::isVnAddressReady() || !$order instanceof WC_Order) {
            return;
        }

        $ship_diff = !empty($data['ship_to_different_address']);
        $prefix = $ship_diff ? 'shipping_' : 'billing_';
        $country = strtoupper(sanitize_text_field((string) ($data[$prefix . 'country'] ?? $order->get_shipping_country() ?: $order->get_billing_country())));

        if ($country !== 'VN') {
            return;
        }

        $province_id = absint($data[$prefix . Names::checkoutField('province')] ?? 0);
        $district_id = GhnAddress::isNewMode() ? 0 : absint($data[$prefix . Names::checkoutField('district')] ?? 0);
        $ward_code = sanitize_text_field((string) ($data[$prefix . Names::checkoutField('ward')] ?? ''));

        if ($province_id > 0) {
            $order->update_meta_data(Names::orderMeta('ship_province_id'), $province_id);
        }
        if ($district_id > 0) {
            $order->update_meta_data(Names::orderMeta('ship_district_id'), $district_id);
        }
        if ($ward_code !== '') {
            $order->update_meta_data(Names::orderMeta('ship_ward_code'), $ward_code);
        }
        $order->update_meta_data(Names::orderMeta('ship_address_mode'), GhnAddress::MODE);
    }

    /**
     * Đưa mã địa chỉ VN đang chọn trên checkout vào `$package['destination']` để tính phí GHN.
     *
     * @param array<int, array<string, mixed>> $packages
     * @return array<int, array<string, mixed>>
     */
    public function injectShippingPackageDestination(array $packages): array
    {
        if (!ShopSettings::isVnAddressReady()) {
            return $packages;
        }

        $posted = $this->parseCheckoutPostData();
        if (empty($posted)) {
            return $packages;
        }

        $ship_diff = !empty($posted['ship_to_different_address']);
        $prefix = $ship_diff ? 'shipping_' : 'billing_';

        $province_id = absint($posted[$prefix . Names::checkoutField('province')] ?? 0);
        $district_id = GhnAddress::isNewMode() ? 0 : absint($posted[$prefix . Names::checkoutField('district')] ?? 0);
        $ward_code = sanitize_text_field((string) ($posted[$prefix . Names::checkoutField('ward')] ?? ''));

        $dest_province_key = Names::checkoutField('province_id');
        $dest_district_key = Names::checkoutField('district_id');
        $dest_ward_key = Names::checkoutField('ward_code');

        foreach ($packages as $idx => $package) {
            if (!isset($packages[$idx]['destination']) || !is_array($packages[$idx]['destination'])) {
                $packages[$idx]['destination'] = [];
            }
            $packages[$idx]['destination'][$dest_province_key] = $province_id;
            $packages[$idx]['destination'][$dest_district_key] = $district_id;
            $packages[$idx]['destination'][$dest_ward_key] = $ward_code;
        }

        return $packages;
    }

    /**
     * Truyền cấu hình + nhãn i18n cho `vn-address.js` trên trang checkout.
     */
    public function enqueueCheckoutConfig(): void
    {
        if (!ShopSettings::isVnAddressReady() || !function_exists('is_checkout') || !is_checkout()) {
            return;
        }

        if (is_wc_endpoint_url('order-received') || is_wc_endpoint_url('order-pay')) {
            return;
        }

        $ns = Names::restNamespace();
        wp_localize_script(
            'child-theme-js',
            'lixVnAddress',
            [
                'mode'       => GhnAddress::MODE,
                'endpoints'  => [
                    'provinces' => esc_url_raw(rest_url($ns . '/address/provinces')),
                    'districts' => esc_url_raw(rest_url($ns . '/address/districts')),
                    'wards'     => esc_url_raw(rest_url($ns . '/address/wards')),
                ],
                'labels'     => [
                    'provincePlaceholder' => __('Chọn Tỉnh / Thành phố', 'laca'),
                    'districtPlaceholder' => __('Chọn Quận / Huyện', 'laca'),
                    'wardPlaceholder'     => __('Chọn Phường / Xã', 'laca'),
                    'loading'             => __('Đang tải…', 'laca'),
                ],
            ]
        );
    }

    /**
     * Đọc giá trị đã lưu trước đó của khách (user meta / session / POST) cho field checkout.
     */
    private function getInitialFieldValue(string $key): string
    {
        if (!function_exists('WC') || !WC()->checkout()) {
            return '';
        }

        $value = WC()->checkout()->get_value($key);
        if (is_scalar($value)) {
            return sanitize_text_field((string) $value);
        }

        return '';
    }

    /**
     * Đọc dữ liệu form gửi lên từ `update_order_review` (`post_data`) hoặc submit checkout.
     *
     * @return array<string, mixed>
     */
    private function parseCheckoutPostData(): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce đã xác thực nonce ở update_order_review / process_checkout.
        if (!empty($_POST['post_data']) && is_string($_POST['post_data'])) {
            $parsed = [];
            parse_str(wp_unslash($_POST['post_data']), $parsed);
            return is_array($parsed) ? $parsed : [];
        }

        $province_field = Names::checkoutField('province');
        if (!empty($_POST['billing_' . $province_field]) || !empty($_POST['shipping_' . $province_field])) {
            return wp_unslash($_POST);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return [];
    }
}
