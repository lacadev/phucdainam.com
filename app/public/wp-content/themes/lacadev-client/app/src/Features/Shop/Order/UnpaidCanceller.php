<?php

/**
 * Tự động nhắc thanh toán và huỷ đơn chuyển khoản (BACS) quá hạn qua Action Scheduler.
 *
 * - Khi đơn BACS vào trạng thái `on-hold` và thời hạn > 0:
 *   + Lên lịch `lix_shop_remind_unpaid` tại mốc 1/2 thời hạn (gửi lại email
 *     `WC_Email_Customer_On_Hold_Order` đúng 1 lần, đánh dấu meta `_lix_reminded`).
 *   + Lên lịch `lix_shop_cancel_unpaid` tại mốc hết hạn → chuyển sang `cancelled`
 *     (WooCommerce tự hoàn kho) nếu đơn vẫn `on-hold`, chưa paid và payment là `bacs`.
 * - Dùng group `lix-shop`, không lên lịch trùng (`as_next_scheduled_action`).
 * - HPOS-safe: chỉ dùng `wc_get_order()` và `$order->get_meta()/update_meta_data()/save()`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Order;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class UnpaidCanceller
{
    /** @deprecated Dùng Names::asHook('cancel_unpaid'). */
    public const ACTION_CANCEL = Names::AS_HOOKS['cancel_unpaid'];

    /** @deprecated Dùng Names::asHook('remind_unpaid'). */
    public const ACTION_REMIND = Names::AS_HOOKS['remind_unpaid'];

    /** @deprecated Dùng Names::asGroup(). */
    public const GROUP = Names::AS_GROUP_LEGACY;

    /** @deprecated Dùng Names::orderMeta('reminded'). */
    public const META_REMINDED = Names::ORDER_META['reminded'];

    public function __construct()
    {
        add_action('woocommerce_order_status_on-hold', [$this, 'scheduleForOrder'], 10, 2);
        add_action('woocommerce_order_status_processing', [$this, 'unscheduleForOrder'], 10, 1);
        add_action('woocommerce_order_status_cancelled', [$this, 'unscheduleForOrder'], 10, 1);

        add_action(Names::asHook('cancel_unpaid'), [$this, 'handleCancel'], 10, 1);
        add_action(Names::asHook('remind_unpaid'), [$this, 'handleRemind'], 10, 1);
    }

    /**
     * Lên lịch nhắc thanh toán và tự huỷ khi đơn BACS sang trạng thái Tạm giữ.
     *
     * @param int           $order_id
     * @param WC_Order|null $order
     */
    public function scheduleForOrder($order_id, $order = null): void
    {
        $order = $order instanceof WC_Order ? $order : wc_get_order((int) $order_id);
        if (!$order instanceof WC_Order || $order->get_payment_method() !== 'bacs') {
            return;
        }

        $hours = (float) ShopSettings::get('unpaid_timeout_hours', 48);
        if ($hours <= 0) {
            return;
        }

        if (!function_exists('as_schedule_single_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }

        $id = $order->get_id();
        $args = ['order_id' => $id];
        $now = time();
        $cancel_hook = Names::asHook('cancel_unpaid');
        $remind_hook = Names::asHook('remind_unpaid');
        $as_group = Names::asGroup();

        $cancel_at = $now + (int) round($hours * HOUR_IN_SECONDS);
        if (!as_next_scheduled_action($cancel_hook, $args, $as_group)) {
            as_schedule_single_action($cancel_at, $cancel_hook, $args, $as_group);
        }

        $remind_at = $now + (int) round(($hours / 2) * HOUR_IN_SECONDS);
        if (!$order->get_meta(Names::orderMeta('reminded')) && !as_next_scheduled_action($remind_hook, $args, $as_group)) {
            as_schedule_single_action($remind_at, $remind_hook, $args, $as_group);
        }
    }

    /**
     * Huỷ các tác vụ đã lên lịch khi đơn đã thanh toán hoặc đã bị huỷ.
     *
     * @param int $order_id
     */
    public function unscheduleForOrder($order_id): void
    {
        if (!function_exists('as_unschedule_all_actions')) {
            return;
        }

        $args = ['order_id' => (int) $order_id];
        $as_group = Names::asGroup();
        as_unschedule_all_actions(Names::asHook('cancel_unpaid'), $args, $as_group);
        as_unschedule_all_actions(Names::asHook('remind_unpaid'), $args, $as_group);
    }

    /**
     * Handler tự huỷ đơn BACS quá hạn chưa thanh toán.
     *
     * @param int|array<string, mixed> $order_id
     */
    public function handleCancel($order_id): void
    {
        $id = is_array($order_id) ? (int) ($order_id['order_id'] ?? 0) : (int) $order_id;
        if ($id <= 0) {
            return;
        }

        $order = wc_get_order($id);
        if (!$order instanceof WC_Order) {
            return;
        }

        if (!$order->has_status('on-hold') || $order->is_paid() || $order->get_payment_method() !== 'bacs') {
            return;
        }

        OrderLocale::with($order, static function () use ($order): void {
            $order->update_status(
                'cancelled',
                __('Tự động huỷ: quá hạn chưa nhận được chuyển khoản.', 'laca')
            );
        });

        $this->logInfo(sprintf('Auto-cancelled unpaid BACS order #%d.', $id));
    }

    /**
     * Handler gửi email nhắc chuyển khoản ở mốc nửa thời hạn (tối đa 1 lần).
     *
     * @param int|array<string, mixed> $order_id
     */
    public function handleRemind($order_id): void
    {
        $id = is_array($order_id) ? (int) ($order_id['order_id'] ?? 0) : (int) $order_id;
        if ($id <= 0) {
            return;
        }

        $order = wc_get_order($id);
        if (!$order instanceof WC_Order) {
            return;
        }

        if (
            !$order->has_status('on-hold')
            || $order->is_paid()
            || $order->get_payment_method() !== 'bacs'
            || (bool) $order->get_meta(Names::orderMeta('reminded'))
        ) {
            return;
        }

        // Đánh dấu trước khi gửi email để chống gửi trùng nếu job bị thử lại.
        $order->update_meta_data(Names::orderMeta('reminded'), '1');
        $order->save();

        $mailer = function_exists('WC') ? WC()->mailer() : null;
        if ($mailer && isset($mailer->emails['WC_Email_Customer_On_Hold_Order'])) {
            OrderLocale::prime($order);
            $mailer->emails['WC_Email_Customer_On_Hold_Order']->trigger($id, $order);
        }

        $order->add_order_note(__('Đã gửi email nhắc thanh toán chuyển khoản trước hạn tự huỷ.', 'laca'));
        $this->logInfo(sprintf('Sent unpaid BACS reminder email for order #%d.', $id));
    }

    private function logInfo(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info($message, ['source' => 'lix-shop']);
        }
    }
}
