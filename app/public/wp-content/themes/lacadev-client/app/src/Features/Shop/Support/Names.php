<?php

/**
 * Trung tâm quản lý định danh lưu trữ & bên ngoài của module `App\Features\Shop`.
 *
 * Hai chế độ hoạt động (`mode()`):
 * - `legacy`: trả đúng tên cũ tiền tố `lix*` (dùng cho site Lix ở local & production; không đổi DB).
 * - `laca`: trả tên chuẩn mới tiền tố `laca_shop*` / `laca-*` / `laca_*` (dùng cho site mới và Lix sau GĐ4).
 *
 * Quy tắc phân loại P / V / F:
 * - P (Persistent / chạm DB hoặc giao tiếp ngoài): option cài đặt, option nội bộ, transient,
 *   meta đơn, meta sản phẩm, user meta, order status, shipping method, email ID/key, section WC,
 *   Action Scheduler hook/group, field checkout, REST namespace, prefix mã đơn mặc định → lấy qua lớp này.
 * - V (Value lưu bên trong dữ liệu): giá trị enum/ID cố định nằm trong payload dữ liệu đã lưu → giữ nguyên vĩnh viễn.
 * - F (Frontend / tạm thời): AJAX action, nonce, id/name/class HTML, kiểu field admin custom, query param,
 *   tên object JS, mã lỗi WP_Error/REST, nguồn WC_Logger, filter PHP runtime → giữ nguyên cho tới GĐ3.
 *
 * NGUYÊN TẮC BẮT BUỘC: Khi thêm bất kỳ định danh lưu trữ / giao tiếp ngoài (nhóm P) mới nào
 * cho module Shop, BẮT BUỘC khai báo tường minh trong lớp này thay vì viết chuỗi trực tiếp.
 *
 * @package LacaDev
 */

namespace App\Features\Shop\Support;

use InvalidArgumentException;
use wpdb;

if (!defined('ABSPATH')) {
    exit;
}

final class Names
{
    public const MODE_LEGACY = 'legacy';
    public const MODE_LACA = 'laca';

    public const NAMING_OPTION = 'laca_shop_naming';
    public const LEGACY_ROUTES_OPTION = 'laca_shop_legacy_routes';

    public const AS_GROUP_LEGACY = 'lix-shop';
    public const AS_GROUP_LACA = 'laca-shop';

    public const EMAIL_ID_LEGACY = 'lix_customer_shipped';
    public const EMAIL_ID_LACA = 'laca_customer_shipped';

    public const EMAIL_KEY_LEGACY = 'LixEmailShipped';
    public const EMAIL_KEY_LACA = 'LacaShopEmailShipped';

    public const ORDER_PREFIX_LEGACY = 'LIX';
    public const ORDER_PREFIX_LACA = 'DH';

    public const REST_NS_LEGACY = 'lix/v1';
    public const REST_NS_LACA = 'laca-shop/v1';

    /**
     * Option cài đặt, option nội bộ và khoá session WC (logical => legacy).
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const OPTIONS = [
        // Thanh toán & Chuyển khoản
        'bank_bin'                   => 'lix_shop_bank_bin',
        'bank_account_no'            => 'lix_shop_bank_account_no',
        'bank_account_name'          => 'lix_shop_bank_account_name',
        'bank_qr_template'           => 'lix_shop_bank_qr_template',
        'order_code_prefix'          => 'lix_shop_order_code_prefix',
        'paypal_fee_percent'         => 'lix_shop_paypal_fee_percent',
        'paypal_gateway_ids'         => 'lix_shop_paypal_gateway_ids',
        'paypal_usd_enabled'         => 'lix_shop_paypal_usd_enabled',
        'usd_vnd_rate'               => 'lix_shop_usd_vnd_rate',
        'sepay_enabled'              => 'lix_shop_sepay_enabled',
        'sepay_api_key'              => 'lix_shop_sepay_api_key',
        'paypal_usd_rate'            => 'lix_paypal_usd_rate',

        // Đơn hàng
        'unpaid_timeout_hours'       => 'lix_shop_unpaid_timeout_hours',
        'tracking_page_id'           => 'lix_shop_tracking_page_id',
        'ship_auto_create_on_packing' => 'lix_ship_auto_create_on_packing',

        // Kho & đóng gói
        'ship_sender_name'           => 'lix_ship_sender_name',
        'ship_sender_phone'          => 'lix_ship_sender_phone',
        'ship_sender_address'        => 'lix_ship_sender_address',
        'ship_sender_province_id'    => 'lix_ship_sender_province_id',
        'ship_sender_district_id'    => 'lix_ship_sender_district_id',
        'ship_sender_ward_code'      => 'lix_ship_sender_ward_code',
        'ship_packaging_weight_g'    => 'lix_ship_packaging_weight_g',
        'ship_default_item_weight_g' => 'lix_ship_default_item_weight_g',
        'ship_box_length_cm'         => 'lix_ship_box_length_cm',
        'ship_box_width_cm'          => 'lix_ship_box_width_cm',
        'ship_box_height_cm'         => 'lix_ship_box_height_cm',
        'ship_required_note'         => 'lix_ship_required_note',
        'ship_insurance'             => 'lix_ship_insurance',

        // Người gửi & chính sách quốc tế
        'ship_intl_company'          => 'lix_ship_intl_company',
        'ship_intl_contact'          => 'lix_ship_intl_contact',
        'ship_intl_phone'            => 'lix_ship_intl_phone',
        'ship_intl_email'            => 'lix_ship_intl_email',
        'ship_intl_address_1'        => 'lix_ship_intl_address_1',
        'ship_intl_address_2'        => 'lix_ship_intl_address_2',
        'ship_intl_city'             => 'lix_ship_intl_city',
        'ship_intl_postcode'         => 'lix_ship_intl_postcode',
        'ship_intl_state'            => 'lix_ship_intl_state',
        'ship_intl_tax_id'           => 'lix_ship_intl_tax_id',
        'ship_intl_incoterm'         => 'lix_ship_intl_incoterm',
        'ship_intl_surcharge_pct'    => 'lix_ship_intl_surcharge_pct',
        'ship_intl_blocked_countries' => 'lix_ship_intl_blocked_countries',

        // GHN
        'ghn_enabled'                => 'lix_ghn_enabled',
        'ghn_sandbox'                => 'lix_ghn_sandbox',
        'ghn_token'                  => 'lix_ghn_token',
        'ghn_shop_id'                => 'lix_ghn_shop_id',
        'ghn_webhook_secret'         => 'lix_ghn_webhook_secret',

        // Viettel Post
        'vtp_enabled'                => 'lix_vtp_enabled',
        'vtp_sandbox'                => 'lix_vtp_sandbox',
        'vtp_token'                  => 'lix_vtp_token',
        'vtp_username'               => 'lix_vtp_username',
        'vtp_password'               => 'lix_vtp_password',
        'vtp_inventory_id'           => 'lix_vtp_inventory_id',
        'vtp_services'               => 'lix_vtp_services',
        'vtp_order_note'             => 'lix_vtp_order_note',
        'viettelpost_webhook_secret' => 'lix_viettelpost_webhook_secret',

        // DHL Express
        'dhl_enabled'                => 'lix_dhl_enabled',
        'dhl_sandbox'                => 'lix_dhl_sandbox',
        'dhl_api_key'                => 'lix_dhl_api_key',
        'dhl_api_secret'             => 'lix_dhl_api_secret',
        'dhl_account_number'         => 'lix_dhl_account_number',
        'dhl_products'               => 'lix_dhl_products',
        'dhl_invoice'                => 'lix_dhl_invoice',

        // UPS
        'ups_enabled'                => 'lix_ups_enabled',
        'ups_sandbox'                => 'lix_ups_sandbox',
        'ups_client_id'              => 'lix_ups_client_id',
        'ups_client_secret'          => 'lix_ups_client_secret',
        'ups_shipper_number'         => 'lix_ups_shipper_number',
        'ups_services'               => 'lix_ups_services',
        'ups_negotiated'             => 'lix_ups_negotiated',
    ];

    /**
     * Tiền tố option nội bộ (khoá/claim) và transient động (logical => legacy).
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const OPTION_PREFIXES = [
        'sepay_txn_'      => 'lix_sepay_txn_',
        'sepay_lock_'     => 'lix_sepay_lock_',
        'order_lock_'     => 'lix_order_lock_',
        'ship_lock_'      => 'lix_ship_lock_',
        'quote_'          => 'lix_quote_',
        'ghn_md_'         => 'lix_ghn_md_',
        'vtp_md_'         => 'lix_vtp_md_',
        'vtp_map_'        => 'lix_vtp_map_',
        'vtp_token_'      => 'lix_vtp_token_',
        'vtp_inv_'        => 'lix_vtp_inv_',
        'vtp_down_'       => 'lix_vtp_down_',
        'dhl_down_'       => 'lix_dhl_down_',
        'ups_token_'      => 'lix_ups_token_',
        'ups_down_'       => 'lix_ups_down_',
        'health_rl_'      => 'lix_health_rl_',
        'ship_no_weight_' => 'lix_ship_no_weight_',
        'track_fail_'     => 'lix_track_fail_',
        'trk_unk_'        => 'lix_trk_unk_',
    ];

    /**
     * Meta đơn hàng (`wc_orders_meta` / `postmeta`).
     * Tên mới ở chế độ `laca`: `_laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const ORDER_META = [
        'locale'              => '_lix_locale',
        'reminded'            => '_lix_reminded',
        'paypal_fee'          => '_lix_paypal_fee',
        'usd_vnd_rate'        => '_lix_usd_vnd_rate',
        'paypal_usd_amount'   => '_lix_paypal_usd_amount',
        'bank_txns'           => '_lix_bank_txns',
        'paid_amount'         => '_lix_paid_amount',
        'ship_province_id'    => '_lix_ship_province_id',
        'ship_district_id'    => '_lix_ship_district_id',
        'ship_ward_code'      => '_lix_ship_ward_code',
        'ship_address_mode'   => '_lix_ship_address_mode',
        'vtp_province_id'     => '_lix_vtp_province_id',
        'vtp_district_id'     => '_lix_vtp_district_id',
        'vtp_ward_id'         => '_lix_vtp_ward_id',
        'shipments'           => '_lix_shipments',
        'ship_docs'           => '_lix_ship_docs',
        'tracking_numbers'    => '_lix_tracking_numbers',
        'poll_carriers'       => '_lix_poll_carriers',
        'tracking_events'     => '_lix_tracking_events',
        'tracking_status'     => '_lix_tracking_status',
        'tracking_checked_at' => '_lix_tracking_checked_at',
        'shipped_emailed'     => '_lix_shipped_emailed',
    ];

    /**
     * Meta dòng vận chuyển trên đơn (`woocommerce_order_itemmeta`, tạo từ `meta_data` của shipping rate).
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}` (KHÔNG có `_` đầu để giữ nguyên độ hiển thị như legacy).
     *
     * @var array<string, string>
     */
    public const ITEM_META = [
        'carrier'  => 'lix_carrier',
        'service'  => 'lix_service',
        'fallback' => 'lix_fallback',
    ];

    /**
     * Tên Carbon field của sản phẩm (meta thật trong `postmeta` tự có thêm `_` ở đầu).
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const PRODUCT_META = [
        'hs_code'         => 'lix_hs_code',
        'origin_country'  => 'lix_origin_country',
        'customs_desc_en' => 'lix_customs_desc_en',
    ];

    /**
     * Meta người dùng (`usermeta`).
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const USER_META = [
        'health_notice_dismissed_until' => 'lix_shop_health_notice_dismissed_until',
    ];

    /**
     * Slug trạng thái đơn hàng tuỳ biến (không gồm `wc-`; kiểm độ dài `'wc-' . slug <= 20`).
     * Tên mới ở chế độ `laca`: `laca-{logical}`.
     *
     * @var array<string, string>
     */
    public const STATUSES = [
        'packing' => 'lix-packing',
        'shipped' => 'lix-shipped',
    ];

    /**
     * Method ID phương thức vận chuyển WooCommerce.
     * Tên mới ở chế độ `laca`: `laca_{logical}`.
     *
     * @var array<string, string>
     */
    public const METHODS = [
        'ghn'         => 'lix_ghn',
        'viettelpost' => 'lix_viettelpost',
        'dhl'         => 'lix_dhl',
        'ups'         => 'lix_ups',
    ];

    /**
     * Section ID trong WooCommerce › Settings › Advanced.
     * Tên mới ở chế độ `laca`: `laca_shop` (khi logical = '') hoặc `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const SECTIONS = [
        ''       => 'lix_shop',
        'guide'  => 'lix_shop_guide',
        'health' => 'lix_shop_health',
    ];

    /**
     * Hook Action Scheduler.
     * Tên mới ở chế độ `laca`: `laca_shop_{logical}`.
     *
     * @var array<string, string>
     */
    public const AS_HOOKS = [
        'cancel_unpaid'    => 'lix_shop_cancel_unpaid',
        'remind_unpaid'    => 'lix_shop_remind_unpaid',
        'sepay_cleanup'    => 'lix_shop_sepay_cleanup',
        'ship_auto_create' => 'lix_ship_auto_create',
        'ship_poll'        => 'lix_ship_poll',
    ];

    /**
     * Tên trường địa chỉ VN ở checkout và key trong `$package['destination']`.
     * Tên mới ở chế độ `laca`: `laca_{logical}`.
     *
     * @var array<string, string>
     */
    public const CHECKOUT_FIELDS = [
        'province'    => 'lix_province',
        'district'    => 'lix_district',
        'ward'        => 'lix_ward',
        'province_id' => 'lix_province_id',
        'district_id' => 'lix_district_id',
        'ward_code'   => 'lix_ward_code',
    ];

    private static ?string $cachedMode = null;

    /**
     * Bảng tra ngược `legacy => logical` cho `OPTIONS`, khởi tạo lười 1 lần.
     *
     * @var array<string, string>|null
     */
    private static ?array $legacyOptionReverse = null;

    /**
     * Xác định chế độ đặt tên hiện tại (`legacy` hoặc `laca`), cache trong request.
     *
     * Thứ tự ưu tiên:
     * 1. Hằng `LACA_SHOP_NAMING` (dùng cho test hoặc ép tay trong wp-config).
     * 2. Option `laca_shop_naming` trong DB.
     * 3. Chưa có option → chạy `detect()` đúng 1 lần rồi lưu `laca_shop_naming` (autoload=true).
     */
    public static function mode(): string
    {
        if (self::$cachedMode !== null) {
            return self::$cachedMode;
        }

        if (defined('LACA_SHOP_NAMING')) {
            $constVal = strtolower(trim((string) constant('LACA_SHOP_NAMING')));
            if ($constVal === self::MODE_LEGACY || $constVal === self::MODE_LACA) {
                self::$cachedMode = $constVal;
                return self::$cachedMode;
            }
        }

        if (function_exists('get_option')) {
            $saved = strtolower(trim((string) get_option(self::NAMING_OPTION, '')));
            if ($saved === self::MODE_LEGACY || $saved === self::MODE_LACA) {
                self::$cachedMode = $saved;
                return self::$cachedMode;
            }
        }

        $detected = self::detect();
        if (function_exists('update_option')) {
            update_option(self::NAMING_OPTION, $detected, true);
        }

        self::$cachedMode = $detected;
        return self::$cachedMode;
    }

    /**
     * Dò DB (chỉ đọc, `LIMIT 1`, dừng ngay khi gặp dữ liệu cũ) để quyết định `legacy` hay `laca`.
     */
    public static function detect(): string
    {
        global $wpdb;

        if (!isset($wpdb) || !($wpdb instanceof wpdb)) {
            return self::MODE_LACA;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Chạy 1 lần duy nhất khi site chưa có option laca_shop_naming.
        // 1. Option của module Shop (danh sách tường minh trong OPTIONS + tiền tố `lix_shop_%`, tránh dính `lix_newsletter_*`)
        $legacyOptions = array_values(self::OPTIONS);
        $placeholders = implode(',', array_fill(0, count($legacyOptions), '%s'));
        $optionParams = array_merge($legacyOptions, [$wpdb->esc_like('lix_shop_') . '%']);
        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->options} WHERE option_name IN ({$placeholders}) OR option_name LIKE %s LIMIT 1",
                ...$optionParams
            )
        );
        if ($found !== null) {
            return self::MODE_LEGACY;
        }

        // 2. Shipping zone methods `lix_%`
        $zoneMethodsTable = $wpdb->prefix . 'woocommerce_shipping_zone_methods';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $zoneMethodsTable)) === $zoneMethodsTable) {
            $found = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT 1 FROM {$zoneMethodsTable} WHERE method_id LIKE %s LIMIT 1",
                    $wpdb->esc_like('lix_') . '%'
                )
            );
            if ($found !== null) {
                return self::MODE_LEGACY;
            }
        }

        // 3. Meta đơn `_lix_%` (HPOS + postmeta)
        $hposMetaTable = $wpdb->prefix . 'wc_orders_meta';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hposMetaTable)) === $hposMetaTable) {
            $found = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT 1 FROM {$hposMetaTable} WHERE meta_key LIKE %s LIMIT 1",
                    $wpdb->esc_like('_lix_') . '%'
                )
            );
            if ($found !== null) {
                return self::MODE_LEGACY;
            }
        }

        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key LIKE %s LIMIT 1",
                $wpdb->esc_like('_lix_') . '%'
            )
        );
        if ($found !== null) {
            return self::MODE_LEGACY;
        }

        // 4. Status đơn `wc-lix-%` (HPOS + posts)
        $hposOrdersTable = $wpdb->prefix . 'wc_orders';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $hposOrdersTable)) === $hposOrdersTable) {
            $found = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT 1 FROM {$hposOrdersTable} WHERE status LIKE %s LIMIT 1",
                    $wpdb->esc_like('wc-lix-') . '%'
                )
            );
            if ($found !== null) {
                return self::MODE_LEGACY;
            }
        }

        $found = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT 1 FROM {$wpdb->posts} WHERE post_status LIKE %s LIMIT 1",
                $wpdb->esc_like('wc-lix-') . '%'
            )
        );
        if ($found !== null) {
            return self::MODE_LEGACY;
        }
        // phpcs:enable

        return self::MODE_LACA;
    }

    public static function isLegacy(): bool
    {
        return self::mode() === self::MODE_LEGACY;
    }

    /**
     * Xoá cache chế độ trong request hiện tại (chỉ dùng cho kiểm thử).
     */
    public static function reset(): void
    {
        self::$cachedMode = null;
    }

    public static function option(string $logical): string
    {
        if (!array_key_exists($logical, self::OPTIONS)) {
            self::unknownKey('option', $logical);
            return '';
        }

        return self::isLegacy() ? self::OPTIONS[$logical] : 'laca_shop_' . $logical;
    }

    public static function optionPrefix(string $logical): string
    {
        if (!array_key_exists($logical, self::OPTION_PREFIXES)) {
            self::unknownKey('optionPrefix', $logical);
            return '';
        }

        return self::isLegacy() ? self::OPTION_PREFIXES[$logical] : 'laca_shop_' . $logical;
    }

    public static function transient(string $logical): string
    {
        return self::option($logical);
    }

    public static function orderMeta(string $logical): string
    {
        if (!array_key_exists($logical, self::ORDER_META)) {
            self::unknownKey('orderMeta', $logical);
            return '';
        }

        return self::isLegacy() ? self::ORDER_META[$logical] : '_laca_shop_' . $logical;
    }

    public static function itemMeta(string $logical): string
    {
        if (!array_key_exists($logical, self::ITEM_META)) {
            self::unknownKey('itemMeta', $logical);
            return '';
        }

        return self::isLegacy() ? self::ITEM_META[$logical] : 'laca_shop_' . $logical;
    }

    public static function productMeta(string $logical): string
    {
        if (!array_key_exists($logical, self::PRODUCT_META)) {
            self::unknownKey('productMeta', $logical);
            return '';
        }

        return self::isLegacy() ? self::PRODUCT_META[$logical] : 'laca_shop_' . $logical;
    }

    public static function userMeta(string $logical): string
    {
        if (!array_key_exists($logical, self::USER_META)) {
            self::unknownKey('userMeta', $logical);
            return '';
        }

        return self::isLegacy() ? self::USER_META[$logical] : 'laca_shop_' . $logical;
    }

    public static function status(string $logical): string
    {
        if (!array_key_exists($logical, self::STATUSES)) {
            self::unknownKey('status', $logical);
            return '';
        }

        return self::isLegacy() ? self::STATUSES[$logical] : 'laca-' . $logical;
    }

    public static function wcStatus(string $logical): string
    {
        $slug = self::status($logical);

        return $slug !== '' ? 'wc-' . $slug : '';
    }

    public static function method(string $logical): string
    {
        if (!array_key_exists($logical, self::METHODS)) {
            self::unknownKey('method', $logical);
            return '';
        }

        return self::isLegacy() ? self::METHODS[$logical] : 'laca_' . $logical;
    }

    public static function section(string $logical = ''): string
    {
        if (!array_key_exists($logical, self::SECTIONS)) {
            self::unknownKey('section', $logical);
            return '';
        }

        if (self::isLegacy()) {
            return self::SECTIONS[$logical];
        }

        return $logical === '' ? 'laca_shop' : 'laca_shop_' . $logical;
    }

    public static function asHook(string $logical): string
    {
        if (!array_key_exists($logical, self::AS_HOOKS)) {
            self::unknownKey('asHook', $logical);
            return '';
        }

        return self::isLegacy() ? self::AS_HOOKS[$logical] : 'laca_shop_' . $logical;
    }

    public static function asGroup(): string
    {
        return self::isLegacy() ? self::AS_GROUP_LEGACY : self::AS_GROUP_LACA;
    }

    public static function checkoutField(string $logical): string
    {
        if (!array_key_exists($logical, self::CHECKOUT_FIELDS)) {
            self::unknownKey('checkoutField', $logical);
            return '';
        }

        return self::isLegacy() ? self::CHECKOUT_FIELDS[$logical] : 'laca_' . $logical;
    }

    public static function emailId(): string
    {
        return self::isLegacy() ? self::EMAIL_ID_LEGACY : self::EMAIL_ID_LACA;
    }

    public static function emailKey(): string
    {
        return self::isLegacy() ? self::EMAIL_KEY_LEGACY : self::EMAIL_KEY_LACA;
    }

    public static function defaultOrderPrefix(): string
    {
        return self::isLegacy() ? self::ORDER_PREFIX_LEGACY : self::ORDER_PREFIX_LACA;
    }

    public static function restNamespace(): string
    {
        return self::isLegacy() ? self::REST_NS_LEGACY : self::REST_NS_LACA;
    }

    /**
     * Danh sách REST namespace cần đăng ký:
     * - Chế độ `legacy`: cả `lix/v1` lẫn `laca-shop/v1` để đổi URL webhook dần mà không gián đoạn.
     * - Chế độ `laca`: `laca-shop/v1`, kèm `lix/v1` khi option `laca_shop_legacy_routes` === 'yes'.
     *
     * @return string[]
     */
    public static function restNamespaces(): array
    {
        if (self::isLegacy()) {
            return [self::REST_NS_LEGACY, self::REST_NS_LACA];
        }

        $namespaces = [self::REST_NS_LACA];
        if (function_exists('get_option') && get_option(self::LEGACY_ROUTES_OPTION, 'no') === 'yes') {
            $namespaces[] = self::REST_NS_LEGACY;
        }

        return $namespaces;
    }

    /**
     * Tra ngược từ tên option/prefix cũ (`lix_*`) ra key logical (dùng cho tương thích ngược).
     */
    public static function fromLegacyOption(string $legacy): ?string
    {
        if (self::$legacyOptionReverse === null) {
            self::$legacyOptionReverse = array_flip(self::OPTIONS);
        }

        if (isset(self::$legacyOptionReverse[$legacy])) {
            return self::$legacyOptionReverse[$legacy];
        }

        foreach (self::OPTION_PREFIXES as $logicalPrefix => $legacyPrefix) {
            if (strpos($legacy, $legacyPrefix) === 0) {
                return $logicalPrefix . substr($legacy, strlen($legacyPrefix));
            }
        }

        return null;
    }

    /**
     * Kiểm tra tên option / transient (trong hook `added_option`, `setted_transient`…) có thuộc module Shop không.
     */
    public static function isOwnOptionOrTransient(string $name): bool
    {
        if (self::isLegacy()) {
            return strpos($name, 'lix_') === 0
                || strpos($name, '_transient_lix_') === 0
                || strpos($name, 'laca_shop_') === 0
                || strpos($name, '_transient_laca_shop_') === 0;
        }

        return strpos($name, 'laca_shop_') === 0
            || strpos($name, '_transient_laca_shop_') === 0;
    }

    /**
     * Kiểm tra tên option có thuộc danh sách `OPTIONS` (theo key logical).
     */
    public static function hasOption(string $logical): bool
    {
        return array_key_exists($logical, self::OPTIONS);
    }

    /**
     * Giải tên option lưu DB từ key logical hoặc key legacy (`lix_*`) cho `ShopSettings::get()`.
     * Trả null nếu không khớp key nào đã khai báo.
     */
    public static function resolveOption(string $key): ?string
    {
        if (array_key_exists($key, self::OPTIONS)) {
            return self::option($key);
        }

        if (strpos($key, 'lix_') === 0) {
            $logical = self::fromLegacyOption($key);
            if ($logical !== null && array_key_exists($logical, self::OPTIONS)) {
                return self::option($logical);
            }
        }

        return null;
    }

    /**
     * Bảng ánh xạ đầy đủ `[loại => [logical => ['legacy' => ..., 'laca' => ...]]]` phục vụ kiểm thử & migrator GĐ4.
     *
     * @return array<string, array<string, array{legacy: string, laca: string}>>
     */
    public static function map(): array
    {
        $build = static function (array $table, callable $lacaBuilder): array {
            $out = [];
            foreach ($table as $logical => $legacy) {
                $out[(string) $logical] = [
                    'legacy' => (string) $legacy,
                    'laca'   => (string) $lacaBuilder((string) $logical),
                ];
            }
            return $out;
        };

        return [
            'option' => $build(self::OPTIONS, static fn (string $k): string => 'laca_shop_' . $k),
            'option_prefix' => $build(self::OPTION_PREFIXES, static fn (string $k): string => 'laca_shop_' . $k),
            'order_meta' => $build(self::ORDER_META, static fn (string $k): string => '_laca_shop_' . $k),
            'item_meta' => $build(self::ITEM_META, static fn (string $k): string => 'laca_shop_' . $k),
            'product_meta' => $build(self::PRODUCT_META, static fn (string $k): string => 'laca_shop_' . $k),
            'user_meta' => $build(self::USER_META, static fn (string $k): string => 'laca_shop_' . $k),
            'status' => $build(self::STATUSES, static fn (string $k): string => 'laca-' . $k),
            'method' => $build(self::METHODS, static fn (string $k): string => 'laca_' . $k),
            'section' => $build(self::SECTIONS, static fn (string $k): string => $k === '' ? 'laca_shop' : 'laca_shop_' . $k),
            'as_hook' => $build(self::AS_HOOKS, static fn (string $k): string => 'laca_shop_' . $k),
            'as_group' => [
                'default' => [
                    'legacy' => self::AS_GROUP_LEGACY,
                    'laca'   => self::AS_GROUP_LACA,
                ],
            ],
            'checkout_field' => $build(self::CHECKOUT_FIELDS, static fn (string $k): string => 'laca_' . $k),
            'email' => [
                'id'  => [
                    'legacy' => self::EMAIL_ID_LEGACY,
                    'laca'   => self::EMAIL_ID_LACA,
                ],
                'key' => [
                    'legacy' => self::EMAIL_KEY_LEGACY,
                    'laca'   => self::EMAIL_KEY_LACA,
                ],
            ],
            'rest' => [
                'namespace' => [
                    'legacy' => self::REST_NS_LEGACY,
                    'laca'   => self::REST_NS_LACA,
                ],
            ],
            'order_prefix' => [
                'default' => [
                    'legacy' => self::ORDER_PREFIX_LEGACY,
                    'laca'   => self::ORDER_PREFIX_LACA,
                ],
            ],
        ];
    }

    /**
     * Báo lỗi khi truy cập key chưa khai báo trong `Names`.
     */
    private static function unknownKey(string $method, string $key): void
    {
        $message = sprintf('Unknown Shop Names::%s key "%s".', $method, $key);
        if (function_exists('_doing_it_wrong')) {
            _doing_it_wrong(self::class . '::' . $method, esc_html($message), '2.0.0');
        }

        if (defined('WP_DEBUG') && constant('WP_DEBUG')) {
            throw new InvalidArgumentException($message);
        }
    }
}
