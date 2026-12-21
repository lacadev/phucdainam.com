<?php

/**
 * Dịch vụ quản lý vận đơn trên đơn hàng WooCommerce (HPOS-safe).
 *
 * - Tạo vận đơn qua API carrier (`createViaApi`), nhập mã vận đơn tay (`addManual`),
 *   huỷ vận đơn (`cancel`), gộp hành trình & cập nhật trạng thái (`applyEvents`).
 * - Đồng bộ meta phụ `_lix_tracking_numbers` (`|code1|code2|`) để webhook tra cứu
 *   đơn nhanh qua `wc_get_orders()`.
 * - Tự động xếp Action Scheduler `lix_ship_auto_create` khi đơn chuyển `lix-packing`
 *   (nếu admin bật tuỳ chọn) và hỗ trợ bulk action "Tạo vận đơn GHN" (HPOS + legacy).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

use App\Features\Shop\Order\OrderLocale;
use App\Features\Shop\Order\OrderStatuses;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\DTO\Shipment;
use App\Features\Shop\Shipping\DTO\TrackingEvent;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\OrderLock;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;
use Throwable;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class ShipmentService
{
    /** @deprecated Dùng Names::orderMeta('shipments'). */
    public const META_SHIPMENTS = Names::ORDER_META['shipments'];

    /** @deprecated Dùng Names::orderMeta('ship_docs'). */
    public const META_DOCS = Names::ORDER_META['ship_docs'];

    /** @deprecated Dùng Names::orderMeta('tracking_numbers'). */
    public const META_TRACKING_NUMBERS = Names::ORDER_META['tracking_numbers'];

    /** @deprecated Dùng Names::orderMeta('poll_carriers'). */
    public const META_POLL_CARRIERS = Names::ORDER_META['poll_carriers'];

    /** @deprecated Dùng Names::orderMeta('tracking_events'). */
    public const META_TRACKING_EVENTS = Names::ORDER_META['tracking_events'];

    /** @deprecated Dùng Names::orderMeta('tracking_status'). */
    public const META_TRACKING_STATUS = Names::ORDER_META['tracking_status'];

    /** @deprecated Dùng Names::orderMeta('tracking_checked_at'). */
    public const META_TRACKING_CHECKED_AT = Names::ORDER_META['tracking_checked_at'];

    /** @deprecated Dùng Names::orderMeta('shipped_emailed'). */
    public const META_SHIPPED_EMAILED = Names::ORDER_META['shipped_emailed'];

    public const MAX_DOC_BYTES = 2097152;
    public const ALLOWED_DOC_TYPES = ['label', 'invoice'];
    public const ALLOWED_DOC_MIMES = ['application/pdf', 'image/gif', 'image/png'];

    public const ERR_ALREADY_NOTED = 1001;

    /** @deprecated Dùng Names::asHook('ship_auto_create'). */
    public const ACTION_AUTO_CREATE = Names::AS_HOOKS['ship_auto_create'];

    public const BULK_ACTION_CREATE_API = 'lix_ship_create_api';

    /** @deprecated Dùng Names::asGroup(). */
    public const GROUP = Names::AS_GROUP_LEGACY;

    /** @deprecated Dùng Names::optionPrefix('ship_lock_'). */
    public const LOCK_PREFIX = Names::OPTION_PREFIXES['ship_lock_'];

    private const LOG_SOURCE = 'lix-shop';
    private const MAX_EVENTS = 50;

    public function __construct()
    {
        add_action('woocommerce_order_status_' . OrderStatuses::packing(), [$this, 'maybeQueueAutoCreate'], 20, 2);
        add_action(Names::asHook('ship_auto_create'), [$this, 'handleAutoCreate'], 10, 1);

        // Bulk action trên cả HPOS và legacy order list.
        add_filter('bulk_actions-woocommerce_page_wc-orders', [$this, 'addBulkActions']);
        add_filter('handle_bulk_actions-woocommerce_page_wc-orders', [$this, 'handleBulkActions'], 10, 3);
        add_filter('bulk_actions-edit-shop_order', [$this, 'addBulkActions']);
        add_filter('handle_bulk_actions-edit-shop_order', [$this, 'handleBulkActions'], 10, 3);
        add_action('admin_notices', [$this, 'renderBulkActionNotice']);
    }

    /**
     * Đọc danh sách vận đơn của đơn hàng.
     *
     * @return LixShipment[]
     */
    public static function getShipments(WC_Order $order): array
    {
        $raw = $order->get_meta(Names::orderMeta('shipments'));
        if (!is_array($raw)) {
            return [];
        }

        $list = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $list[] = Shipment::fromArray($item);
            }
        }

        return $list;
    }

    /**
     * Đọc danh sách vận đơn đang hiệu lực (chưa huỷ).
     *
     * @return LixShipment[]
     */
    public static function getActiveShipments(WC_Order $order): array
    {
        return array_values(array_filter(
            self::getShipments($order),
            static fn (Shipment $s): bool => !$s->isCancelled()
        ));
    }

    /**
     * Đọc danh sách mốc hành trình đã lưu trên đơn hàng.
     *
     * @return LixTrackingEvent[]
     */
    public static function getTrackingEvents(WC_Order $order): array
    {
        $raw = $order->get_meta(Names::orderMeta('tracking_events'));
        if (!is_array($raw)) {
            return [];
        }

        $events = [];
        foreach ($raw as $item) {
            if (is_array($item)) {
                $events[] = TrackingEvent::fromArray($item);
            }
        }

        return $events;
    }

    /**
     * Tạo vận đơn mới qua API của hãng vận chuyển.
     *
     * @param WC_Order                  $order
     * @param string                    $carrier_id
     * @param string                    $service_code
     * @param array<string, mixed>|null $override_dims_weight
     * @throws RuntimeException Khi đơn chưa thanh toán, trùng vận đơn, hãng chưa cấu hình hoặc API lỗi.
     */
    public static function createViaApi(
        WC_Order $order,
        string $carrier_id,
        string $service_code,
        ?array $override_dims_weight = null
    ): Shipment {
        if (!$order->is_paid()) {
            throw new RuntimeException(__('Chỉ có thể tạo vận đơn cho đơn hàng đã thanh toán.', 'laca'));
        }

        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier || !$carrier->isReady()) {
            throw new RuntimeException(__('Hãng vận chuyển chưa được bật hoặc chưa cấu hình đầy đủ.', 'laca'));
        }

        $order_id = $order->get_id();
        $lock_prefix = Names::optionPrefix('ship_lock_');
        if (!OrderLock::acquire($order_id, $lock_prefix)) {
            throw new RuntimeException(__('Đơn hàng đang được xử lý bởi yêu cầu khác, vui lòng thử lại.', 'laca'));
        }

        try {
            OrderLock::clearOrderCache($order_id);
            $fresh = wc_get_order($order_id);
            if (!$fresh instanceof WC_Order) {
                throw new RuntimeException(__('Không tìm thấy đơn hàng.', 'laca'));
            }

            if (!$fresh->is_paid()) {
                throw new RuntimeException(__('Chỉ có thể tạo vận đơn cho đơn hàng đã thanh toán.', 'laca'));
            }

            foreach (self::getActiveShipments($fresh) as $existing) {
                if (!$existing->manual && $existing->carrier === $carrier->id()) {
                    throw new RuntimeException(__('Đơn hàng đã có vận đơn hiệu lực từ hãng này.', 'laca'));
                }
            }

            $package = PackageBuilder::fromOrder($fresh, $override_dims_weight);

            try {
                $shipment = $carrier->createShipment($fresh, $package, $service_code);
            } catch (Throwable $e) {
                $fresh->add_order_note(sprintf(
                    /* translators: 1: tên hãng vận chuyển, 2: nội dung lỗi */
                    __('Tạo vận đơn %1$s thất bại: %2$s', 'laca'),
                    $carrier->label(),
                    $e->getMessage()
                ));
                throw new RuntimeException($e->getMessage(), self::ERR_ALREADY_NOTED, $e);
            }

            $shipments = self::getShipments($fresh);
            $shipments[] = $shipment;
            self::saveShipments($fresh, $shipments);

            if (!empty($shipment->documents)) {
                self::saveDocuments($fresh, $shipment->tracking_no, $shipment->documents);
            }

            $fresh->add_order_note(sprintf(
                /* translators: 1: tên hãng vận chuyển, 2: mã vận đơn, 3: cước vận chuyển */
                __('Đã tạo vận đơn %1$s %2$s (phí %3$s).', 'laca'),
                $carrier->label(),
                $shipment->tracking_no,
                self::formatAmount($shipment->cost, (string) $fresh->get_currency())
            ));

            self::transitionOrderToShipped($fresh);

            return $shipment;
        } finally {
            OrderLock::release($order_id, $lock_prefix);
        }
    }

    /**
     * Nhập mã vận đơn thủ công cho mọi hãng trong danh bạ.
     *
     * @throws RuntimeException Khi hãng hoặc mã vận đơn không hợp lệ.
     */
    public static function addManual(WC_Order $order, string $carrier_id, string $tracking_no): Shipment
    {
        if (!$order->is_paid()) {
            throw new RuntimeException(__('Chỉ có thể tạo vận đơn cho đơn hàng đã thanh toán.', 'laca'));
        }

        $carrier_id = sanitize_key($carrier_id);
        $allowed = CarrierRegistry::manualCarriers();
        if (!isset($allowed[$carrier_id])) {
            throw new RuntimeException(__('Hãng vận chuyển không hợp lệ.', 'laca'));
        }

        $tracking_no = trim(sanitize_text_field($tracking_no));
        if (!preg_match('/^[A-Za-z0-9-]{4,40}$/', $tracking_no)) {
            throw new RuntimeException(__('Mã vận đơn chỉ gồm chữ, số và dấu gạch ngang (4–40 ký tự).', 'laca'));
        }

        $order_id = $order->get_id();
        $lock_prefix = Names::optionPrefix('ship_lock_');
        if (!OrderLock::acquire($order_id, $lock_prefix)) {
            throw new RuntimeException(__('Đơn hàng đang được xử lý bởi yêu cầu khác, vui lòng thử lại.', 'laca'));
        }

        try {
            OrderLock::clearOrderCache($order_id);
            $fresh = wc_get_order($order_id);
            if (!$fresh instanceof WC_Order) {
                throw new RuntimeException(__('Không tìm thấy đơn hàng.', 'laca'));
            }

            if (!$fresh->is_paid()) {
                throw new RuntimeException(__('Chỉ có thể tạo vận đơn cho đơn hàng đã thanh toán.', 'laca'));
            }

            $normalized_no = strtolower($tracking_no);
            foreach (self::getActiveShipments($fresh) as $existing) {
                if (strtolower($existing->tracking_no) === $normalized_no) {
                    throw new RuntimeException(__('Mã vận đơn này đã có trên đơn hàng.', 'laca'));
                }
            }

            $shipment = new Shipment(
                $carrier_id,
                $tracking_no,
                '',
                0,
                null,
                time(),
                true,
                [],
                null
            );

            $shipments = self::getShipments($fresh);
            $shipments[] = $shipment;
            self::saveShipments($fresh, $shipments);

            if (!empty($shipment->documents)) {
                self::saveDocuments($fresh, $shipment->tracking_no, $shipment->documents);
            }

            $fresh->add_order_note(sprintf(
                /* translators: 1: tên hãng vận chuyển, 2: mã vận đơn */
                __('Đã nhập mã vận đơn %1$s: %2$s.', 'laca'),
                CarrierRegistry::label($carrier_id),
                $tracking_no
            ));

            self::transitionOrderToShipped($fresh);

            return $shipment;
        } finally {
            OrderLock::release($order_id, $lock_prefix);
        }
    }

    /**
     * Huỷ vận đơn tại vị trí `$index` trong `_lix_shipments`.
     *
     * Nếu vận đơn là API thì gọi `cancel()` phía hãng trước; nếu không còn vận đơn
     * hiệu lực nào và đơn đang `lix-shipped` thì chuyển đơn về `lix-packing`.
     *
     * @throws RuntimeException Khi không tìm thấy vận đơn hoặc API hãng từ chối huỷ.
     */
    public static function cancel(WC_Order $order, int $index): bool
    {
        $order_id = $order->get_id();
        $lock_prefix = Names::optionPrefix('ship_lock_');
        if (!OrderLock::acquire($order_id, $lock_prefix)) {
            throw new RuntimeException(__('Đơn hàng đang được xử lý bởi yêu cầu khác, vui lòng thử lại.', 'laca'));
        }

        try {
            OrderLock::clearOrderCache($order_id);
            $fresh = wc_get_order($order_id);
            if (!$fresh instanceof WC_Order) {
                throw new RuntimeException(__('Không tìm thấy đơn hàng.', 'laca'));
            }

            $shipments = self::getShipments($fresh);
            if (!isset($shipments[$index])) {
                throw new RuntimeException(__('Không tìm thấy vận đơn cần huỷ.', 'laca'));
            }

            $target = $shipments[$index];
            if ($target->isCancelled()) {
                throw new RuntimeException(__('Vận đơn này đã được huỷ trước đó.', 'laca'));
            }

            $cancel_note = '';
            if (!$target->manual) {
                $carrier = CarrierRegistry::getApiCarrier($target->carrier);
                if ($carrier instanceof Carrier) {
                    $carrier->cancel($target);
                    if (method_exists($carrier, 'cancelNote')) {
                        $cancel_note = trim((string) $carrier->cancelNote($target));
                    }
                }
            }

            $target->cancelled_at = time();
            $shipments[$index] = $target;
            self::saveShipments($fresh, $shipments);

            if ($cancel_note !== '') {
                $fresh->add_order_note($cancel_note);
            } else {
                $fresh->add_order_note(sprintf(
                    /* translators: 1: tên hãng vận chuyển, 2: mã vận đơn */
                    __('Đã huỷ vận đơn %1$s %2$s.', 'laca'),
                    CarrierRegistry::label($target->carrier),
                    $target->tracking_no
                ));
            }

            if (empty(self::getActiveShipments($fresh)) && $fresh->has_status(OrderStatuses::shipped())) {
                $fresh->update_status(
                    OrderStatuses::packing(),
                    __('Không còn vận đơn hiệu lực, chuyển đơn về Đang đóng gói.', 'laca')
                );
            }

            return true;
        } finally {
            OrderLock::release($order_id, $lock_prefix);
        }
    }

    /**
     * Gộp mốc hành trình mới (bỏ trùng theo tracking_no + raw_status + occurred_at),
     * lưu tối đa 50 mốc gần nhất và tự động cập nhật trạng thái đơn.
     *
     * @param WC_Order           $order
     * @param LixTrackingEvent[] $events
     */
    public static function applyEvents(WC_Order $order, array $events): void
    {
        $existing = self::getTrackingEvents($order);
        $tracking_status_key = Names::orderMeta('tracking_status');
        $prev_status = sanitize_key((string) $order->get_meta($tracking_status_key));

        $indexed = [];
        $seq = 0;

        foreach (array_merge($existing, $events) as $event) {
            if (!$event instanceof TrackingEvent) {
                continue;
            }
            $key = $event->tracking_no . '|' . $event->raw_status . '|' . $event->occurred_at;
            if (!isset($indexed[$key])) {
                $indexed[$key] = [
                    'seq'   => $seq++,
                    'event' => $event,
                ];
            }
        }

        usort(
            $indexed,
            static function (array $a, array $b): int {
                $cmp = $a['event']->occurred_at <=> $b['event']->occurred_at;
                return $cmp !== 0 ? $cmp : ($a['seq'] <=> $b['seq']);
            }
        );

        $merged = array_map(static fn (array $row): TrackingEvent => $row['event'], $indexed);
        if (count($merged) > self::MAX_EVENTS) {
            $merged = array_slice($merged, -self::MAX_EVENTS);
        }

        $latest = !empty($merged) ? end($merged) : null;
        $new_status = $latest instanceof TrackingEvent ? $latest->status : $prev_status;

        $order->update_meta_data(
            Names::orderMeta('tracking_events'),
            array_map(static fn (TrackingEvent $e): array => $e->toArray(), $merged)
        );
        if ($new_status !== '') {
            $order->update_meta_data($tracking_status_key, $new_status);
        }
        $order->update_meta_data(Names::orderMeta('tracking_checked_at'), time());
        $order->save();

        // Không hạ cấp hoặc đổi trạng thái đơn đã kết thúc.
        if ($order->has_status(['completed', 'cancelled', 'refunded'])) {
            return;
        }

        if ($new_status === TrackingEvent::STATUS_DELIVERED && $prev_status !== TrackingEvent::STATUS_DELIVERED) {
            $order->update_status(
                'completed',
                __('Đơn hàng đã giao thành công (cập nhật tự động từ hãng vận chuyển).', 'laca')
            );
            return;
        }

        if ($new_status === TrackingEvent::STATUS_EXCEPTION && $prev_status !== TrackingEvent::STATUS_EXCEPTION && $latest instanceof TrackingEvent) {
            $desc = $latest->description !== '' ? $latest->description : $latest->raw_status;
            $order->add_order_note(sprintf(
                /* translators: 1: mã vận đơn, 2: chi tiết sự cố tạm thời */
                __('Sự cố vận chuyển tạm thời (%1$s): %2$s.', 'laca'),
                $latest->tracking_no,
                $desc
            ));
            return;
        }

        $is_problem = in_array(
            $new_status,
            [TrackingEvent::STATUS_FAILED, TrackingEvent::STATUS_RETURNED],
            true
        );

        if ($is_problem && $prev_status !== $new_status && $latest instanceof TrackingEvent) {
            $tracking_no = $latest->tracking_no;
            $desc = $latest->description !== '' ? $latest->description : $latest->raw_status;

            $order->add_order_note(sprintf(
                /* translators: 1: mã vận đơn, 2: trạng thái giao hàng */
                __('Cảnh báo vận chuyển (%1$s): %2$s.', 'laca'),
                $tracking_no,
                $desc
            ));

            $order_number = $order->get_order_number();
            self::notifyAdminInSiteLocale(
                static function () use ($order_number, $new_status): string {
                    if ($new_status === TrackingEvent::STATUS_RETURNED) {
                        return sprintf(
                            /* translators: %s: số đơn hàng */
                            __('Đơn #%s: kiện hàng đã hoàn về', 'laca'),
                            $order_number
                        );
                    }

                    return sprintf(
                        /* translators: %s: số đơn hàng */
                        __('Đơn #%s: giao hàng thất bại / đang hoàn', 'laca'),
                        $order_number
                    );
                },
                static function () use ($order_number, $tracking_no, $desc): string {
                    return sprintf(
                        /* translators: 1: số đơn hàng, 2: mã vận đơn, 3: chi tiết trạng thái */
                        __('Đơn #%1$s (mã vận đơn %2$s) ghi nhận sự cố giao hàng: %3$s. Vui lòng kiểm tra và liên hệ khách hàng.', 'laca'),
                        $order_number,
                        $tracking_no,
                        $desc
                    );
                },
                $order
            );
        }
    }

    /**
     * Khi đơn chuyển sang `lix-packing`, xếp Action Scheduler tạo vận đơn nếu admin bật tự động
     * và đơn sử dụng hãng vận chuyển API đang sẵn sàng.
     *
     * @param int           $order_id
     * @param WC_Order|null $order
     */
    public function maybeQueueAutoCreate($order_id, $order = null): void
    {
        if (ShopSettings::get('ship_auto_create_on_packing', 'no') !== 'yes') {
            return;
        }

        if (!$order instanceof WC_Order) {
            $order = wc_get_order((int) $order_id);
        }
        if (!$order instanceof WC_Order || !$order->is_paid()) {
            return;
        }

        if (!self::orderApiCarrier($order) instanceof Carrier) {
            return;
        }

        self::queueAutoCreate($order->get_id());
    }

    /**
     * Xếp 1 tác vụ Action Scheduler `lix_ship_auto_create` cho đơn hàng (chống xếp trùng).
     */
    public static function queueAutoCreate(int $order_id): bool
    {
        if ($order_id <= 0 || !function_exists('as_schedule_single_action')) {
            return false;
        }

        $args = ['order_id' => $order_id];
        $hook = Names::asHook('ship_auto_create');
        $group = Names::asGroup();
        if (function_exists('as_next_scheduled_action') && as_next_scheduled_action($hook, $args, $group)) {
            return true;
        }

        return (bool) as_schedule_single_action(time(), $hook, $args, $group);
    }

    /**
     * Handler Action Scheduler tạo vận đơn API nền cho 1 đơn hàng theo hãng đã chọn ở checkout.
     *
     * @param int $order_id
     */
    public function handleAutoCreate($order_id): void
    {
        $order = wc_get_order((int) $order_id);
        if (!$order instanceof WC_Order) {
            return;
        }

        $choice = self::extractShippingChoice($order);
        $carrier_id = $choice['carrier'];
        $service_code = $choice['service'];
        $carrier = $carrier_id !== '' ? CarrierRegistry::getApiCarrier($carrier_id) : null;

        try {
            if (!$order->is_paid()) {
                throw new RuntimeException(__('Chỉ có thể tạo vận đơn cho đơn hàng đã thanh toán.', 'laca'));
            }

            if (!$carrier instanceof Carrier || !$carrier->isReady()) {
                throw new RuntimeException(__('Đơn hàng không có hãng vận chuyển API hợp lệ hoặc hãng chưa cấu hình đầy đủ.', 'laca'));
            }

            if ($service_code === '') {
                $rates = $carrier->quote(PackageBuilder::fromOrder($order));
                if (!empty($rates)) {
                    usort($rates, static fn (Rate $a, Rate $b): int => $a->cost <=> $b->cost);
                    $service_code = $rates[0]->service_code;
                }
            }

            if ($service_code === '') {
                throw new RuntimeException(sprintf(
                    /* translators: %s: tên hãng vận chuyển */
                    __('Không xác định được gói dịch vụ %s cho đơn hàng.', 'laca'),
                    $carrier->label()
                ));
            }

            self::createViaApi($order, $carrier->id(), $service_code);
        } catch (Throwable $e) {
            $carrier_label = $carrier instanceof Carrier
                ? $carrier->label()
                : ($carrier_id !== '' ? CarrierRegistry::label($carrier_id) : __('vận chuyển', 'laca'));

            if ($e->getCode() !== self::ERR_ALREADY_NOTED) {
                $order->add_order_note(sprintf(
                    /* translators: 1: tên hãng vận chuyển, 2: nội dung lỗi tạo vận đơn tự động */
                    __('Tạo vận đơn %1$s tự động thất bại: %2$s', 'laca'),
                    $carrier_label,
                    $e->getMessage()
                ));
            }

            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    sprintf('Auto-create shipment (%s) failed for order #%d: %s', $carrier_id !== '' ? $carrier_id : 'unknown', $order->get_id(), $e->getMessage()),
                    ['source' => self::LOG_SOURCE]
                );
            }
        }
    }

    /**
     * Thêm bulk action "Tạo vận đơn theo phương thức giao hàng đã chọn" (HPOS + legacy).
     *
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addBulkActions(array $actions): array
    {
        $actions[self::BULK_ACTION_CREATE_API] = __('Tạo vận đơn theo phương thức giao hàng đã chọn', 'laca');

        return $actions;
    }

    /**
     * Xử lý bulk action tạo vận đơn: mỗi đơn có carrier API ready xếp 1 job AS, đơn khác bỏ qua.
     *
     * @param string   $redirect_to
     * @param string   $action
     * @param int[]    $order_ids
     */
    public function handleBulkActions(string $redirect_to, string $action, array $order_ids): string
    {
        if ($action !== self::BULK_ACTION_CREATE_API) {
            return $redirect_to;
        }

        $queued = 0;
        $skipped = 0;
        foreach ($order_ids as $raw_id) {
            $oid = absint($raw_id);
            $order = $oid > 0 ? wc_get_order($oid) : false;
            if (!$order instanceof WC_Order || !self::orderApiCarrier($order) instanceof Carrier) {
                $skipped++;
                continue;
            }

            if (self::queueAutoCreate($oid)) {
                $queued++;
            } else {
                $skipped++;
            }
        }

        return add_query_arg(
            [
                'lix_ship_queued'  => $queued,
                'lix_ship_skipped' => $skipped,
            ],
            $redirect_to
        );
    }

    /**
     * Thông báo admin số đơn vừa xếp vào hàng đợi tạo vận đơn và số đơn bỏ qua.
     */
    public function renderBulkActionNotice(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Chỉ đọc tham số hiển thị thông báo sau redirect bulk action của WP/WC.
        if (!isset($_GET['lix_ship_queued']) && !isset($_GET['lix_ship_skipped'])) {
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $queued = isset($_GET['lix_ship_queued']) ? absint(wp_unslash($_GET['lix_ship_queued'])) : 0;
        $skipped = isset($_GET['lix_ship_skipped']) ? absint(wp_unslash($_GET['lix_ship_skipped'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($queued <= 0 && $skipped <= 0) {
            return;
        }

        if ($skipped > 0) {
            $message = sprintf(
                /* translators: 1: số đơn đã xếp hàng đợi, 2: số đơn bị bỏ qua do không có hãng vận chuyển API */
                __('Đã xếp %1$d đơn vào hàng đợi tạo vận đơn (bỏ qua %2$d đơn không có hãng vận chuyển API hợp lệ).', 'laca'),
                $queued,
                $skipped
            );
        } else {
            $message = sprintf(
                /* translators: %d: số đơn hàng đã xếp hàng đợi */
                _n(
                    'Đã xếp %d đơn vào hàng đợi tạo vận đơn.',
                    'Đã xếp %d đơn vào hàng đợi tạo vận đơn.',
                    $queued,
                    'laca'
                ),
                $queued
            );
        }

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    /**
     * Lưu chứng từ vận đơn (nhãn PDF, hoá đơn thương mại) vào meta `_lix_ship_docs` của đơn hàng.
     * KHÔNG lưu file ra `uploads/` và KHÔNG đưa base64 vào `_lix_shipments`.
     * Tài liệu vượt 2 MB sau khi giải mã sẽ bị bỏ qua kèm log warning và ghi chú đơn hàng.
     *
     * @param WC_Order                                                          $order
     * @param string                                                            $tracking_no
     * @param array<int, array{type: string, mime: string, content_base64: string}> $documents
     */
    public static function saveDocuments(WC_Order $order, string $tracking_no, array $documents): void
    {
        $tracking_no = trim($tracking_no);
        if ($tracking_no === '' || empty($documents)) {
            return;
        }

        $docs_key = Names::orderMeta('ship_docs');
        $all = $order->get_meta($docs_key);
        if (!is_array($all)) {
            $all = [];
        }

        $changed = false;

        foreach ($documents as $doc) {
            if (!is_array($doc)) {
                continue;
            }

            $type = sanitize_key((string) ($doc['type'] ?? ''));
            $mime = strtolower(trim((string) ($doc['mime'] ?? '')));
            $raw_b64 = is_string($doc['content_base64'] ?? null) ? trim($doc['content_base64']) : '';

            if (
                !in_array($type, self::ALLOWED_DOC_TYPES, true)
                || !in_array($mime, self::ALLOWED_DOC_MIMES, true)
                || $raw_b64 === ''
            ) {
                continue;
            }

            $clean_b64 = (string) preg_replace('/\s+/', '', $raw_b64);
            $decoded = base64_decode($clean_b64, true);
            if ($decoded === false || $decoded === '') {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(
                        sprintf('Invalid base64 document (%s) skipped for order #%d (%s).', $type, $order->get_id(), $tracking_no),
                        ['source' => self::LOG_SOURCE]
                    );
                }
                continue;
            }

            $size = strlen($decoded);
            if ($size > self::MAX_DOC_BYTES) {
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->warning(
                        sprintf(
                            'Shipment document (%s) for order #%d (%s) exceeded 2 MB limit (%d bytes); skipped.',
                            $type,
                            $order->get_id(),
                            $tracking_no,
                            $size
                        ),
                        ['source' => self::LOG_SOURCE]
                    );
                }
                $order->add_order_note(sprintf(
                    /* translators: 1: loại chứng từ (label/invoice), 2: mã vận đơn */
                    __('Bỏ qua chứng từ %1$s của vận đơn %2$s do vượt quá giới hạn 2 MB.', 'laca'),
                    $type,
                    $tracking_no
                ));
                continue;
            }

            if (!isset($all[$tracking_no]) || !is_array($all[$tracking_no])) {
                $all[$tracking_no] = [];
            }

            $all[$tracking_no][$type] = [
                'mime'       => $mime,
                'content'    => $clean_b64,
                'created_at' => time(),
            ];
            $changed = true;
        }

        if ($changed) {
            $order->update_meta_data($docs_key, $all);
            $order->save();
        }
    }

    /**
     * Đọc 1 chứng từ đã lưu của vận đơn từ meta chứng từ đơn hàng.
     *
     * @return array{mime: string, content: string, created_at: int}|null
     */
    public static function getDocument(WC_Order $order, string $tracking_no, string $type): ?array
    {
        $tracking_no = trim($tracking_no);
        $type = sanitize_key($type);
        if ($tracking_no === '' || !in_array($type, self::ALLOWED_DOC_TYPES, true)) {
            return null;
        }

        $all = $order->get_meta(Names::orderMeta('ship_docs'));
        if (!is_array($all) || !isset($all[$tracking_no][$type]) || !is_array($all[$tracking_no][$type])) {
            return null;
        }

        $doc = $all[$tracking_no][$type];
        $mime = strtolower(trim((string) ($doc['mime'] ?? '')));
        $content = is_string($doc['content'] ?? null) ? trim($doc['content']) : '';
        if (!in_array($mime, self::ALLOWED_DOC_MIMES, true) || $content === '') {
            return null;
        }

        return [
            'mime'       => $mime,
            'content'    => $content,
            'created_at' => (int) ($doc['created_at'] ?? 0),
        ];
    }

    /**
     * Lưu mảng vận đơn và đồng bộ meta phụ `_lix_tracking_numbers` (`|code1|code2|`).
     *
     * @param WC_Order      $order
     * @param LixShipment[] $shipments
     */
    private static function saveShipments(WC_Order $order, array $shipments): void
    {
        $order->update_meta_data(
            Names::orderMeta('shipments'),
            array_map(static fn (Shipment $s): array => $s->toArray(), $shipments)
        );

        $active_codes = [];
        $poll_carriers = [];
        foreach ($shipments as $s) {
            if (!$s->isCancelled() && $s->tracking_no !== '') {
                $active_codes[] = $s->tracking_no;
                if (!$s->manual && $s->carrier !== '') {
                    $poll_carriers[] = sanitize_key($s->carrier);
                }
            }
        }
        $active_codes = array_values(array_unique($active_codes));
        $poll_carriers = array_values(array_unique(array_filter($poll_carriers)));

        $order->update_meta_data(
            Names::orderMeta('tracking_numbers'),
            !empty($active_codes) ? '|' . implode('|', $active_codes) . '|' : ''
        );
        $order->update_meta_data(
            Names::orderMeta('poll_carriers'),
            !empty($poll_carriers) ? '|' . implode('|', $poll_carriers) . '|' : ''
        );

        $order->save();
    }

    /**
     * Chuyển đơn sang `shipped` (hoặc gửi email trực tiếp nếu đơn đã ở trạng thái đã giao vận chuyển).
     */
    private static function transitionOrderToShipped(WC_Order $order): void
    {
        // Đảm bảo WC_Emails đã khởi tạo và lắng nghe action `woocommerce_order_status_{shipped}_notification`.
        if (function_exists('WC')) {
            WC()->mailer();
        }

        $shipped_slug = OrderStatuses::shipped();
        if ($order->has_status($shipped_slug)) {
            self::triggerShippedEmail($order);
            return;
        }

        $order->update_status($shipped_slug, '');
    }

    /**
     * Kích hoạt email "Đơn hàng đã được gửi đi" trực tiếp (khi thêm vận đơn mới cho đơn đã giao vận chuyển).
     */
    public static function triggerShippedEmail(WC_Order $order): void
    {
        if (!function_exists('WC')) {
            return;
        }

        $mailer = WC()->mailer();
        $email_key = Names::emailKey();
        if (!$mailer || empty($mailer->emails[$email_key])) {
            return;
        }

        $email = $mailer->emails[$email_key];
        if (method_exists($email, 'trigger')) {
            OrderLocale::prime($order);
            $email->trigger($order->get_id(), $order);
        }
    }

    /**
     * Trích xuất hãng vận chuyển và mã dịch vụ từ shipping item của đơn.
     *
     * @return array{carrier: string, service: string}
     */
    public static function extractShippingChoice(WC_Order $order): array
    {
        $carrier_meta = Names::itemMeta('carrier');
        $service_meta = Names::itemMeta('service');
        $ghn_method = Names::method('ghn');
        $vtp_method = Names::method('viettelpost');
        $dhl_method = Names::method('dhl');
        $ups_method = Names::method('ups');

        foreach ($order->get_shipping_methods() as $shipping_item) {
            $carrier = sanitize_key((string) $shipping_item->get_meta($carrier_meta));
            $service = sanitize_text_field((string) $shipping_item->get_meta($service_meta));

            if ($carrier === '') {
                $method_id = sanitize_key((string) $shipping_item->get_method_id());
                if ($method_id === $ghn_method) {
                    $carrier = 'ghn';
                } elseif ($method_id === $vtp_method) {
                    $carrier = 'viettelpost';
                } elseif ($method_id === $dhl_method) {
                    $carrier = 'dhl';
                } elseif ($method_id === $ups_method) {
                    $carrier = 'ups';
                }
            }

            if ($carrier !== '') {
                return [
                    'carrier' => $carrier,
                    'service' => $service,
                ];
            }
        }

        return [
            'carrier' => '',
            'service' => '',
        ];
    }

    /**
     * Trả về carrier API đang sẵn sàng ứng với phương thức vận chuyển của đơn hàng (null nếu không có).
     */
    public static function orderApiCarrier(WC_Order $order): ?Carrier
    {
        $choice = self::extractShippingChoice($order);
        if ($choice['carrier'] === '') {
            return null;
        }

        $carrier = CarrierRegistry::getApiCarrier($choice['carrier']);

        return ($carrier instanceof Carrier && $carrier->isReady()) ? $carrier : null;
    }

    /**
     * Chuyển sang locale site để gửi email cảnh báo cho admin (WC New Order recipient fallback admin_email).
     *
     * @param callable(): string $subject_fn
     * @param callable(): string $body_fn
     */
    private static function notifyAdminInSiteLocale(callable $subject_fn, callable $body_fn, WC_Order $order): void
    {
        $site_locale = get_locale();
        $switched = $site_locale !== '' && $site_locale !== determine_locale() && switch_to_locale($site_locale);

        try {
            $subject = $subject_fn();
            $body = $body_fn();

            $recipient = '';
            $mailer = function_exists('WC') ? WC()->mailer() : null;
            if ($mailer && isset($mailer->emails['WC_Email_New_Order']) && method_exists($mailer->emails['WC_Email_New_Order'], 'get_recipient')) {
                $recipient = trim((string) $mailer->emails['WC_Email_New_Order']->get_recipient());
            }
            if ($recipient === '') {
                $recipient = (string) get_option('admin_email');
            }
            if ($recipient === '') {
                return;
            }

            $body .= "\n\n" . sprintf(
                /* translators: %s: liên kết quản trị đơn hàng */
                __('Xem đơn hàng: %s', 'laca'),
                esc_url_raw($order->get_edit_order_url())
            );

            wp_mail($recipient, $subject, $body);
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    private static function formatAmount(int $amount, string $currency): string
    {
        return html_entity_decode(
            wp_strip_all_tags(wc_price($amount, ['currency' => $currency])),
            ENT_QUOTES,
            'UTF-8'
        );
    }
}
