<?php

/**
 * Bộ kiểm tra tình trạng cấu hình cửa hàng trước khi chạy thật (chỉ đọc, không gọi mạng).
 *
 * - Gom 7 nhóm kiểm tra: Website, Thanh toán, Kho & đóng gói, Vận chuyển nội địa,
 *   Vận chuyển quốc tế, Vùng giao hàng (WC Shipping Zones) và Tự động hoá.
 * - Kết quả cache bằng `wp_cache` trong cùng request (tự xoá khi option/transient/sản phẩm đổi);
 *   KHÔNG dùng transient để số liệu luôn tươi khi admin mở trang.
 * - Tuyệt đối KHÔNG in giá trị khoá API, secret, token, mật khẩu hay số tài khoản đầy đủ.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use App\Features\Shop\Checkout\PaypalFee;
use App\Features\Shop\Payment\SepayWebhook;
use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Carriers\DhlClient;
use App\Features\Shop\Shipping\Carriers\GhnAddress;
use App\Features\Shop\Shipping\Carriers\UpsClient;
use App\Features\Shop\Shipping\Carriers\VtpClient;
use App\Features\Shop\Shipping\Methods\ApiShippingMethod;
use App\Features\Shop\Shipping\PackageBuilder;
use App\Features\Shop\Shipping\ShippingWebhook;
use ActionScheduler_Store;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WP_Post;
use wpdb;

if (!defined('ABSPATH')) {
    exit;
}

class ShopHealth
{
    public const SEVERITY_OK = 'ok';
    public const SEVERITY_WARN = 'warn';
    public const SEVERITY_ERROR = 'error';
    public const SEVERITY_OFF = 'off';

    public const CACHE_KEY = 'checks';

    /** @deprecated Dùng Names::section('health'). */
    public const CACHE_GROUP = Names::SECTIONS['health'];

    private static bool $invalidationRegistered = false;
    private static bool $nonPersistentRegistered = false;

    /**
     * Đăng ký group cache chỉ sống trong request (`non-persistent`) và xoá cache `wp_cache`
     * khi option/transient/sản phẩm thay đổi.
     */
    public static function registerCacheInvalidation(): void
    {
        if (self::$invalidationRegistered) {
            return;
        }
        self::$invalidationRegistered = true;

        if (function_exists('wp_cache_add_non_persistent_groups')) {
            wp_cache_add_non_persistent_groups([Names::section('health')]);
            self::$nonPersistentRegistered = true;
        }

        $on_option = static function ($option): void {
            if (!is_string($option)) {
                return;
            }
            if (
                Names::isOwnOptionOrTransient($option)
                || strpos($option, 'woocommerce_') === 0
            ) {
                self::clearCache();
            }
        };

        add_action('added_option', $on_option, 10, 1);
        add_action('updated_option', $on_option, 10, 1);
        add_action('deleted_option', $on_option, 10, 1);

        $on_transient = static function ($transient): void {
            if (is_string($transient) && Names::isOwnOptionOrTransient($transient)) {
                self::clearCache();
            }
        };
        add_action('setted_transient', $on_transient, 10, 1);
        add_action('deleted_transient', $on_transient, 10, 1);

        add_action('save_post_product', [__CLASS__, 'clearCache']);
        add_action('save_post_product_variation', [__CLASS__, 'clearCache']);
        add_action('save_post_page', [__CLASS__, 'clearCache']);
        add_action('woocommerce_shipping_zone_method_added', [__CLASS__, 'clearCache']);
        add_action('woocommerce_shipping_zone_method_deleted', [__CLASS__, 'clearCache']);
        add_action('woocommerce_shipping_zone_method_status_toggled', [__CLASS__, 'clearCache']);
    }

    /**
     * Kiểm tra group cache `lix_shop_health` đã được đăng ký vào nhóm non-persistent trong request này chưa.
     */
    public static function isNonPersistentRegistered(): bool
    {
        return self::$nonPersistentRegistered;
    }

    /**
     * Xoá cache kết quả kiểm tra trong request hiện tại.
     */
    public static function clearCache(): void
    {
        wp_cache_delete(self::CACHE_KEY, Names::section('health'));
    }

    /**
     * Nhãn hiển thị theo nhóm kiểm tra (thứ tự hiển thị chuẩn).
     *
     * @return array<string, string>
     */
    public static function groupLabels(): array
    {
        return [
            'website'       => __('Website', 'laca'),
            'payment'       => _x('Thanh toán', 'health check group', 'laca'),
            'warehouse'     => __('Kho & đóng gói', 'laca'),
            'domestic'      => __('Vận chuyển nội địa', 'laca'),
            'international' => __('Vận chuyển quốc tế', 'laca'),
            'zones'         => __('Vùng giao hàng', 'laca'),
            'automation'    => __('Tự động hoá', 'laca'),
        ];
    }

    /**
     * Trả loại môi trường WordPress hiện tại (mở filter `lix_shop_health_environment_type` cho kiểm thử).
     */
    public static function environmentType(): string
    {
        $env = function_exists('wp_get_environment_type') ? (string) wp_get_environment_type() : 'production';
        $filtered = apply_filters('lix_shop_health_environment_type', $env);

        return is_string($filtered) && $filtered !== '' ? $filtered : 'production';
    }

    /**
     * Chạy toàn bộ danh sách kiểm tra (cache trong request bằng `wp_cache`).
     *
     * Mỗi phần tử luôn có đủ 6 khoá bắt buộc:
     * `id`, `group`, `severity` (`ok|warn|error|off`), `label`, `detail`, `fix_url`
     * kèm các khoá tuỳ chọn cho giao diện (`links`, `carrier`, `can_test`).
     *
     * @param bool $force Bỏ qua `wp_cache` và tính lại ngay.
     * @return array<int, array<string, mixed>>
     */
    public static function checks(bool $force = false): array
    {
        if (!$force) {
            $cached = wp_cache_get(self::CACHE_KEY, Names::section('health'));
            if (is_array($cached)) {
                return $cached;
            }
        }

        $items = array_merge(
            self::websiteChecks(),
            self::paymentChecks(),
            self::warehouseChecks(),
            self::domesticCarrierChecks(),
            self::internationalCarrierChecks(),
            self::shippingZoneChecks(),
            self::automationChecks()
        );

        wp_cache_set(self::CACHE_KEY, $items, Names::section('health'));

        return $items;
    }

    /**
     * Đếm tổng số mục theo từng mức độ (`error`, `warn`, `ok`, `off`).
     *
     * @param array<int, array<string, mixed>> $checks
     * @return array{error: int, warn: int, ok: int, off: int}
     */
    public static function summary(array $checks): array
    {
        $counts = [
            self::SEVERITY_ERROR => 0,
            self::SEVERITY_WARN  => 0,
            self::SEVERITY_OK    => 0,
            self::SEVERITY_OFF   => 0,
        ];

        foreach ($checks as $check) {
            $sev = isset($check['severity']) ? (string) $check['severity'] : '';
            if (isset($counts[$sev])) {
                $counts[$sev]++;
            }
        }

        return $counts;
    }

    /**
     * Đếm sản phẩm & biến thể đang bán thiếu cân nặng bằng tối đa 2 truy vấn `$wpdb->prepare`
     * (1 truy vấn `COUNT` + 1 truy vấn `LIMIT 10` khi có sản phẩm thiếu; không lặp `wc_get_product`).
     *
     * @return array{count: int, items: array<int, array{id: int, edit_id: int, title: string, url: string}>}
     */
    public static function missingWeightStats(): array
    {
        global $wpdb;

        if (!isset($wpdb) || !($wpdb instanceof wpdb)) {
            return ['count' => 0, 'items' => []];
        }

        $from_where = "
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm_w
                ON pm_w.post_id = p.ID AND pm_w.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pm_v
                ON pm_v.post_id = p.ID AND pm_v.meta_key = %s
            LEFT JOIN {$wpdb->posts} parent_p
                ON p.post_type = %s AND parent_p.ID = p.post_parent
            LEFT JOIN {$wpdb->postmeta} parent_w
                ON p.post_type = %s AND parent_w.post_id = p.post_parent AND parent_w.meta_key = %s
            WHERE p.post_status = %s
              AND (
                  (p.post_type = %s AND NOT EXISTS (
                      SELECT 1 FROM {$wpdb->posts} c
                      WHERE c.post_parent = p.ID AND c.post_type = %s AND c.post_status = %s
                  ))
                  OR (p.post_type = %s AND parent_p.post_status = %s)
              )
              AND (pm_v.meta_value IS NULL OR pm_v.meta_value <> %s)
              AND (
                  pm_w.meta_value IS NULL
                  OR TRIM(pm_w.meta_value) = ''
                  OR CAST(pm_w.meta_value AS DECIMAL(12,4)) <= 0
              )
              AND (
                  p.post_type <> %s
                  OR parent_w.meta_value IS NULL
                  OR TRIM(parent_w.meta_value) = ''
                  OR CAST(parent_w.meta_value AS DECIMAL(12,4)) <= 0
              )
        ";

        $params = [
            '_weight',
            '_virtual',
            'product_variation',
            'product_variation',
            '_weight',
            'publish',
            'product',
            'product_variation',
            'publish',
            'product_variation',
            'publish',
            'yes',
            'product_variation',
        ];

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Truy vấn gom đếm sản phẩm thiếu cân nặng không lặp wc_get_product.
        $count = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(DISTINCT p.ID) {$from_where}", ...$params)
        );

        if ($count <= 0) {
            // phpcs:enable
            return ['count' => 0, 'items' => []];
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_type, p.post_parent {$from_where} GROUP BY p.ID ORDER BY p.ID ASC LIMIT 10",
                ...$params
            ),
            ARRAY_A
        );
        // phpcs:enable

        $items = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $pid = absint($row['ID'] ?? 0);
                $parent_id = absint($row['post_parent'] ?? 0);
                $edit_id = ($row['post_type'] ?? '') === 'product_variation' && $parent_id > 0 ? $parent_id : $pid;
                $title = sanitize_text_field((string) ($row['post_title'] ?? ''));
                if ($title === '') {
                    $title = sprintf('#%d', $pid);
                }

                $items[] = [
                    'id'      => $pid,
                    'edit_id' => $edit_id,
                    'title'   => $title,
                    'url'     => admin_url('post.php?post=' . $edit_id . '&action=edit'),
                ];
            }
        }

        return [
            'count' => $count,
            'items' => $items,
        ];
    }

    /**
     * Đếm sản phẩm đang bán chưa nhập mã HS (`_lix_hs_code` / `lix_hs_code`) bằng 1 truy vấn `$wpdb->prepare`.
     */
    public static function missingHsCodeCount(): int
    {
        global $wpdb;

        if (!isset($wpdb) || !($wpdb instanceof wpdb)) {
            return 0;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- 1 truy vấn đếm sản phẩm thiếu mã HS.
        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT p.ID)
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} pm_v
                     ON pm_v.post_id = p.ID AND pm_v.meta_key = %s
                 LEFT JOIN {$wpdb->postmeta} pm_hs1
                     ON pm_hs1.post_id = p.ID AND pm_hs1.meta_key = %s
                 LEFT JOIN {$wpdb->postmeta} pm_hs2
                     ON pm_hs2.post_id = p.ID AND pm_hs2.meta_key = %s
                 WHERE p.post_type = %s
                   AND p.post_status = %s
                   AND (pm_v.meta_value IS NULL OR pm_v.meta_value <> %s)
                   AND (pm_hs1.meta_value IS NULL OR TRIM(pm_hs1.meta_value) = '')
                   AND (pm_hs2.meta_value IS NULL OR TRIM(pm_hs2.meta_value) = '')",
                '_virtual',
                '_' . Names::productMeta('hs_code'),
                Names::productMeta('hs_code'),
                'product',
                'publish',
                'yes'
            )
        );
        // phpcs:enable

        return max(0, $count);
    }

    /**
     * Trả URL webhook công khai KHÔNG bao giờ kèm query string (`?token=...`).
     */
    public static function webhookUrlWithoutSecret(string $route): string
    {
        $url = rest_url(ltrim($route, '/'));
        $qpos = strpos($url, '?');

        return $qpos !== false ? substr($url, 0, $qpos) : $url;
    }

    /**
     * Che số tài khoản ngân hàng, chỉ giữ 4 chữ số cuối (`••••1234`).
     */
    public static function maskAccountLast4(string $account_no): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', $account_no);
        if ($digits === '') {
            return '';
        }
        if (strlen($digits) <= 4) {
            return '••••';
        }

        return '••••' . substr($digits, -4);
    }

    /**
     * Nhãn nguồn gốc khoá/secret (không bao giờ trả về giá trị thật).
     */
    public static function credentialSource(bool $has_constant, string $value): string
    {
        if ($has_constant) {
            return __('Đã có (từ wp-config)', 'laca');
        }
        if (trim($value) !== '') {
            return __('Đã có (ô cài đặt)', 'laca');
        }

        return __('Chưa có', 'laca');
    }

    /**
     * Nhóm 1: Website (HTTPS, tiền tệ VND, WP-Cron, file bản dịch tiếng Anh).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function websiteChecks(): array
    {
        $items = [];
        $env = self::environmentType();

        // 1.1 HTTPS
        $home = (string) home_url();
        if (stripos($home, 'https://') === 0) {
            $items[] = self::item(
                'site_https',
                'website',
                self::SEVERITY_OK,
                __('Kết nối bảo mật HTTPS', 'laca'),
                __('Địa chỉ website đã dùng HTTPS.', 'laca'),
                ''
            );
        } elseif ($env === 'production') {
            $items[] = self::item(
                'site_https',
                'website',
                self::SEVERITY_ERROR,
                __('Kết nối bảo mật HTTPS', 'laca'),
                __('Website chạy thật nhưng chưa dùng HTTPS — webhook vận chuyển, SePay và PayPal cần HTTPS để hoạt động.', 'laca'),
                admin_url('options-general.php')
            );
        } else {
            $items[] = self::item(
                'site_https',
                'website',
                self::SEVERITY_WARN,
                __('Kết nối bảo mật HTTPS', 'laca'),
                __('Đang chạy HTTP ở môi trường thử nghiệm — khi chạy thật bắt buộc bật HTTPS để nhận webhook và PayPal.', 'laca'),
                admin_url('options-general.php')
            );
        }

        // 1.2 Tiền tệ cửa hàng
        $currency = class_exists(Money::class) ? Money::storeCurrency() : strtoupper((string) get_option('woocommerce_currency', 'VND'));
        if ($currency === 'VND') {
            $items[] = self::item(
                'store_currency',
                'website',
                self::SEVERITY_OK,
                __('Tiền tệ cửa hàng', 'laca'),
                __('Đang dùng Việt Nam Đồng (VND).', 'laca'),
                ''
            );
        } else {
            $items[] = self::item(
                'store_currency',
                'website',
                self::SEVERITY_ERROR,
                __('Tiền tệ cửa hàng', 'laca'),
                sprintf(
                    /* translators: %s: mã tiền tệ hiện tại của cửa hàng */
                    __('Đang đặt là %s — hệ thống chuyển khoản VietQR, SePay và vận chuyển nội địa yêu cầu VND.', 'laca'),
                    $currency
                ),
                admin_url('admin.php?page=wc-settings&tab=general')
            );
        }

        // 1.3 WP-Cron
        if (defined('DISABLE_WP_CRON') && constant('DISABLE_WP_CRON')) {
            $items[] = self::item(
                'wp_cron',
                'website',
                self::SEVERITY_WARN,
                __('Lịch chạy nền (WP-Cron)', 'laca'),
                __('DISABLE_WP_CRON đang bật — cần chắc chắn hosting đã cài cron thật gọi wp-cron.php định kỳ.', 'laca'),
                ''
            );
        } else {
            $items[] = self::item(
                'wp_cron',
                'website',
                self::SEVERITY_OK,
                __('Lịch chạy nền (WP-Cron)', 'laca'),
                __('WP-Cron đang bật (có thể chuyển sang cron thật của hosting khi lưu lượng lớn).', 'laca'),
                ''
            );
        }

        // 1.4 Bản dịch tiếng Anh
        $mo_path = trailingslashit(get_stylesheet_directory()) . 'languages/en_US.mo';
        if (file_exists($mo_path)) {
            $items[] = self::item(
                'en_translation',
                'website',
                self::SEVERITY_OK,
                __('Bản dịch tiếng Anh', 'laca'),
                __('Đã có file bản dịch en_US.mo cho giao diện khách.', 'laca'),
                ''
            );
        } else {
            $items[] = self::item(
                'en_translation',
                'website',
                self::SEVERITY_WARN,
                __('Bản dịch tiếng Anh', 'laca'),
                __('Chưa thấy file bản dịch en_US.mo — khách xem trang tiếng Anh sẽ thấy câu tiếng Việt.', 'laca'),
                ''
            );
        }

        // 1.5 Trang tra cứu đơn cho khách không có tài khoản
        $items[] = self::trackingPageCheck();

        return $items;
    }

    /**
     * Kiểm tra trang tra cứu đơn hàng (`[woocommerce_order_tracking]`) và bản dịch tiếng Anh (nếu có Polylang).
     *
     * @return array<string, mixed>
     */
    private static function trackingPageCheck(): array
    {
        $page_id = ShopSettings::trackingPageId();
        $page = $page_id > 0 ? get_post($page_id) : null;

        if (!$page instanceof WP_Post || $page->post_type !== 'page' || $page->post_status !== 'publish') {
            return self::item(
                'tracking_page',
                'website',
                self::SEVERITY_WARN,
                __('Trang tra cứu đơn hàng', 'laca'),
                __('Chưa có trang tra cứu đơn cho khách không có tài khoản.', 'laca'),
                self::lixSettingsUrl('orders')
            );
        }

        $edit_url = admin_url('post.php?post=' . $page->ID . '&action=edit');
        $title = sanitize_text_field((string) $page->post_title);
        if ($title === '') {
            $title = sprintf('#%d', $page->ID);
        }

        if (!has_shortcode((string) $page->post_content, 'woocommerce_order_tracking')) {
            return self::item(
                'tracking_page',
                'website',
                self::SEVERITY_WARN,
                __('Trang tra cứu đơn hàng', 'laca'),
                sprintf(
                    /* translators: %s: tiêu đề trang tra cứu đơn đã chọn */
                    __('Trang "%s" chưa gắn shortcode [woocommerce_order_tracking].', 'laca'),
                    $title
                ),
                $edit_url
            );
        }

        if (function_exists('pll_get_post') && function_exists('pll_languages_list')) {
            $langs = pll_languages_list(['fields' => 'slug']);
            if (is_array($langs) && in_array('en', $langs, true)) {
                $en_id = absint(pll_get_post($page->ID, 'en'));
                if ($en_id <= 0 || get_post_status($en_id) !== 'publish') {
                    return self::item(
                        'tracking_page',
                        'website',
                        self::SEVERITY_WARN,
                        __('Trang tra cứu đơn hàng', 'laca'),
                        __('Trang tra cứu chưa có bản tiếng Anh.', 'laca'),
                        $edit_url
                    );
                }
            }
        }

        return self::item(
            'tracking_page',
            'website',
            self::SEVERITY_OK,
            __('Trang tra cứu đơn hàng', 'laca'),
            sprintf(
                /* translators: %s: tiêu đề trang tra cứu đơn đã cấu hình */
                __('Đã cấu hình trang "%s" có shortcode tra cứu đơn.', 'laca'),
                $title
            ),
            $edit_url
        );
    }

    /**
     * Nhóm 2: Thanh toán (BACS + VietQR, PayPal, PayPal USD + tỷ giá, SePay, tự huỷ đơn chưa trả).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function paymentChecks(): array
    {
        $items = [];
        $lix_bank_url = self::lixSettingsUrl('bank');
        $lix_payment_url = self::lixSettingsUrl('payment');
        $gateways = self::paymentGateways();

        // 2.1 BACS + VietQR
        $bacs_enabled = isset($gateways['bacs']) && ($gateways['bacs']->enabled ?? 'no') === 'yes';
        if (!$bacs_enabled) {
            $items[] = self::item(
                'payment_bacs',
                'payment',
                self::SEVERITY_OFF,
                __('Chuyển khoản ngân hàng (VietQR)', 'laca'),
                __('Cổng chuyển khoản ngân hàng đang tắt.', 'laca'),
                admin_url('admin.php?page=wc-settings&tab=checkout&section=bacs')
            );
        } else {
            $bin = trim((string) ShopSettings::get('bank_bin', ''));
            $acc_no = trim((string) ShopSettings::get('bank_account_no', ''));
            $acc_name = trim((string) ShopSettings::get('bank_account_name', ''));

            $missing = [];
            if ($bin === '') {
                $missing[] = __('mã BIN ngân hàng', 'laca');
            }
            if ($acc_no === '') {
                $missing[] = __('số tài khoản', 'laca');
            }
            if ($acc_name === '') {
                $missing[] = __('tên chủ tài khoản', 'laca');
            }

            if (!empty($missing)) {
                $items[] = self::item(
                    'payment_bacs',
                    'payment',
                    self::SEVERITY_ERROR,
                    __('Chuyển khoản ngân hàng (VietQR)', 'laca'),
                    sprintf(
                        /* translators: %s: danh sách thông tin tài khoản VietQR còn thiếu */
                        __('Đang bật chuyển khoản nhưng thiếu thông tin tạo mã VietQR: %s.', 'laca'),
                        implode(', ', $missing)
                    ),
                    $lix_bank_url
                );
            } else {
                $items[] = self::item(
                    'payment_bacs',
                    'payment',
                    self::SEVERITY_OK,
                    __('Chuyển khoản ngân hàng (VietQR)', 'laca'),
                    sprintf(
                        /* translators: %s: 4 số cuối tài khoản ngân hàng đã che */
                        __('Đã bật và đủ thông tin tài khoản nhận tiền (%s).', 'laca'),
                        self::maskAccountLast4($acc_no)
                    ),
                    $lix_bank_url
                );
            }
        }

        // 2.2 PayPal gateway + phụ phí %
        $pp_ids = class_exists(PaypalFee::class) ? PaypalFee::gatewayIds() : [];
        $enabled_pp = [];
        foreach ($pp_ids as $gid) {
            if (isset($gateways[$gid]) && ($gateways[$gid]->enabled ?? 'no') === 'yes') {
                $enabled_pp[] = $gid;
            }
        }
        $pp_fee = class_exists(PaypalFee::class) ? PaypalFee::feePercent() : 0.0;

        if (empty($enabled_pp)) {
            $items[] = self::item(
                'payment_paypal',
                'payment',
                self::SEVERITY_OFF,
                __('Cổng thanh toán PayPal', 'laca'),
                __('Chưa bật cổng thanh toán PayPal nào.', 'laca'),
                admin_url('admin.php?page=wc-settings&tab=checkout')
            );
        } elseif ($pp_fee <= 0) {
            $items[] = self::item(
                'payment_paypal',
                'payment',
                self::SEVERITY_WARN,
                __('Cổng thanh toán PayPal', 'laca'),
                __('PayPal đang bật nhưng phụ phí giao dịch đang là 0%.', 'laca'),
                $lix_payment_url
            );
        } else {
            $items[] = self::item(
                'payment_paypal',
                'payment',
                self::SEVERITY_OK,
                __('Cổng thanh toán PayPal', 'laca'),
                sprintf(
                    /* translators: 1: số cổng PayPal đang bật, 2: phần trăm phụ phí PayPal */
                    __('Đang bật %1$d cổng PayPal, phụ phí giao dịch %2$s%%.', 'laca'),
                    count($enabled_pp),
                    wc_format_localized_decimal($pp_fee)
                ),
                $lix_payment_url
            );
        }

        // 2.3 PayPal thu USD + tỷ giá
        $pp_usd_on = ShopSettings::get('paypal_usd_enabled', 'no') === 'yes';
        $fx_rate = class_exists(Money::class) ? Money::usdVndRate() : 0.0;
        if (!$pp_usd_on) {
            $items[] = self::item(
                'payment_paypal_usd',
                'payment',
                self::SEVERITY_OFF,
                __('PayPal thu USD & tỷ giá', 'laca'),
                __('Chưa bật quy đổi PayPal sang USD.', 'laca'),
                $lix_payment_url
            );
        } elseif ($fx_rate <= 0) {
            $items[] = self::item(
                'payment_paypal_usd',
                'payment',
                self::SEVERITY_ERROR,
                __('PayPal thu USD & tỷ giá', 'laca'),
                __('Đã bật PayPal thu USD nhưng chưa nhập tỷ giá VND/USD lớn hơn 0.', 'laca'),
                $lix_payment_url
            );
        } else {
            $items[] = self::item(
                'payment_paypal_usd',
                'payment',
                self::SEVERITY_OK,
                __('PayPal thu USD & tỷ giá', 'laca'),
                sprintf(
                    /* translators: %s: tỷ giá VND cho 1 USD */
                    __('Đang bật quy đổi USD với tỷ giá %s VND/USD.', 'laca'),
                    number_format_i18n($fx_rate)
                ),
                $lix_payment_url
            );
        }

        // 2.4 SePay
        if (!ShopSettings::isSepayEnabled()) {
            $items[] = self::item(
                'payment_sepay',
                'payment',
                self::SEVERITY_OFF,
                __('Tự xác nhận chuyển khoản SePay', 'laca'),
                __('Chưa bật tự động xác nhận chuyển khoản qua SePay.', 'laca'),
                $lix_bank_url
            );
        } else {
            $has_key = ShopSettings::sepayApiKey() !== '';
            $source = self::credentialSource(ShopSettings::hasSepayKeyConstant(), ShopSettings::sepayApiKey());
            $webhook_url = self::webhookUrlWithoutSecret(Names::restNamespace() . '/webhook/sepay');

            if (!$has_key) {
                $items[] = self::item(
                    'payment_sepay',
                    'payment',
                    self::SEVERITY_ERROR,
                    __('Tự xác nhận chuyển khoản SePay', 'laca'),
                    sprintf(
                        /* translators: %s: URL webhook SePay */
                        __('Đang bật SePay nhưng chưa có API Key. URL webhook: %s', 'laca'),
                        $webhook_url
                    ),
                    $lix_bank_url
                );
            } else {
                $items[] = self::item(
                    'payment_sepay',
                    'payment',
                    self::SEVERITY_OK,
                    __('Tự xác nhận chuyển khoản SePay', 'laca'),
                    sprintf(
                        /* translators: 1: nguồn khoá API SePay, 2: URL webhook SePay */
                        __('API Key: %1$s · URL webhook: %2$s', 'laca'),
                        $source,
                        $webhook_url
                    ),
                    $lix_bank_url
                );
            }
        }

        // 2.5 Thời gian tự huỷ đơn chưa thanh toán
        $lix_orders_url = self::lixSettingsUrl('orders');
        $timeout_h = (float) ShopSettings::get('unpaid_timeout_hours', 48);
        if ($timeout_h > 0) {
            $items[] = self::item(
                'payment_unpaid_timeout',
                'payment',
                self::SEVERITY_OK,
                __('Tự huỷ đơn chưa thanh toán', 'laca'),
                sprintf(
                    /* translators: %s: số giờ tự huỷ đơn chuyển khoản chưa trả */
                    __('Tự huỷ đơn chuyển khoản chưa trả sau %s giờ (có gửi email nhắc ở mốc nửa thời hạn).', 'laca'),
                    wc_format_localized_decimal($timeout_h)
                ),
                $lix_orders_url
            );
        } else {
            $items[] = self::item(
                'payment_unpaid_timeout',
                'payment',
                self::SEVERITY_WARN,
                __('Tự huỷ đơn chưa thanh toán', 'laca'),
                __('Đang tắt tự huỷ đơn quá hạn (0 giờ) — đơn chưa chuyển khoản sẽ giữ tồn kho vô thời hạn.', 'laca'),
                $lix_orders_url
            );
        }

        return $items;
    }

    /**
     * Nhóm 3: Kho & đóng gói (người gửi, bao bì/kích thước hộp, sản phẩm thiếu cân nặng).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function warehouseChecks(): array
    {
        $items = [];
        $lix_url = self::lixSettingsUrl('warehouse');

        // 3.1 Thông tin kho gửi hàng
        $is_new_mode = class_exists(GhnAddress::class) && GhnAddress::isNewMode();
        $missing_sender = [];
        if (trim((string) ShopSettings::get('ship_sender_name', '')) === '') {
            $missing_sender[] = __('tên người gửi', 'laca');
        }
        if (trim((string) ShopSettings::get('ship_sender_phone', '')) === '') {
            $missing_sender[] = __('số điện thoại', 'laca');
        }
        if (trim((string) ShopSettings::get('ship_sender_address', '')) === '') {
            $missing_sender[] = __('địa chỉ kho', 'laca');
        }
        if (absint(ShopSettings::get('ship_sender_province_id', 0)) <= 0) {
            $missing_sender[] = __('mã Tỉnh/Thành', 'laca');
        }
        if (!$is_new_mode && absint(ShopSettings::get('ship_sender_district_id', 0)) <= 0) {
            $missing_sender[] = __('mã Quận/Huyện', 'laca');
        }
        if (trim((string) ShopSettings::get('ship_sender_ward_code', '')) === '') {
            $missing_sender[] = __('mã Phường/Xã', 'laca');
        }

        if (!empty($missing_sender)) {
            $items[] = self::item(
                'warehouse_sender',
                'warehouse',
                self::SEVERITY_ERROR,
                __('Thông tin kho gửi hàng', 'laca'),
                sprintf(
                    /* translators: %s: danh sách trường thông tin kho còn thiếu */
                    __('Còn thiếu: %s.', 'laca'),
                    implode(', ', $missing_sender)
                ),
                $lix_url
            );
        } else {
            $items[] = self::item(
                'warehouse_sender',
                'warehouse',
                self::SEVERITY_OK,
                __('Thông tin kho gửi hàng', 'laca'),
                __('Đã đủ tên, số điện thoại, địa chỉ và mã khu vực kho gửi.', 'laca'),
                $lix_url
            );
        }

        // 3.2 Bao bì & kích thước hộp mặc định
        $pack_g = (int) ShopSettings::get('ship_packaging_weight_g', 100);
        $len_cm = (int) ShopSettings::get('ship_box_length_cm', 20);
        $wid_cm = (int) ShopSettings::get('ship_box_width_cm', 15);
        $hei_cm = (int) ShopSettings::get('ship_box_height_cm', 10);

        if ($len_cm <= 0 || $wid_cm <= 0 || $hei_cm <= 0) {
            $items[] = self::item(
                'warehouse_packaging',
                'warehouse',
                self::SEVERITY_ERROR,
                __('Bao bì & kích thước hộp mặc định', 'laca'),
                __('Kích thước hộp mặc định (dài, rộng, cao) phải lớn hơn 0 cm để hãng tính cước chính xác.', 'laca'),
                $lix_url
            );
        } elseif ($pack_g <= 0) {
            $items[] = self::item(
                'warehouse_packaging',
                'warehouse',
                self::SEVERITY_WARN,
                __('Bao bì & kích thước hộp mặc định', 'laca'),
                sprintf(
                    /* translators: 1: chiều dài, 2: chiều rộng, 3: chiều cao hộp (cm) */
                    __('Khối lượng bao bì đang là 0g (hộp %1$d×%2$d×%3$d cm) — nên cộng trọng lượng thùng/đóng gói.', 'laca'),
                    $len_cm,
                    $wid_cm,
                    $hei_cm
                ),
                $lix_url
            );
        } else {
            $items[] = self::item(
                'warehouse_packaging',
                'warehouse',
                self::SEVERITY_OK,
                __('Bao bì & kích thước hộp mặc định', 'laca'),
                sprintf(
                    /* translators: 1: khối lượng bao bì (g), 2: chiều dài, 3: chiều rộng, 4: chiều cao hộp (cm) */
                    __('Bao bì %1$dg · hộp mặc định %2$d×%3$d×%4$d cm.', 'laca'),
                    $pack_g,
                    $len_cm,
                    $wid_cm,
                    $hei_cm
                ),
                $lix_url
            );
        }

        // 3.3 Sản phẩm thiếu cân nặng (tối đa 2 truy vấn)
        $weight_stats = self::missingWeightStats();
        $missing_count = $weight_stats['count'];
        $raw_default_w = ShopSettings::get('ship_default_item_weight_g', 250);
        $default_weight_g = ($raw_default_w !== '' && is_numeric($raw_default_w)) ? (int) $raw_default_w : 0;

        if ($missing_count === 0) {
            $items[] = self::item(
                'warehouse_missing_weight',
                'warehouse',
                self::SEVERITY_OK,
                __('Cân nặng sản phẩm', 'laca'),
                __('Tất cả sản phẩm đang bán đều đã nhập cân nặng.', 'laca'),
                ''
            );
        } else {
            $names = array_map(static fn (array $r): string => (string) $r['title'], $weight_stats['items']);
            $links = array_map(
                static fn (array $r): array => [
                    'title' => (string) $r['title'],
                    'url'   => (string) $r['url'],
                ],
                $weight_stats['items']
            );
            $names_preview = implode(', ', $names);
            $has_more = $missing_count > count($names);
            $names_suffix = $has_more ? '…' : '.';

            $fix_url = count($links) === 1
                ? $links[0]['url']
                : admin_url('edit.php?post_type=product');

            if ($default_weight_g > 0) {
                $detail = sprintf(
                    /* translators: 1: số lượng sản phẩm thiếu cân nặng, 2: cân nặng mặc định (gram), 3: danh sách tên sản phẩm mẫu */
                    _n(
                        'Có %1$d sản phẩm chưa nhập cân nặng (đang tạm dùng mặc định %2$dg): %3$s',
                        'Có %1$d sản phẩm chưa nhập cân nặng (đang tạm dùng mặc định %2$dg): %3$s',
                        $missing_count,
                        'laca'
                    ),
                    $missing_count,
                    $default_weight_g,
                    $names_preview . $names_suffix
                );
                $items[] = self::item(
                    'warehouse_missing_weight',
                    'warehouse',
                    self::SEVERITY_WARN,
                    __('Cân nặng sản phẩm', 'laca'),
                    $detail,
                    $fix_url,
                    ['links' => $links, 'missing_count' => $missing_count]
                );
            } else {
                $detail = sprintf(
                    /* translators: 1: số lượng sản phẩm thiếu cân nặng, 2: danh sách tên sản phẩm mẫu */
                    _n(
                        'Có %1$d sản phẩm chưa nhập cân nặng và chưa đặt cân nặng mặc định: %2$s',
                        'Có %1$d sản phẩm chưa nhập cân nặng và chưa đặt cân nặng mặc định: %2$s',
                        $missing_count,
                        'laca'
                    ),
                    $missing_count,
                    $names_preview . $names_suffix
                );
                $items[] = self::item(
                    'warehouse_missing_weight',
                    'warehouse',
                    self::SEVERITY_ERROR,
                    __('Cân nặng sản phẩm', 'laca'),
                    $detail,
                    $fix_url,
                    ['links' => $links, 'missing_count' => $missing_count]
                );
            }
        }

        return $items;
    }

    /**
     * Nhóm 4: Vận chuyển nội địa (GHN, Viettel Post, VNPost).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function domesticCarrierChecks(): array
    {
        $items = [];
        $lix_url = self::lixSettingsUrl('domestic');
        $env = self::environmentType();

        // 4.1 GHN
        if (!ShopSettings::isGhnEnabled()) {
            $items[] = self::item(
                'carrier_ghn',
                'domestic',
                self::SEVERITY_OFF,
                __('GHN (Giao Hàng Nhanh)', 'laca'),
                __('GHN đang tắt.', 'laca'),
                $lix_url,
                ['carrier' => 'ghn', 'can_test' => false]
            );
        } else {
            $missing = [];
            if (ShopSettings::ghnToken() === '') {
                $missing[] = __('API Token', 'laca');
            }
            if (ShopSettings::ghnShopId() <= 0) {
                $missing[] = __('Shop ID', 'laca');
            }
            $is_new_mode = class_exists(GhnAddress::class) && GhnAddress::isNewMode();
            if ($is_new_mode) {
                if (absint(ShopSettings::get('ship_sender_province_id', 0)) <= 0) {
                    $missing[] = __('mã Tỉnh/Thành kho gửi', 'laca');
                }
            } elseif (absint(ShopSettings::get('ship_sender_district_id', 0)) <= 0) {
                $missing[] = __('mã Quận/Huyện kho gửi', 'laca');
            }
            if (trim((string) ShopSettings::get('ship_sender_ward_code', '')) === '') {
                $missing[] = __('mã Phường/Xã kho gửi', 'laca');
            }

            $token_src = self::credentialSource(ShopSettings::hasGhnTokenConstant(), ShopSettings::ghnToken());
            $has_wh_secret = trim((string) get_option(Names::option('ghn_webhook_secret'), '')) !== '';
            $wh_url = self::webhookUrlWithoutSecret(Names::restNamespace() . '/webhook/ghn');
            $wh_info = $has_wh_secret
                ? sprintf(
                    /* translators: %s: URL webhook GHN không chứa token */
                    __('Webhook secret: đã có · URL: %s', 'laca'),
                    $wh_url
                )
                : sprintf(
                    /* translators: %s: URL webhook GHN không chứa token */
                    __('Webhook secret: chưa sinh (mở cài đặt Lix để tự sinh) · URL: %s', 'laca'),
                    $wh_url
                );

            $sandbox = ShopSettings::isGhnSandbox();
            $ready = ShopSettings::isGhnReady();

            if (!$ready || !empty($missing)) {
                $severity = self::SEVERITY_ERROR;
                $detail = sprintf(
                    /* translators: 1: danh sách mục cấu hình GHN còn thiếu, 2: nguồn token GHN, 3: thông tin webhook GHN */
                    __('Chưa sẵn sàng — thiếu: %1$s. Token: %2$s. %3$s', 'laca'),
                    implode(', ', $missing),
                    $token_src,
                    $wh_info
                );
            } elseif ($sandbox && $env === 'production') {
                $severity = self::SEVERITY_ERROR;
                $detail = sprintf(
                    /* translators: 1: nguồn token GHN, 2: thông tin webhook GHN */
                    __('Đang bật chế độ Sandbox trên môi trường chạy thật — cần tắt Sandbox. Token: %1$s. %2$s', 'laca'),
                    $token_src,
                    $wh_info
                );
            } elseif ($sandbox) {
                $severity = self::SEVERITY_WARN;
                $detail = sprintf(
                    /* translators: 1: nguồn token GHN, 2: thông tin webhook GHN */
                    __('Đang ở chế độ Sandbox (thử nghiệm). Token: %1$s. %2$s', 'laca'),
                    $token_src,
                    $wh_info
                );
            } else {
                $severity = self::SEVERITY_OK;
                $detail = sprintf(
                    /* translators: 1: nguồn token GHN, 2: thông tin webhook GHN */
                    __('Sẵn sàng (chế độ thật). Token: %1$s. %2$s', 'laca'),
                    $token_src,
                    $wh_info
                );
            }

            $items[] = self::item(
                'carrier_ghn',
                'domestic',
                $severity,
                __('GHN (Giao Hàng Nhanh)', 'laca'),
                $detail,
                $lix_url,
                ['carrier' => 'ghn', 'can_test' => true]
            );
        }

        // 4.2 Viettel Post
        if (!ShopSettings::isVtpEnabled()) {
            $items[] = self::item(
                'carrier_viettelpost',
                'domestic',
                self::SEVERITY_OFF,
                __('Viettel Post', 'laca'),
                __('Viettel Post đang tắt.', 'laca'),
                $lix_url,
                ['carrier' => 'viettelpost', 'can_test' => false]
            );
        } else {
            $missing = [];
            if (!ShopSettings::hasVtpAuth()) {
                $missing[] = __('Token dài hạn hoặc Tài khoản + Mật khẩu', 'laca');
            }
            if (ShopSettings::vtpInventoryId() <= 0) {
                $missing[] = __('kho gửi Viettel Post', 'laca');
            }
            if (!ShopSettings::isVnAddressReady()) {
                $missing[] = __('Token + Shop ID GHN (nguồn danh sách Tỉnh/Quận/Phường)', 'laca');
            }

            $auth_src = ShopSettings::vtpToken() !== ''
                ? self::credentialSource(ShopSettings::hasVtpTokenConstant(), ShopSettings::vtpToken())
                : self::credentialSource(
                    ShopSettings::hasVtpUsernameConstant() && ShopSettings::hasVtpPasswordConstant(),
                    ShopSettings::hasVtpAuth() ? '1' : ''
                );
            $has_wh_secret = trim((string) get_option(Names::option('viettelpost_webhook_secret'), '')) !== '';
            $wh_url = self::webhookUrlWithoutSecret(Names::restNamespace() . '/webhook/viettelpost');
            $wh_info = $has_wh_secret
                ? sprintf(
                    /* translators: %s: URL webhook Viettel Post */
                    __('Webhook secret: đã có · URL: %s', 'laca'),
                    $wh_url
                )
                : sprintf(
                    /* translators: %s: URL webhook Viettel Post */
                    __('Webhook secret: chưa sinh · URL: %s', 'laca'),
                    $wh_url
                );

            $sandbox = ShopSettings::isVtpSandbox();
            $ready = ShopSettings::isVtpReady();
            $breaker_open = class_exists(VtpClient::class) && VtpClient::isCircuitOpen();

            $parts = [];
            if (!$ready || !empty($missing)) {
                $severity = self::SEVERITY_ERROR;
                $parts[] = sprintf(
                    /* translators: %s: danh sách mục cấu hình Viettel Post còn thiếu */
                    __('Chưa sẵn sàng — thiếu: %s.', 'laca'),
                    implode(', ', $missing)
                );
            } elseif ($sandbox && $env === 'production') {
                $severity = self::SEVERITY_ERROR;
                $parts[] = __('Đang bật chế độ Sandbox trên môi trường chạy thật — cần tắt Sandbox.', 'laca');
                if ($breaker_open) {
                    $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                }
            } elseif ($breaker_open) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                if ($sandbox) {
                    $parts[] = __('Đang ở chế độ Sandbox (thử nghiệm).', 'laca');
                }
            } elseif ($sandbox) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Đang ở chế độ Sandbox (thử nghiệm).', 'laca');
            } else {
                $severity = self::SEVERITY_OK;
                $parts[] = __('Sẵn sàng (chế độ thật).', 'laca');
            }

            $parts[] = sprintf(
                /* translators: %s: nguồn thông tin xác thực Viettel Post */
                __('Xác thực: %s.', 'laca'),
                $auth_src
            );
            $parts[] = $wh_info;

            $items[] = self::item(
                'carrier_viettelpost',
                'domestic',
                $severity,
                __('Viettel Post', 'laca'),
                implode(' ', $parts),
                $lix_url,
                ['carrier' => 'viettelpost', 'can_test' => true]
            );
        }

        // 4.3 VNPost (luôn là thông tin nhập tay)
        $items[] = self::item(
            'carrier_vnpost',
            'domestic',
            self::SEVERITY_OK,
            __('VNPost', 'laca'),
            __('Hỗ trợ nhập mã vận đơn tay trong màn chi tiết đơn hàng.', 'laca'),
            ''
        );

        return $items;
    }

    /**
     * Nhóm 5: Vận chuyển quốc tế (người gửi quốc tế + incoterm + phụ phí + tỷ giá, DHL, UPS, HS code).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function internationalCarrierChecks(): array
    {
        $items = [];
        $lix_url = self::lixSettingsUrl('intl');
        $env = self::environmentType();

        $dhl_on = ShopSettings::isDhlEnabled();
        $ups_on = ShopSettings::isUpsEnabled();
        $any_intl = $dhl_on || $ups_on;

        // 5.1 Cấu hình người gửi quốc tế & hải quan chung
        if (!$any_intl) {
            $items[] = self::item(
                'intl_config',
                'international',
                self::SEVERITY_OFF,
                __('Người gửi quốc tế & hải quan', 'laca'),
                __('Chưa bật hãng vận chuyển quốc tế (DHL Express / UPS).', 'laca'),
                $lix_url
            );
        } else {
            $shipper = ShopSettings::intlShipper();
            $missing_intl = [];
            if ($shipper['company'] === '') {
                $missing_intl[] = __('tên công ty (EN)', 'laca');
            }
            if ($shipper['phone'] === '') {
                $missing_intl[] = __('số điện thoại quốc tế', 'laca');
            }
            if ($shipper['address_1'] === '') {
                $missing_intl[] = __('địa chỉ dòng 1 (EN)', 'laca');
            }
            if ($shipper['city'] === '') {
                $missing_intl[] = __('thành phố (EN)', 'laca');
            }
            if ($dhl_on && $shipper['postcode'] === '') {
                $missing_intl[] = __('mã bưu chính (Postcode)', 'laca');
            }
            $need_fx = class_exists(Money::class) && Money::storeCurrency() === 'VND';
            $fx_rate = class_exists(Money::class) ? Money::usdVndRate() : 0.0;
            if ($need_fx && $fx_rate <= 0) {
                $missing_intl[] = __('tỷ giá VND/USD', 'laca');
            }

            $incoterm = ShopSettings::intlIncoterm();
            $surcharge = ShopSettings::intlSurchargePct();

            if (!empty($missing_intl)) {
                $items[] = self::item(
                    'intl_config',
                    'international',
                    self::SEVERITY_ERROR,
                    __('Người gửi quốc tế & hải quan', 'laca'),
                    sprintf(
                        /* translators: %s: danh sách thông tin người gửi quốc tế còn thiếu */
                        __('Thiếu thông tin bắt buộc: %s.', 'laca'),
                        implode(', ', $missing_intl)
                    ),
                    $lix_url
                );
            } else {
                $detail = $need_fx
                    ? sprintf(
                        /* translators: 1: Incoterm, 2: phần trăm phụ phí, 3: tỷ giá VND/USD */
                        __('Đủ người gửi · Incoterm %1$s · phụ phí %2$s%% · tỷ giá %3$s VND/USD.', 'laca'),
                        $incoterm,
                        wc_format_localized_decimal($surcharge),
                        number_format_i18n($fx_rate)
                    )
                    : sprintf(
                        /* translators: 1: Incoterm, 2: phần trăm phụ phí */
                        __('Đủ người gửi · Incoterm %1$s · phụ phí %2$s%%.', 'laca'),
                        $incoterm,
                        wc_format_localized_decimal($surcharge)
                    );
                $items[] = self::item(
                    'intl_config',
                    'international',
                    self::SEVERITY_OK,
                    __('Người gửi quốc tế & hải quan', 'laca'),
                    $detail,
                    $lix_url
                );
            }
        }

        // 5.2 DHL Express
        if (!$dhl_on) {
            $items[] = self::item(
                'carrier_dhl',
                'international',
                self::SEVERITY_OFF,
                __('DHL Express', 'laca'),
                __('DHL Express đang tắt.', 'laca'),
                $lix_url,
                ['carrier' => 'dhl', 'can_test' => false]
            );
        } else {
            $missing = [];
            if (ShopSettings::dhlApiKey() === '') {
                $missing[] = __('API Key', 'laca');
            }
            if (ShopSettings::dhlApiSecret() === '') {
                $missing[] = __('API Secret', 'laca');
            }
            if (ShopSettings::dhlAccountNumber() === '') {
                $missing[] = __('số tài khoản DHL', 'laca');
            }
            $shipper = ShopSettings::intlShipper();
            foreach (['company', 'phone', 'address_1', 'city', 'postcode'] as $req_key) {
                if ($shipper[$req_key] === '') {
                    $missing[] = __('thông tin người gửi quốc tế', 'laca');
                    break;
                }
            }
            if (class_exists(Money::class) && Money::storeCurrency() === 'VND' && Money::usdVndRate() <= 0) {
                $missing[] = __('tỷ giá VND/USD', 'laca');
            }

            $key_src = self::credentialSource(ShopSettings::hasDhlApiKeyConstant(), ShopSettings::dhlApiKey());
            $sec_src = self::credentialSource(ShopSettings::hasDhlApiSecretConstant(), ShopSettings::dhlApiSecret());
            $sandbox = ShopSettings::isDhlSandbox();
            $ready = ShopSettings::isDhlReady();
            $breaker_open = class_exists(DhlClient::class) && DhlClient::isCircuitOpen();

            $parts = [];
            if (!$ready || !empty($missing)) {
                $severity = self::SEVERITY_ERROR;
                $parts[] = sprintf(
                    /* translators: %s: danh sách mục cấu hình DHL còn thiếu */
                    __('Chưa sẵn sàng — thiếu: %s.', 'laca'),
                    implode(', ', $missing)
                );
            } elseif ($sandbox && $env === 'production') {
                $severity = self::SEVERITY_ERROR;
                $parts[] = __('Đang bật chế độ Sandbox trên môi trường chạy thật — cần tắt Sandbox.', 'laca');
                if ($breaker_open) {
                    $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                }
            } elseif ($breaker_open) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                if ($sandbox) {
                    $parts[] = __('Đang ở chế độ Sandbox (thử nghiệm).', 'laca');
                }
            } elseif ($sandbox) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Đang ở chế độ Sandbox (thử nghiệm).', 'laca');
            } else {
                $severity = self::SEVERITY_OK;
                $parts[] = __('Sẵn sàng (chế độ thật, tự cập nhật hành trình mỗi 6 giờ).', 'laca');
            }

            $parts[] = sprintf(
                /* translators: 1: nguồn API Key DHL, 2: nguồn API Secret DHL */
                __('API Key: %1$s · Secret: %2$s.', 'laca'),
                $key_src,
                $sec_src
            );

            $items[] = self::item(
                'carrier_dhl',
                'international',
                $severity,
                __('DHL Express', 'laca'),
                implode(' ', $parts),
                $lix_url,
                ['carrier' => 'dhl', 'can_test' => true]
            );
        }

        // 5.3 UPS
        if (!$ups_on) {
            $items[] = self::item(
                'carrier_ups',
                'international',
                self::SEVERITY_OFF,
                __('UPS', 'laca'),
                __('UPS đang tắt.', 'laca'),
                $lix_url,
                ['carrier' => 'ups', 'can_test' => false]
            );
        } else {
            $missing = [];
            if (ShopSettings::upsClientId() === '') {
                $missing[] = __('Client ID', 'laca');
            }
            if (ShopSettings::upsClientSecret() === '') {
                $missing[] = __('Client Secret', 'laca');
            }
            if (ShopSettings::upsShipperNumber() === '') {
                $missing[] = __('Shipper Number (6 ký tự)', 'laca');
            }
            $shipper = ShopSettings::intlShipper();
            foreach (['company', 'phone', 'address_1', 'city', 'country'] as $req_key) {
                if ($shipper[$req_key] === '') {
                    $missing[] = __('thông tin người gửi quốc tế', 'laca');
                    break;
                }
            }
            if (class_exists(Money::class) && Money::storeCurrency() === 'VND' && Money::usdVndRate() <= 0) {
                $missing[] = __('tỷ giá VND/USD', 'laca');
            }

            $cid_src = self::credentialSource(ShopSettings::hasUpsClientIdConstant(), ShopSettings::upsClientId());
            $csec_src = self::credentialSource(ShopSettings::hasUpsClientSecretConstant(), ShopSettings::upsClientSecret());
            $sandbox = ShopSettings::isUpsSandbox();
            $ready = ShopSettings::isUpsReady();
            $breaker_open = class_exists(UpsClient::class) && UpsClient::isCircuitOpen();

            $parts = [];
            if (!$ready || !empty($missing)) {
                $severity = self::SEVERITY_ERROR;
                $parts[] = sprintf(
                    /* translators: %s: danh sách mục cấu hình UPS còn thiếu */
                    __('Chưa sẵn sàng — thiếu: %s.', 'laca'),
                    implode(', ', $missing)
                );
            } elseif ($sandbox && $env === 'production') {
                $severity = self::SEVERITY_ERROR;
                $parts[] = __('Đang bật chế độ Sandbox (CIE) trên môi trường chạy thật — cần tắt Sandbox.', 'laca');
                if ($breaker_open) {
                    $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                }
            } elseif ($breaker_open) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Hãng đang lỗi kết nối, tự thử lại sau 5 phút.', 'laca');
                if ($sandbox) {
                    $parts[] = __('Đang ở chế độ Sandbox (CIE).', 'laca');
                }
            } elseif ($sandbox) {
                $severity = self::SEVERITY_WARN;
                $parts[] = __('Đang ở chế độ Sandbox (CIE).', 'laca');
            } else {
                $severity = self::SEVERITY_OK;
                $parts[] = __('Sẵn sàng (chế độ thật, tự cập nhật hành trình mỗi 6 giờ).', 'laca');
            }

            $parts[] = sprintf(
                /* translators: 1: nguồn Client ID UPS, 2: nguồn Client Secret UPS */
                __('Client ID: %1$s · Secret: %2$s.', 'laca'),
                $cid_src,
                $csec_src
            );

            $items[] = self::item(
                'carrier_ups',
                'international',
                $severity,
                __('UPS', 'laca'),
                implode(' ', $parts),
                $lix_url,
                ['carrier' => 'ups', 'can_test' => true]
            );
        }

        // 5.4 Sản phẩm thiếu HS code (chỉ kiểm tra khi có hãng quốc tế bật)
        if (!$any_intl) {
            $items[] = self::item(
                'intl_hs_code',
                'international',
                self::SEVERITY_OFF,
                __('Mã hải quan (HS code) sản phẩm', 'laca'),
                __('Chỉ kiểm tra khi bật vận chuyển quốc tế (DHL Express / UPS).', 'laca'),
                ''
            );
        } else {
            $missing_hs = self::missingHsCodeCount();
            if ($missing_hs > 0) {
                $items[] = self::item(
                    'intl_hs_code',
                    'international',
                    self::SEVERITY_WARN,
                    __('Mã hải quan (HS code) sản phẩm', 'laca'),
                    sprintf(
                        /* translators: 1: số sản phẩm thiếu mã HS, 2: mã HS mặc định */
                        _n(
                            'Có %1$d sản phẩm chưa nhập mã HS — đang dùng mã mặc định %2$s.',
                            'Có %1$d sản phẩm chưa nhập mã HS — đang dùng mã mặc định %2$s.',
                            $missing_hs,
                            'laca'
                        ),
                        $missing_hs,
                        PackageBuilder::DEFAULT_HS_CODE
                    ),
                    admin_url('edit.php?post_type=product')
                );
            } else {
                $items[] = self::item(
                    'intl_hs_code',
                    'international',
                    self::SEVERITY_OK,
                    __('Mã hải quan (HS code) sản phẩm', 'laca'),
                    __('Tất cả sản phẩm đang bán đều đã nhập mã HS.', 'laca'),
                    ''
                );
            }
        }

        return $items;
    }

    /**
     * Nhóm 6: Vùng giao hàng WooCommerce (mọi zone đã tạo + zone 0 "Các nơi khác").
     *
     * @return array<int, array<string, mixed>>
     */
    private static function shippingZoneChecks(): array
    {
        $items = [];
        if (!class_exists('WC_Shipping_Zones') || !class_exists('WC_Shipping_Zone')) {
            return $items;
        }

        $zone_objects = [];
        foreach (WC_Shipping_Zones::get_zones() as $zone_data) {
            $zid = absint($zone_data['id'] ?? ($zone_data['zone_id'] ?? 0));
            if ($zid > 0) {
                $zone_objects[] = new WC_Shipping_Zone($zid);
            }
        }
        $zone_objects[] = new WC_Shipping_Zone(0);

        $lix_api_ids = [
            Names::method('ghn'),
            Names::method('viettelpost'),
            Names::method('dhl'),
            Names::method('ups'),
        ];

        // Xác định trước xem có ít nhất 1 vùng khác (zone_id > 0) đã có phương thức bật hay chưa.
        $has_other_active_zone = false;
        $methods_by_zone = [];
        foreach ($zone_objects as $zone) {
            $zid = (int) $zone->get_id();
            $enabled = $zone->get_shipping_methods(true);
            $methods_by_zone[$zid] = $enabled;
            if ($zid > 0 && !empty($enabled)) {
                $has_other_active_zone = true;
            }
        }

        foreach ($zone_objects as $zone) {
            $zone_id = (int) $zone->get_id();
            $zone_name = $zone_id === 0
                ? __('Vùng: Các nơi khác', 'laca')
                : sprintf(
                    /* translators: %s: tên vùng giao hàng WooCommerce */
                    __('Vùng: %s', 'laca'),
                    sanitize_text_field((string) $zone->get_zone_name())
                );
            $fix_url = admin_url('admin.php?page=wc-settings&tab=shipping&zone_id=' . $zone_id);

            $enabled_methods = $methods_by_zone[$zone_id] ?? [];
            if (empty($enabled_methods)) {
                if ($zone_id === 0 && $has_other_active_zone) {
                    $items[] = self::item(
                        'shipping_zone_' . $zone_id,
                        'zones',
                        self::SEVERITY_WARN,
                        $zone_name,
                        __('Khách ở quốc gia ngoài các vùng đã khai báo sẽ không đặt được — bỏ qua nếu cố ý không bán tới đó.', 'laca'),
                        $fix_url
                    );
                } else {
                    $items[] = self::item(
                        'shipping_zone_' . $zone_id,
                        'zones',
                        self::SEVERITY_ERROR,
                        $zone_name,
                        __('Chưa có phương thức giao hàng nào đang bật — khách ở vùng này sẽ không đặt hàng được.', 'laca'),
                        $fix_url
                    );
                }
                continue;
            }

            $lix_methods = [];
            $other_methods = [];
            foreach ($enabled_methods as $method) {
                $is_lix = (class_exists(ApiShippingMethod::class) && $method instanceof ApiShippingMethod)
                    || in_array((string) $method->id, $lix_api_ids, true);
                if ($is_lix) {
                    $lix_methods[] = $method;
                } else {
                    $other_methods[] = $method;
                }
            }

            if (empty($other_methods) && !empty($lix_methods)) {
                $has_fallback = false;
                foreach ($lix_methods as $m) {
                    $raw_fb = trim((string) $m->get_option('fallback_cost', ''));
                    if ($raw_fb !== '' && is_numeric($raw_fb) && (float) $raw_fb > 0) {
                        $has_fallback = true;
                        break;
                    }
                }

                if (!$has_fallback) {
                    $items[] = self::item(
                        'shipping_zone_' . $zone_id,
                        'zones',
                        self::SEVERITY_WARN,
                        $zone_name,
                        __('Chỉ có phương thức API nhưng chưa đặt phí dự phòng — khi API hãng lỗi khách sẽ không thấy phí ship.', 'laca'),
                        $fix_url
                    );
                    continue;
                }

                $items[] = self::item(
                    'shipping_zone_' . $zone_id,
                    'zones',
                    self::SEVERITY_OK,
                    $zone_name,
                    sprintf(
                        /* translators: %d: số phương thức giao hàng đang bật */
                        _n(
                            'Có %d phương thức API đang bật (đã có phí dự phòng khi hãng lỗi).',
                            'Có %d phương thức API đang bật (đã có phí dự phòng khi hãng lỗi).',
                            count($enabled_methods),
                            'laca'
                        ),
                        count($enabled_methods)
                    ),
                    $fix_url
                );
                continue;
            }

            $items[] = self::item(
                'shipping_zone_' . $zone_id,
                'zones',
                self::SEVERITY_OK,
                $zone_name,
                sprintf(
                    /* translators: %d: số phương thức giao hàng đang bật */
                    _n(
                        'Có %d phương thức giao hàng đang bật.',
                        'Có %d phương thức giao hàng đang bật.',
                        count($enabled_methods),
                        'laca'
                    ),
                    count($enabled_methods)
                ),
                $fix_url
            );
        }

        return $items;
    }

    /**
     * Nhóm 7: Tự động hoá (poll hành trình, dọn giao dịch SePay, tác vụ thất bại 7 ngày, email gửi hàng).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function automationChecks(): array
    {
        $items = [];
        $datetime_fmt = trim((string) get_option('date_format', 'Y-m-d') . ' ' . (string) get_option('time_format', 'H:i'));

        // 7.1 Lịch poll hành trình (chỉ yêu cầu khi có ít nhất 1 hãng hỗ trợ poll đang bật)
        $poll_hook = Names::asHook('ship_poll');
        $cleanup_hook = Names::asHook('sepay_cleanup');
        $as_group = Names::asGroup();
        $poll_url = admin_url('admin.php?page=wc-status&tab=action-scheduler&s=' . rawurlencode($poll_hook));
        $cleanup_url = admin_url('admin.php?page=wc-status&tab=action-scheduler&s=' . rawurlencode($cleanup_hook));

        if (!self::hasEnabledPollableCarrier()) {
            $items[] = self::item(
                'auto_ship_poll',
                'automation',
                self::SEVERITY_OFF,
                __('Lịch cập nhật hành trình (lix_ship_poll)', 'laca'),
                __('Chưa bật hãng nào cần cập nhật hành trình.', 'laca'),
                ''
            );
        } else {
            $poll_next = function_exists('as_next_scheduled_action')
                ? as_next_scheduled_action($poll_hook, [], $as_group)
                : false;

            if ($poll_next) {
                $next_label = is_numeric($poll_next)
                    ? wp_date($datetime_fmt, (int) $poll_next)
                    : __('đang chạy', 'laca');
                $items[] = self::item(
                    'auto_ship_poll',
                    'automation',
                    self::SEVERITY_OK,
                    __('Lịch cập nhật hành trình (lix_ship_poll)', 'laca'),
                    sprintf(
                        /* translators: %s: thời điểm chạy kế tiếp của tác vụ cập nhật hành trình */
                        __('Đang lên lịch định kỳ mỗi 6 giờ (lần tới: %s).', 'laca'),
                        $next_label
                    ),
                    $poll_url
                );
            } else {
                $items[] = self::item(
                    'auto_ship_poll',
                    'automation',
                    self::SEVERITY_ERROR,
                    __('Lịch cập nhật hành trình (lix_ship_poll)', 'laca'),
                    __('Chưa có lịch định kỳ — lịch tự tạo khi vào quản trị sau khi bật ít nhất 1 hãng hỗ trợ tra cứu (GHN/DHL/UPS).', 'laca'),
                    $poll_url
                );
            }
        }

        // 7.2 Lịch dọn dữ liệu SePay
        if (!ShopSettings::isSepayEnabled()) {
            $items[] = self::item(
                'auto_sepay_cleanup',
                'automation',
                self::SEVERITY_OFF,
                __('Lịch dọn dữ liệu giao dịch SePay', 'laca'),
                __('SePay đang tắt nên không cần lịch dọn dữ liệu.', 'laca'),
                ''
            );
        } else {
            $cleanup_next = function_exists('as_next_scheduled_action')
                ? as_next_scheduled_action($cleanup_hook, [], $as_group)
                : false;

            if ($cleanup_next) {
                $next_label = is_numeric($cleanup_next)
                    ? wp_date($datetime_fmt, (int) $cleanup_next)
                    : __('đang chạy', 'laca');
                $items[] = self::item(
                    'auto_sepay_cleanup',
                    'automation',
                    self::SEVERITY_OK,
                    __('Lịch dọn dữ liệu giao dịch SePay', 'laca'),
                    sprintf(
                        /* translators: %s: thời điểm chạy kế tiếp của tác vụ dọn dữ liệu SePay */
                        __('Đang lên lịch định kỳ hằng ngày (lần tới: %s).', 'laca'),
                        $next_label
                    ),
                    $cleanup_url
                );
            } else {
                $items[] = self::item(
                    'auto_sepay_cleanup',
                    'automation',
                    self::SEVERITY_ERROR,
                    __('Lịch dọn dữ liệu giao dịch SePay', 'laca'),
                    __('SePay đang bật nhưng chưa có lịch dọn dữ liệu cũ (lix_shop_sepay_cleanup).', 'laca'),
                    $cleanup_url
                );
            }
        }

        // 7.3 Số tác vụ failed của group Action Scheduler trong 7 ngày
        $failed_count = 0;
        if (function_exists('as_get_scheduled_actions') && class_exists('ActionScheduler_Store')) {
            $failed_ids = as_get_scheduled_actions(
                [
                    'group'        => $as_group,
                    'status'       => ActionScheduler_Store::STATUS_FAILED,
                    'date'         => time() - (7 * DAY_IN_SECONDS),
                    'date_compare' => '>=',
                    'per_page'     => 50,
                ],
                'ids'
            );
            if (is_array($failed_ids)) {
                $failed_count = count($failed_ids);
            }
        }

        $failed_url = admin_url('admin.php?page=wc-status&tab=action-scheduler&status=failed&s=' . rawurlencode($as_group));
        if ($failed_count > 0) {
            $count_display = $failed_count >= 50 ? '50+' : (string) $failed_count;
            $items[] = self::item(
                'auto_failed_actions',
                'automation',
                self::SEVERITY_WARN,
                __('Tác vụ nền thất bại (7 ngày qua)', 'laca'),
                sprintf(
                    /* translators: %s: số tác vụ nền bị lỗi trong 7 ngày qua */
                    __('Có %s tác vụ thuộc nhóm lix-shop bị lỗi trong 7 ngày qua — nên mở Scheduled Actions kiểm tra.', 'laca'),
                    $count_display
                ),
                $failed_url
            );
        } else {
            $items[] = self::item(
                'auto_failed_actions',
                'automation',
                self::SEVERITY_OK,
                __('Tác vụ nền thất bại (7 ngày qua)', 'laca'),
                __('Không có tác vụ nền nào bị lỗi trong 7 ngày qua.', 'laca'),
                $failed_url
            );
        }

        // 7.4 Email "Đơn hàng đã được gửi đi"
        $shipped_enabled = false;
        $email_key = Names::emailKey();
        if (function_exists('WC') && WC()->mailer()) {
            $emails = WC()->mailer()->get_emails();
            if (isset($emails[$email_key]) && method_exists($emails[$email_key], 'is_enabled')) {
                $shipped_enabled = (bool) $emails[$email_key]->is_enabled();
            }
        }
        $email_url = admin_url('admin.php?page=wc-settings&tab=email&section=' . strtolower($email_key));
        if ($shipped_enabled) {
            $items[] = self::item(
                'auto_shipped_email',
                'automation',
                self::SEVERITY_OK,
                __('Email "Đơn hàng đã được gửi đi"', 'laca'),
                __('Email tự động gửi mã vận đơn cho khách đang bật.', 'laca'),
                $email_url
            );
        } else {
            $items[] = self::item(
                'auto_shipped_email',
                'automation',
                self::SEVERITY_WARN,
                __('Email "Đơn hàng đã được gửi đi"', 'laca'),
                __('Email gửi mã vận đơn đang tắt — khách sẽ không nhận thông báo khi gửi hàng.', 'laca'),
                $email_url
            );
        }

        return $items;
    }

    /**
     * Kiểm tra có ít nhất 1 hãng vận chuyển API hỗ trợ poll hành trình đang bật hay không.
     */
    private static function hasEnabledPollableCarrier(): bool
    {
        if (!class_exists(CarrierRegistry::class)) {
            return false;
        }

        foreach (CarrierRegistry::apiCarriers() as $carrier) {
            if (!$carrier->supportsPolling()) {
                continue;
            }
            $cid = $carrier->id();
            if (
                ($cid === 'ghn' && ShopSettings::isGhnEnabled())
                || ($cid === 'dhl' && ShopSettings::isDhlEnabled())
                || ($cid === 'ups' && ShopSettings::isUpsEnabled())
                || ($cid !== 'ghn' && $cid !== 'dhl' && $cid !== 'ups' && $carrier->isReady())
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lấy danh sách cổng thanh toán WooCommerce an toàn.
     *
     * @return array<string, WC_Payment_Gateway>
     */
    private static function paymentGateways(): array
    {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return [];
        }

        $list = WC()->payment_gateways()->payment_gateways();

        return is_array($list) ? $list : [];
    }

    /**
     * URL tới section cài đặt `Lix – Tự động hoá đơn hàng` (có thể trỏ thẳng vào 1 tab).
     */
    private static function lixSettingsUrl(?string $tab = null): string
    {
        if ($tab !== null && $tab !== '' && method_exists(ShopSettings::class, 'tabUrl')) {
            return ShopSettings::tabUrl($tab);
        }

        return admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section());
    }

    /**
     * Ánh xạ mã hạng mục kiểm tra sang anchor hướng dẫn trong `LixShopGuide`.
     */
    public static function guideAnchorForId(string $id): string
    {
        if (strpos($id, 'shipping_zone_') === 0) {
            return 'zones';
        }

        $map = [
            'tracking_page'            => 'orders-tracking-page',
            'payment_bacs'             => 'bank-vietqr',
            'payment_paypal'           => 'payment-paypal',
            'payment_paypal_usd'       => 'payment-paypal',
            'payment_sepay'            => 'bank-sepay',
            'payment_unpaid_timeout'   => 'orders-timeout',
            'warehouse_sender'         => 'warehouse-ghn-codes',
            'warehouse_packaging'      => 'warehouse-sender',
            'warehouse_missing_weight' => 'warehouse-sender',
            'carrier_ghn'              => 'ghn',
            'carrier_viettelpost'      => 'vtp',
            'carrier_vnpost'           => 'vnpost',
            'intl_config'              => 'intl-sender',
            'carrier_dhl'              => 'dhl',
            'carrier_ups'              => 'ups',
            'intl_hs_code'             => 'intl-sender',
            'auto_ship_poll'           => 'dhl',
            'auto_sepay_cleanup'       => 'bank-sepay',
            'auto_failed_actions'      => 'start',
            'auto_shipped_email'       => 'orders-tracking-page',
        ];

        return $map[$id] ?? '';
    }

    /**
     * Tạo 1 bản ghi kết quả kiểm tra theo cấu trúc chuẩn.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function item(
        string $id,
        string $group,
        string $severity,
        string $label,
        string $detail,
        string $fix_url,
        array $extra = []
    ): array {
        $anchor = self::guideAnchorForId($id);
        $guide_url = ($anchor !== '' && class_exists(ShopGuide::class))
            ? ShopGuide::url($anchor)
            : '';

        return array_merge(
            [
                'id'        => $id,
                'group'     => $group,
                'severity'  => $severity,
                'label'     => $label,
                'detail'    => $detail,
                'fix_url'   => $fix_url,
                'guide_url' => $guide_url,
            ],
            $extra
        );
    }
}
