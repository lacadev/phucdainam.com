<?php

/**
 * Khối "Theo dõi đơn hàng" phía khách & cột "Vận chuyển" trong My Account › Đơn hàng.
 *
 * - Hiển thị qua hook `woocommerce_order_details_after_order_table` (priority 15), tự động xuất hiện
 *   trên cả trang cảm ơn, My Account › Xem đơn và trang tra cứu đơn `[woocommerce_order_tracking]`.
 * - Chỉ hiển thị khi đơn có ít nhất 1 vận đơn chưa huỷ; KHÔNG rò rỉ dữ liệu nội bộ (phí ship hãng,
 *   raw meta, link nhãn/hoá đơn, nonce, nút huỷ).
 * - Tái dụng nút sao chép Vanilla JS (`[data-lix-copy]`) và bảng nhãn trạng thái dùng chung
 *   `LixTrackingEvent::statusLabel()`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Front;

use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\DTO\TrackingEvent;
use App\Features\Shop\Shipping\ShipmentService;
use App\Features\Shop\Support\Names;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class OrderTracking
{
    public const COLUMN_ID = 'lix-shipping';
    private const VISIBLE_EVENTS_LIMIT = 3;

    public function __construct()
    {
        add_action('woocommerce_order_details_after_order_table', [$this, 'render'], 15, 1);
        add_filter('woocommerce_account_orders_columns', [$this, 'addOrdersColumn'], 20, 1);
        add_action('woocommerce_my_account_my_orders_column_' . self::COLUMN_ID, [$this, 'renderOrdersColumn'], 10, 1);
    }

    /**
     * In khối "Theo dõi đơn hàng" ngay dưới bảng chi tiết đơn hàng khi có vận đơn hiệu lực.
     *
     * @param WC_Order|int $order
     */
    public function render($order): void
    {
        if (!$order instanceof WC_Order) {
            $order = is_numeric($order) ? wc_get_order((int) $order) : null;
        }
        if (!$order instanceof WC_Order) {
            return;
        }

        $shipments = ShipmentService::getActiveShipments($order);
        if (empty($shipments)) {
            return;
        }

        if (
            function_exists('lix_order_layout_is_split')
            && function_exists('lix_order_layout_push_main')
            && lix_order_layout_is_split()
        ) {
            ob_start();
            $this->renderSection($order, $shipments);
            lix_order_layout_push_main('shipping', (string) ob_get_clean());
            return;
        }

        $this->renderSection($order, $shipments);
    }

    /**
     * Xuất HTML khối theo dõi đơn hàng cho các vận đơn hiệu lực.
     *
     * @param WC_Order      $order
     * @param LixShipment[] $shipments
     */
    private function renderSection(WC_Order $order, array $shipments): void
    {
        $events_by_code = $this->activeEventsByCode($order, $shipments);

        $dt_format = trim((string) get_option('date_format') . ' ' . (string) get_option('time_format'));
        if ($dt_format === '') {
            $dt_format = 'd/m/Y H:i';
        }

        $checked_at = absint($order->get_meta(Names::orderMeta('tracking_checked_at')));
        $heading_id = 'lix-order-tracking-heading-' . $order->get_id();
        ?>
        <section class="lix-order-tracking" aria-labelledby="<?php echo esc_attr($heading_id); ?>">
            <h2 id="<?php echo esc_attr($heading_id); ?>" class="lix-order-tracking__title">
                <?php esc_html_e('Theo dõi đơn hàng', 'laca'); ?>
            </h2>

            <div class="lix-order-tracking__list">
                <?php foreach ($shipments as $shipment) : ?>
                    <?php
                    $carrier_label = CarrierRegistry::label($shipment->carrier);
                    $track_url = CarrierRegistry::trackingUrl($shipment->carrier, $shipment->tracking_no);
                    $code_key = strtolower(trim($shipment->tracking_no));
                    $ship_events = $events_by_code[$code_key] ?? [];

                    $latest_status = !empty($ship_events)
                        ? $ship_events[0]->status
                        : TrackingEvent::STATUS_CREATED;
                    $status_label = TrackingEvent::statusLabel($latest_status);
                    $status_mod = sanitize_html_class(str_replace('_', '-', $latest_status));

                    $visible_events = array_slice($ship_events, 0, self::VISIBLE_EVENTS_LIMIT);
                    $hidden_events = array_slice($ship_events, self::VISIBLE_EVENTS_LIMIT);
                    $copy_aria = sprintf(
                        /* translators: %s: mã vận đơn */
                        __('Sao chép mã vận đơn %s', 'laca'),
                        $shipment->tracking_no
                    );
                    ?>
                    <article class="lix-order-tracking__item">
                        <div class="lix-order-tracking__head">
                            <div class="lix-order-tracking__meta">
                                <span class="lix-order-tracking__carrier"><?php echo esc_html($carrier_label); ?></span>
                                <div class="lix-order-tracking__code-row">
                                    <code class="lix-order-tracking__code"><?php echo esc_html($shipment->tracking_no); ?></code>
                                    <button
                                        type="button"
                                        class="lix-order-tracking__copy"
                                        data-lix-copy="<?php echo esc_attr($shipment->tracking_no); ?>"
                                        data-copy-value="<?php echo esc_attr($shipment->tracking_no); ?>"
                                        data-label-default="<?php esc_attr_e('Sao chép mã', 'laca'); ?>"
                                        data-label-copied="<?php esc_attr_e('Đã sao chép', 'laca'); ?>"
                                        aria-label="<?php echo esc_attr($copy_aria); ?>"
                                    >
                                        <?php esc_html_e('Sao chép mã', 'laca'); ?>
                                    </button>
                                </div>
                            </div>

                            <div class="lix-order-tracking__actions">
                                <span class="lix-order-tracking__status lix-order-tracking__status--<?php echo esc_attr($status_mod); ?>">
                                    <?php echo esc_html($status_label); ?>
                                </span>
                                <?php if ($track_url !== '') : ?>
                                    <a
                                        class="lix-order-tracking__link"
                                        href="<?php echo esc_url($track_url); ?>"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        <?php esc_html_e('Tra cứu trên trang hãng', 'laca'); ?>
                                        <span class="screen-reader-text"> <?php esc_html_e('(mở tab mới)', 'laca'); ?></span>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if (!empty($visible_events)) : ?>
                            <ol class="lix-order-tracking__events lix-timeline">
                                <?php foreach ($visible_events as $ev_index => $ev) : ?>
                                    <?php $this->renderEventItem($ev, $dt_format, $ev_index === 0); ?>
                                <?php endforeach; ?>
                            </ol>
                        <?php endif; ?>

                        <?php if (!empty($hidden_events)) : ?>
                            <details class="lix-order-tracking__more">
                                <summary class="lix-order-tracking__more-summary">
                                    <?php
                                    echo esc_html(sprintf(
                                        /* translators: %d: số mốc hành trình cũ hơn đang được thu gọn */
                                        __('Xem toàn bộ hành trình (%d)', 'laca'),
                                        count($hidden_events)
                                    ));
                                    ?>
                                </summary>
                                <ol class="lix-order-tracking__events lix-order-tracking__events--more lix-timeline">
                                    <?php foreach ($hidden_events as $ev) : ?>
                                        <?php $this->renderEventItem($ev, $dt_format, false); ?>
                                    <?php endforeach; ?>
                                </ol>
                            </details>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if ($checked_at > 0) : ?>
                <p class="lix-order-tracking__updated">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: thời điểm cập nhật hành trình gần nhất */
                        __('Cập nhật lần cuối: %s', 'laca'),
                        wp_date($dt_format, $checked_at)
                    ));
                    ?>
                </p>
            <?php endif; ?>
        </section>
        <?php
    }

    /**
     * Chèn cột "Vận chuyển" (`lix-shipping`) vào trước cột `order-actions` trong My Account › Đơn hàng.
     *
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function addOrdersColumn(array $columns): array
    {
        $updated = [];
        $inserted = false;

        foreach ($columns as $key => $label) {
            if ($key === 'order-actions') {
                $updated[self::COLUMN_ID] = __('Vận chuyển', 'laca');
                $inserted = true;
            }
            $updated[$key] = $label;
        }

        if (!$inserted) {
            $updated[self::COLUMN_ID] = __('Vận chuyển', 'laca');
        }

        return $updated;
    }

    /**
     * In nhãn trạng thái vận chuyển mới nhất của đơn hàng trong cột `lix-shipping` (không truy vấn thêm).
     *
     * @param WC_Order $order
     */
    public function renderOrdersColumn($order): void
    {
        if (!$order instanceof WC_Order) {
            echo '—';
            return;
        }

        $active = ShipmentService::getActiveShipments($order);
        if (empty($active)) {
            echo '<span class="lix-order-tracking-col lix-order-tracking-col--empty">—</span>';
            return;
        }

        $events_by_code = $this->activeEventsByCode($order, $active);
        $latest_event = null;
        foreach ($events_by_code as $ship_events) {
            if (empty($ship_events)) {
                continue;
            }
            $candidate = $ship_events[0];
            if ($latest_event === null || $candidate->occurred_at >= $latest_event->occurred_at) {
                $latest_event = $candidate;
            }
        }

        $status = $latest_event instanceof TrackingEvent
            ? $latest_event->status
            : TrackingEvent::STATUS_CREATED;

        $mod = sanitize_html_class(str_replace('_', '-', $status));
        printf(
            '<span class="lix-order-tracking-col lix-order-tracking-col--%1$s">%2$s</span>',
            esc_attr($mod),
            esc_html(TrackingEvent::statusLabel($status))
        );
    }

    /**
     * Nhóm các mốc hành trình theo mã vận đơn (lowercase, trim) chỉ cho các vận đơn đang hiệu lực,
     * sắp xếp từ mới nhất đến cũ nhất (`occurred_at` giảm dần, cùng thời điểm ưu tiên mốc sau cùng).
     * Dùng chung giữa khối theo dõi đơn và cột "Vận chuyển" để tránh lệch khi có vận đơn đã huỷ.
     *
     * @param WC_Order      $order
     * @param LixShipment[] $active_shipments
     * @return array<string, LixTrackingEvent[]>
     */
    private function activeEventsByCode(WC_Order $order, array $active_shipments): array
    {
        $by_code = [];
        foreach ($active_shipments as $shipment) {
            $key = strtolower(trim($shipment->tracking_no));
            if ($key !== '') {
                $by_code[$key] = [];
            }
        }

        if (empty($by_code)) {
            return [];
        }

        foreach (ShipmentService::getTrackingEvents($order) as $ev) {
            $key = strtolower(trim($ev->tracking_no));
            if ($key !== '' && array_key_exists($key, $by_code)) {
                $by_code[$key][] = $ev;
            }
        }

        foreach ($by_code as $key => $list) {
            if (count($list) <= 1) {
                continue;
            }
            $indexed = [];
            foreach ($list as $idx => $ev) {
                $indexed[] = ['idx' => $idx, 'ev' => $ev];
            }
            usort(
                $indexed,
                static function (array $a, array $b): int {
                    $cmp = $b['ev']->occurred_at <=> $a['ev']->occurred_at;
                    return $cmp !== 0 ? $cmp : ($b['idx'] <=> $a['idx']);
                }
            );
            $by_code[$key] = array_map(static fn (array $row): TrackingEvent => $row['ev'], $indexed);
        }

        return $by_code;
    }

    /**
     * In 1 mốc hành trình vận chuyển (escape 100%, giữ nguyên mô tả gốc từ hãng).
     */
    private function renderEventItem(TrackingEvent $event, string $dt_format, bool $is_latest = false): void
    {
        $item_class = 'lix-order-tracking__event lix-timeline__item' . ($is_latest ? ' lix-timeline__item--latest' : '');
        ?>
        <li class="<?php echo esc_attr($item_class); ?>">
            <time class="lix-order-tracking__time lix-timeline__time" datetime="<?php echo esc_attr(wp_date('c', $event->occurred_at)); ?>">
                <?php echo esc_html(wp_date($dt_format, $event->occurred_at)); ?>
            </time>
            <span class="lix-order-tracking__event-status lix-timeline__title">
                <?php echo esc_html(TrackingEvent::statusLabel($event->status)); ?>
            </span>
            <?php if ($event->description !== '') : ?>
                <span class="lix-order-tracking__event-desc lix-timeline__desc">
                    <?php echo esc_html($event->description); ?>
                </span>
            <?php endif; ?>
        </li>
        <?php
    }
}
