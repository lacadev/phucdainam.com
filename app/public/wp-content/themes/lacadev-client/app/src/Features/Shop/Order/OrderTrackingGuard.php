<?php

/**
 * Chống dò mã đơn hàng trên trang tra cứu `[woocommerce_order_tracking]` theo IP.
 *
 * - Hook sớm ở `template_redirect` (priority 1) khi có request gửi `orderid` + `order_email`
 *   với nonce `woocommerce-order_tracking` hợp lệ.
 * - Gửi `nocache_headers()` + `DONOTCACHEPAGE` khi có tham số tra cứu để LiteSpeed/page cache
 *   không cache trang kết quả hoặc form đã điền sẵn.
 * - Đếm số lần tra cứu sai theo hash IP trong cửa sổ 15 phút (transient `lix_track_fail_{hash}`).
 * - Sai ≥ 10 lần / 15 phút (mở filter `lix_order_tracking_max_failures` và `lix_order_tracking_window`):
 *   xoá `orderid`/`order_email` khỏi `$_POST`/`$_REQUEST` để WooCommerce không tra cứu,
 *   thêm notice lỗi chung và ghi 1 dòng log (chỉ hash IP, tuyệt đối không ghi email).
 * - Tra cứu đúng không tăng và không xoá bộ đếm.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Order;

use App\Features\Shop\Support\Names;
use WC_Geolocation;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class OrderTrackingGuard
{
    /** @deprecated Dùng Names::optionPrefix('track_fail_'). */
    public const TRANSIENT_PREFIX = Names::OPTION_PREFIXES['track_fail_'];
    public const DEFAULT_MAX_FAILURES = 10;
    public const DEFAULT_WINDOW_SEC = 15 * MINUTE_IN_SECONDS;
    public const GROUP = 'lix-shop';

    public function __construct()
    {
        add_action('template_redirect', [$this, 'intercept'], 1);
    }

    /**
     * Chặn cache cho request tra cứu và kiểm soát giới hạn số lần tra cứu sai theo IP.
     * Trả về `true` nếu request bị chặn do vượt ngưỡng, `false` trong các trường hợp còn lại.
     */
    public function intercept(): bool
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Đọc sự hiện diện của tham số tra cứu rồi xác thực nonce ngay bên dưới.
        $has_submission = isset($_REQUEST['orderid']) && isset($_REQUEST['order_email']);
        $has_prefill = isset($_GET['lix_order']) && absint(wp_unslash((string) $_GET['lix_order'])) > 0;
        // phpcs:enable

        if ($has_submission || $has_prefill) {
            self::disablePageCache();
        }

        if (!$has_submission) {
            return false;
        }

        // Xác thực nonce giống WC_Shortcode_Order_Tracking::output(); nonce sai → bỏ qua, không đếm.
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended
        $nonce = '';
        if (isset($_POST['woocommerce-order-tracking-nonce'])) {
            $nonce = sanitize_text_field(wp_unslash((string) $_POST['woocommerce-order-tracking-nonce']));
        } elseif (isset($_REQUEST['woocommerce-order-tracking-nonce'])) {
            $nonce = sanitize_text_field(wp_unslash((string) $_REQUEST['woocommerce-order-tracking-nonce']));
        } elseif (isset($_REQUEST['_wpnonce'])) {
            $nonce = sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce']));
        }
        // phpcs:enable

        if ($nonce === '' || !wp_verify_nonce($nonce, 'woocommerce-order_tracking')) {
            return false;
        }

        $ip_hash = self::ipHash(self::clientIp());
        $key = self::transientKey($ip_hash);
        $max_failures = self::maxFailures();
        $window = self::windowSeconds();

        $state = self::readState($key);
        $count = $state['count'];

        if ($count >= $max_failures) {
            unset($_POST['orderid'], $_POST['order_email'], $_REQUEST['orderid'], $_REQUEST['order_email']);

            if (function_exists('wc_add_notice')) {
                wc_add_notice(
                    __('Bạn đã thử quá nhiều lần. Vui lòng đợi 15 phút rồi thử lại.', 'laca'),
                    'error'
                );
            }

            if (!$state['logged']) {
                $state['logged'] = true;
                self::writeState($key, $state, $window);
                self::logBlocked($ip_hash, $count);
            }

            return true;
        }

        // Kiểm tra khớp đơn hàng theo đúng logic của WC_Shortcode_Order_Tracking::output().
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- Đã xác thực nonce ở trên.
        $raw_order_id = empty($_REQUEST['orderid'])
            ? ''
            : ltrim(wc_clean(wp_unslash((string) $_REQUEST['orderid'])), '#');
        $order_email = empty($_REQUEST['order_email'])
            ? ''
            : sanitize_email(wp_unslash((string) $_REQUEST['order_email']));
        // phpcs:enable

        $matched = self::matchesOrder($raw_order_id, $order_email);
        if (!$matched) {
            $now = time();
            if ($state['started_at'] <= 0) {
                $state['started_at'] = $now;
            }
            $state['count'] = $count + 1;
            self::writeState($key, $state, $window);
        }

        return false;
    }

    /**
     * Đọc số lần tra cứu sai hiện tại theo IP (hỗ trợ kiểm thử).
     */
    public static function failureCount(?string $ip = null): int
    {
        $resolved_ip = $ip !== null ? $ip : self::clientIp();
        $state = self::readState(self::transientKey(self::ipHash($resolved_ip)));

        return $state['count'];
    }

    /**
     * Xoá bộ đếm lỗi theo IP (dùng trong test cleanup).
     */
    public static function reset(?string $ip = null): void
    {
        $resolved_ip = $ip !== null ? $ip : self::clientIp();
        delete_transient(self::transientKey(self::ipHash($resolved_ip)));
    }

    /**
     * Ngưỡng số lần sai tối đa trong cửa sổ thời gian (mặc định 10).
     */
    public static function maxFailures(): int
    {
        return max(1, absint(apply_filters('lix_order_tracking_max_failures', self::DEFAULT_MAX_FAILURES)));
    }

    /**
     * Cửa sổ đếm số lần sai tính bằng giây (mặc định 15 phút).
     */
    public static function windowSeconds(): int
    {
        return max(60, absint(apply_filters('lix_order_tracking_window', self::DEFAULT_WINDOW_SEC)));
    }

    /**
     * Băm IP bằng `wp_hash` (không lưu hay ghi IP gốc).
     */
    public static function ipHash(string $ip): string
    {
        $clean = trim($ip);

        return wp_hash($clean !== '' ? $clean : 'unknown');
    }

    /**
     * Tên transient lưu bộ đếm lỗi cho 1 hash IP.
     */
    public static function transientKey(string $ip_hash): string
    {
        return Names::optionPrefix('track_fail_') . $ip_hash;
    }

    /**
     * Lấy địa chỉ IP hiện tại của khách (qua `WC_Geolocation`, mở filter cho test).
     */
    public static function clientIp(): string
    {
        $ip = '';
        if (class_exists('WC_Geolocation') && method_exists('WC_Geolocation', 'get_ip_address')) {
            $ip = (string) WC_Geolocation::get_ip_address();
        }
        if ($ip === '' && !empty($_SERVER['REMOTE_ADDR'])) {
            $ip = sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']));
        }

        $filtered = apply_filters('lix_order_tracking_client_ip', $ip);

        return is_string($filtered) ? trim($filtered) : '';
    }

    /**
     * So khớp mã đơn + email thanh toán theo đúng logic `WC_Shortcode_Order_Tracking::output()`.
     */
    private static function matchesOrder(string $raw_order_id, string $order_email): bool
    {
        if ($raw_order_id === '' || $order_email === '') {
            return false;
        }

        $filtered_id = apply_filters('woocommerce_shortcode_order_tracking_order_id', $raw_order_id);
        $order_id = absint($filtered_id);
        if ($order_id <= 0) {
            return false;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order || $order->get_id() <= 0) {
            return false;
        }

        return strtolower((string) $order->get_billing_email()) === strtolower($order_email);
    }

    /**
     * @return array{count: int, started_at: int, logged: bool}
     */
    private static function readState(string $key): array
    {
        $raw = get_transient($key);
        if (is_array($raw)) {
            return [
                'count'      => max(0, absint($raw['count'] ?? 0)),
                'started_at' => max(0, absint($raw['started_at'] ?? 0)),
                'logged'     => !empty($raw['logged']),
            ];
        }
        if (is_numeric($raw)) {
            return [
                'count'      => max(0, absint($raw)),
                'started_at' => time(),
                'logged'     => false,
            ];
        }

        return [
            'count'      => 0,
            'started_at' => 0,
            'logged'     => false,
        ];
    }

    /**
     * @param array{count: int, started_at: int, logged: bool} $state
     */
    private static function writeState(string $key, array $state, int $window): void
    {
        $elapsed = $state['started_at'] > 0 ? max(0, time() - $state['started_at']) : 0;
        $ttl = max(1, $window - $elapsed);
        set_transient($key, $state, $ttl);
    }

    private static function disablePageCache(): void
    {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
        }
        do_action('litespeed_control_set_nocache', 'lix order tracking');
    }

    private static function logBlocked(string $ip_hash, int $failures): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        wc_get_logger()->warning(
            sprintf('Order tracking rate-limit blocked ip_hash=%s failures=%d', $ip_hash, $failures),
            ['source' => self::GROUP]
        );
    }
}
