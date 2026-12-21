<?php

/**
 * Lưu locale của khách lúc tạo đơn (`_lix_locale`) và chuyển locale khi gửi
 * email/ghi chú cho khách.
 *
 * Site dùng Polylang Pro (không cài Polylang for WooCommerce), nên mặc định
 * WooCommerce chỉ chuyển email khách về locale gốc của site (`wc_switch_to_site_locale`).
 *
 * Lưu ý WC 11.3: `WC_Email::trigger()` gọi `setup_locale()` TRƯỚC khi gán `$this->object`,
 * nên không thể đọc `$email->object` bên trong `setupEmailLocale()`. Class này mồi trước
 * ID đơn hàng (`self::prime()`) ở priority 1 trên mọi action `*_notification` (từ
 * `woocommerce_email_actions`) và `woocommerce_before_resend_order_emails`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Order;

use App\Features\Shop\Support\Names;
use WC_Email;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class OrderLocale
{
    /** @deprecated Dùng Names::orderMeta('locale'). */
    public const META_KEY = Names::ORDER_META['locale'];

    private static ?int $primedOrderId = null;

    /**
     * Trạng thái switch locale theo từng instance WC_Email (`spl_object_id($email) => bool`).
     *
     * @var array<int, bool>
     */
    private array $switchedFor = [];

    public function __construct()
    {
        add_action('woocommerce_checkout_create_order', [$this, 'saveOrderLocale'], 10, 2);
        add_filter('woocommerce_email_actions', [$this, 'hookEmailActions'], 99);
        add_action('woocommerce_before_resend_order_emails', [self::class, 'prime'], 1, 1);
        add_filter('woocommerce_allow_switching_email_locale', [$this, 'setupEmailLocale'], 10, 2);
        add_filter('woocommerce_allow_restoring_email_locale', [$this, 'restoreEmailLocale'], 10, 2);
    }

    /**
     * Mồi ID đơn hàng trước khi WC_Email::trigger() chạy setup_locale().
     *
     * @param int|WC_Order|array<string, mixed>|mixed $arg
     */
    public static function prime($arg): void
    {
        $order_id = 0;

        if ($arg instanceof WC_Order) {
            $order_id = $arg->get_id();
        } elseif (is_numeric($arg)) {
            $order_id = (int) $arg;
        } elseif (is_array($arg) && isset($arg['order_id']) && is_numeric($arg['order_id'])) {
            $order_id = (int) $arg['order_id'];
        }

        if ($order_id > 0) {
            self::$primedOrderId = $order_id;
        }
    }

    /**
     * Chỉ gắn `prime()` ở priority 1 cho các action gắn với đơn hàng (tránh bắt
     * nhầm customer_id của `woocommerce_created_customer`, `woocommerce_reset_password`…).
     *
     * @param string[] $actions
     * @return string[]
     */
    public function hookEmailActions(array $actions): array
    {
        foreach ($actions as $action) {
            if (!is_string($action) || $action === '') {
                continue;
            }

            if (
                strpos($action, 'woocommerce_order_status_') === 0
                || strpos($action, 'woocommerce_new_customer_note') === 0
                || strpos($action, '_order_') !== false
            ) {
                add_action($action . '_notification', [self::class, 'prime'], 1, 1);
            }
        }

        return $actions;
    }

    /**
     * Lưu locale hiện tại vào meta đơn hàng (HPOS-safe).
     *
     * @param WC_Order             $order
     * @param array<string, mixed> $data
     */
    public function saveOrderLocale($order, $data): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $order->update_meta_data(Names::orderMeta('locale'), determine_locale());
    }

    /**
     * Đọc locale đã lưu trên đơn hàng.
     */
    public static function getLocale(WC_Order $order): string
    {
        return sanitize_text_field((string) $order->get_meta(Names::orderMeta('locale')));
    }

    /**
     * Chạy callback trong đúng locale của đơn hàng rồi khôi phục lại locale cũ.
     *
     * @template T
     * @param WC_Order      $order
     * @param callable(): T $fn
     * @return T
     */
    public static function with(WC_Order $order, callable $fn)
    {
        $locale = self::getLocale($order);
        $switched = $locale !== '' && $locale !== determine_locale() && switch_to_locale($locale);

        try {
            return $fn();
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * Chuyển locale email khách sang `_lix_locale` của đơn từ `$primedOrderId`.
     *
     * @param bool          $allow
     * @param WC_Email|null $email
     */
    public function setupEmailLocale($allow, $email = null): bool
    {
        if (!$allow || !$email instanceof WC_Email || !$email->is_customer_email()) {
            return (bool) $allow;
        }

        if (self::$primedOrderId === null) {
            return (bool) $allow;
        }

        $order = wc_get_order(self::$primedOrderId);
        if (!$order instanceof WC_Order) {
            return (bool) $allow;
        }

        $locale = self::getLocale($order);
        if ($locale === '') {
            return (bool) $allow;
        }

        $switched = $locale !== determine_locale() && switch_to_locale($locale);
        $this->switchedFor[spl_object_id($email)] = $switched;

        // Trả false kể cả khi đã ở đúng locale để WC không ép về wc_switch_to_site_locale().
        return false;
    }

    /**
     * Khôi phục locale đúng cho chính instance email đã xử lý ở setupEmailLocale().
     * Mọi email khách khi kết thúc đều reset `$primedOrderId = null` để tránh dính sang email sau.
     *
     * @param bool          $allow
     * @param WC_Email|null $email
     */
    public function restoreEmailLocale($allow, $email = null): bool
    {
        if (!$email instanceof WC_Email) {
            return (bool) $allow;
        }

        $object_id = spl_object_id($email);
        if (!array_key_exists($object_id, $this->switchedFor)) {
            if ($email->is_customer_email()) {
                self::$primedOrderId = null;
            }

            return (bool) $allow;
        }

        $switched = $this->switchedFor[$object_id];
        unset($this->switchedFor[$object_id]);

        if ($switched) {
            restore_previous_locale();
        }

        self::$primedOrderId = null;

        return false;
    }
}
