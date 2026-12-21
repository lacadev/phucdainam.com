<?php

/**
 * Trạng thái đơn hàng tuỳ biến cho quy trình vận hành LIX Roastery:
 * - `wc-lix-packing`  : Đang đóng gói
 * - `wc-lix-shipped`  : Đã giao vận chuyển
 *
 * Cả hai trạng thái được tính là đã thanh toán (paid), hiển thị trong báo cáo
 * WooCommerce, cho phép đặt lại đơn, và có bulk action "Chuyển sang Đang đóng gói"
 * tương thích cả HPOS (`woocommerce_page_wc-orders`) lẫn legacy (`edit-shop_order`).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Order;

use App\Features\Shop\Support\Names;

if (!defined('ABSPATH')) {
    exit;
}

class OrderStatuses
{
    /** @deprecated Dùng OrderStatuses::wcPacking() hoặc Names::wcStatus('packing'). */
    public const STATUS_PACKING = 'wc-' . Names::STATUSES['packing'];

    /** @deprecated Dùng OrderStatuses::wcShipped() hoặc Names::wcStatus('shipped'). */
    public const STATUS_SHIPPED = 'wc-' . Names::STATUSES['shipped'];

    /** @deprecated Dùng OrderStatuses::packing() hoặc Names::status('packing'). */
    public const SLUG_PACKING = Names::STATUSES['packing'];

    /** @deprecated Dùng OrderStatuses::shipped() hoặc Names::status('shipped'). */
    public const SLUG_SHIPPED = Names::STATUSES['shipped'];

    public static function packing(): string
    {
        return Names::status('packing');
    }

    public static function shipped(): string
    {
        return Names::status('shipped');
    }

    public static function wcPacking(): string
    {
        return Names::wcStatus('packing');
    }

    public static function wcShipped(): string
    {
        return Names::wcStatus('shipped');
    }

    public function __construct()
    {
        add_action('init', [$this, 'registerPostStatuses'], 9);
        add_filter('wc_order_statuses', [$this, 'registerOrderStatuses']);
        add_filter('woocommerce_order_is_paid_statuses', [$this, 'addPaidStatuses']);
        add_filter('woocommerce_reports_order_statuses', [$this, 'addReportStatuses']);
        add_filter('woocommerce_valid_order_statuses_for_order_again', [$this, 'addOrderAgainStatuses']);

        // Bulk action trên cả HPOS và legacy order list.
        add_filter('bulk_actions-woocommerce_page_wc-orders', [$this, 'addBulkActions']);
        add_filter('bulk_actions-edit-shop_order', [$this, 'addBulkActions']);
    }

    /**
     * Đăng ký post status chuẩn WordPress/WooCommerce.
     */
    public function registerPostStatuses(): void
    {
        register_post_status(self::wcPacking(), [
            'label'                     => _x('Đang đóng gói', 'Order status', 'laca'),
            'public'                    => false,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            /* translators: %s: số lượng đơn hàng đang đóng gói */
            'label_count'               => _n_noop(
                'Đang đóng gói <span class="count">(%s)</span>',
                'Đang đóng gói <span class="count">(%s)</span>',
                'laca'
            ),
        ]);

        register_post_status(self::wcShipped(), [
            'label'                     => _x('Đã giao vận chuyển', 'Order status', 'laca'),
            'public'                    => false,
            'exclude_from_search'       => false,
            'show_in_admin_all_list'    => true,
            'show_in_admin_status_list' => true,
            /* translators: %s: số lượng đơn hàng đã giao vận chuyển */
            'label_count'               => _n_noop(
                'Đã giao vận chuyển <span class="count">(%s)</span>',
                'Đã giao vận chuyển <span class="count">(%s)</span>',
                'laca'
            ),
        ]);
    }

    /**
     * Chèn 2 trạng thái mới ngay sau `wc-processing`.
     *
     * @param array<string, string> $statuses
     * @return array<string, string>
     */
    public function registerOrderStatuses(array $statuses): array
    {
        $new_statuses = [];
        $inserted = false;

        foreach ($statuses as $key => $label) {
            $new_statuses[$key] = $label;
            if ($key === 'wc-processing') {
                $new_statuses[self::wcPacking()] = _x('Đang đóng gói', 'Order status', 'laca');
                $new_statuses[self::wcShipped()] = _x('Đã giao vận chuyển', 'Order status', 'laca');
                $inserted = true;
            }
        }

        if (!$inserted) {
            $new_statuses[self::wcPacking()] = _x('Đang đóng gói', 'Order status', 'laca');
            $new_statuses[self::wcShipped()] = _x('Đã giao vận chuyển', 'Order status', 'laca');
        }

        return $new_statuses;
    }

    /**
     * Tính `lix-packing` và `lix-shipped` là đơn đã thanh toán.
     *
     * @param string[] $statuses
     * @return string[]
     */
    public function addPaidStatuses(array $statuses): array
    {
        return array_values(array_unique(array_merge($statuses, [
            self::packing(),
            self::shipped(),
        ])));
    }

    /**
     * Hiển thị `lix-packing` và `lix-shipped` trong báo cáo doanh thu WooCommerce.
     *
     * @param mixed $statuses
     * @return mixed
     */
    public function addReportStatuses($statuses)
    {
        if (!is_array($statuses)) {
            return $statuses;
        }

        return array_values(array_unique(array_merge($statuses, [
            self::packing(),
            self::shipped(),
        ])));
    }

    /**
     * Cho phép khách đặt lại đơn khi đơn đang ở `lix-packing` hoặc `lix-shipped`.
     *
     * @param string[] $statuses
     * @return string[]
     */
    public function addOrderAgainStatuses(array $statuses): array
    {
        return array_values(array_unique(array_merge($statuses, [
            self::packing(),
            self::shipped(),
        ])));
    }

    /**
     * Thêm bulk action "Chuyển sang Đang đóng gói" (`mark_lix-packing`).
     * WooCommerce (cả HPOS ListTable và legacy) tự xử lý prefix `mark_` cho status hợp lệ.
     *
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addBulkActions(array $actions): array
    {
        $new_actions = [];
        $inserted = false;

        foreach ($actions as $key => $label) {
            $new_actions[$key] = $label;
            if ($key === 'mark_processing') {
                $new_actions['mark_' . self::packing()] = __('Chuyển sang Đang đóng gói', 'laca');
                $inserted = true;
            }
        }

        if (!$inserted) {
            $new_actions['mark_' . self::packing()] = __('Chuyển sang Đang đóng gói', 'laca');
        }

        return $new_actions;
    }
}
