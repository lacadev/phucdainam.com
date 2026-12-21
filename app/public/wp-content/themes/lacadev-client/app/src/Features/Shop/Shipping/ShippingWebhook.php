<?php

/**
 * Webhook vận chuyển đa hãng + tác vụ poll hành trình dự phòng (Action Scheduler).
 *
 * - Endpoint: `POST /wp-json/lix/v1/webhook/{carrier}` (chỉ khớp các hãng trong
 *   `LixCarrierRegistry::apiCarriers()`, whitelist qua `laca_rest_public_routes`).
 * - Xác thực qua `$carrier->authorizeWebhook($request)` (chặn khi carrier không tồn tại hoặc chưa ready).
 * - Phân tích sự kiện qua `$carrier->eventsFromWebhook($raw)`, kiểm tra khớp `reference` (nếu hãng gửi),
 *   khoá đơn bằng `LixOrderLock` rồi cập nhật qua `LixShipmentService::applyEvents()`.
 * - Poll dự phòng `lix_ship_poll` mỗi 6 giờ (group `lix-shop`) chỉ chạy cho các hãng
 *   `isReady() && supportsPolling()`, chia đều tổng giới hạn `lix_ship_poll_batch_limit` (mặc định 50).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

use App\Features\Shop\Order\OrderStatuses;
use App\Features\Shop\Payment\BankTransfer;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Shipment;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\OrderLock;
use Throwable;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

class ShippingWebhook
{
    /** @deprecated Dùng Names::restNamespace(). */
    public const REST_NAMESPACE = Names::REST_NS_LEGACY;

    /** @deprecated Dùng Names::asHook('ship_poll'). */
    public const ACTION_POLL = Names::AS_HOOKS['ship_poll'];

    /** @deprecated Dùng Names::asGroup(). */
    public const GROUP = Names::AS_GROUP_LEGACY;

    private const LOG_SOURCE = 'lix-shop';
    private const POLL_INTERVAL_SEC = 6 * HOUR_IN_SECONDS;
    private const POLL_STALE_SEC = 12 * HOUR_IN_SECONDS;
    private const POLL_MAX_AGE_DAYS = 30;
    private const POLL_BATCH_LIMIT = 50;

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_filter('laca_rest_public_routes', [$this, 'allowPublicRoutes']);
        add_action('admin_init', [$this, 'schedulePoll'], 20);
        add_action(Names::asHook('ship_poll'), [$this, 'handlePoll']);
    }

    /**
     * Whitelist route webhook `/{namespace}/webhook/{id}` chỉ cho carrier API có `supportsWebhook() === true`.
     *
     * @param string[] $routes
     * @return string[]
     */
    public function allowPublicRoutes(array $routes): array
    {
        $carrier_ids = array_keys($this->webhookCarriers());
        foreach (Names::restNamespaces() as $ns) {
            foreach ($carrier_ids as $carrier_id) {
                $routes[] = '/' . $ns . '/webhook/' . $carrier_id;
            }
        }

        return $routes;
    }

    /**
     * Đăng ký REST endpoint `POST /{namespace}/webhook/(?P<carrier>...)` chỉ khớp
     * các hãng vận chuyển API hỗ trợ webhook (tránh trùng route `/webhook/sepay` và bỏ qua hãng chỉ poll như DHL).
     */
    public function registerRoute(): void
    {
        $carrier_ids = array_keys($this->webhookCarriers());
        if (empty($carrier_ids)) {
            return;
        }

        $pattern = implode('|', array_map(static fn (string $id): string => preg_quote($id, '/'), $carrier_ids));

        foreach (Names::restNamespaces() as $ns) {
            register_rest_route(
                $ns,
                '/webhook/(?P<carrier>' . $pattern . ')',
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'handleWebhook'],
                    'permission_callback' => [$this, 'authorize'],
                ]
            );
        }
    }

    /**
     * Xác thực request webhook qua carrier tương ứng (401 nếu không tồn tại, không hỗ trợ webhook, chưa ready hoặc sai secret).
     *
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function authorize(WP_REST_Request $request)
    {
        $carrier_id = sanitize_key((string) $request->get_param('carrier'));
        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier || !$carrier->supportsWebhook() || !$carrier->isReady()) {
            $this->logWarning(sprintf('Shipping webhook rejected: carrier "%s" not found or not ready.', $carrier_id));
            return new WP_Error(
                'lix_ship_webhook_unsupported',
                __('Hãng vận chuyển không được hỗ trợ hoặc chưa cấu hình webhook.', 'laca'),
                ['status' => 401]
            );
        }

        if (!$carrier->authorizeWebhook($request)) {
            $this->logWarning(sprintf('Shipping webhook (%s) rejected: invalid or missing token.', $carrier_id));
            return new WP_Error(
                'lix_ship_webhook_unauthorized',
                __('Xác thực webhook vận chuyển không hợp lệ.', 'laca'),
                ['status' => 401]
            );
        }

        return true;
    }

    /**
     * Xử lý callback webhook vận chuyển: giải mã sự kiện từ carrier, đối chiếu mã đơn và cập nhật hành trình.
     */
    public function handleWebhook(WP_REST_Request $request): WP_REST_Response
    {
        $carrier_id = sanitize_key((string) $request->get_param('carrier'));
        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier) {
            return new WP_REST_Response(['success' => false], 500);
        }

        $raw = $request->get_json_params();
        if (!is_array($raw)) {
            $raw = $request->get_body_params();
        }
        if (!is_array($raw)) {
            $raw = [];
        }

        try {
            $parsed = $carrier->eventsFromWebhook($raw);
        } catch (Throwable $e) {
            $this->logError(sprintf('Shipping webhook (%s) parse/fetch failed: %s', $carrier_id, $e->getMessage()));
            return new WP_REST_Response(['success' => false], 500);
        }

        $code = sanitize_text_field((string) ($parsed['tracking_no'] ?? ''));
        $reference = isset($parsed['reference']) && is_string($parsed['reference']) && trim($parsed['reference']) !== ''
            ? sanitize_text_field($parsed['reference'])
            : null;
        $events = isset($parsed['events']) && is_array($parsed['events']) ? $parsed['events'] : [];

        if ($code === '') {
            $this->logWarning(sprintf('Shipping webhook (%s) ignored: missing tracking code.', $carrier_id));
            return new WP_REST_Response(['success' => true], 200);
        }

        $order = self::findOrderByTrackingCode($code);
        if (!$order instanceof WC_Order) {
            $this->logWarning(sprintf('Shipping webhook (%s): no order matched tracking code %s.', $carrier_id, $code));
            return new WP_REST_Response(['success' => true], 200);
        }

        if (!$this->orderHasActiveApiShipment($order, $carrier_id, $code)) {
            $this->logWarning(sprintf(
                'Shipping webhook (%s) ignored for order #%d: tracking code %s does not belong to an active API shipment of this carrier.',
                $carrier_id,
                $order->get_id(),
                $code
            ));
            return new WP_REST_Response(['success' => true], 200);
        }

        if ($reference !== null && class_exists(BankTransfer::class)) {
            $expected_ref = BankTransfer::reference($order);
            if ($expected_ref !== '' && strcasecmp($reference, $expected_ref) !== 0) {
                $this->logWarning(sprintf(
                    'Shipping webhook (%s) ignored for order #%d (%s): reference mismatch (got=%s, expected=%s).',
                    $carrier_id,
                    $order->get_id(),
                    $code,
                    $reference,
                    $expected_ref
                ));
                return new WP_REST_Response(['success' => true], 200);
            }
        }

        $order_id = $order->get_id();
        $ship_lock_prefix = Names::optionPrefix('ship_lock_');
        if (!OrderLock::acquire($order_id, $ship_lock_prefix)) {
            $this->logWarning(sprintf('Shipping webhook (%s): lock busy for order #%d.', $carrier_id, $order_id));
            return new WP_REST_Response(['success' => false], 503);
        }

        try {
            OrderLock::clearOrderCache($order_id);
            $fresh = wc_get_order($order_id);
            if (!$fresh instanceof WC_Order) {
                return new WP_REST_Response(['success' => true], 200);
            }

            if (!empty($events)) {
                ShipmentService::applyEvents($fresh, $events);
            }
        } catch (Throwable $e) {
            $this->logError(sprintf(
                'Shipping webhook (%s) applyEvents failed for order #%d (%s): %s',
                $carrier_id,
                $order_id,
                $code,
                $e->getMessage()
            ));
            return new WP_REST_Response(['success' => false], 500);
        } finally {
            OrderLock::release($order_id, $ship_lock_prefix);
        }

        return new WP_REST_Response(['success' => true], 200);
    }

    /**
     * Lên lịch Action Scheduler poll mỗi 6 giờ khi có ít nhất 1 hãng `isReady() && supportsPolling()`; gỡ khi không còn.
     */
    public function schedulePoll(): void
    {
        if (!function_exists('as_next_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }

        $poll_hook = Names::asHook('ship_poll');
        $as_group = Names::asGroup();

        $has_poller = !empty($this->pollableCarriers());
        if (!$has_poller) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($poll_hook, [], $as_group);
            }
            return;
        }

        if (!as_next_scheduled_action($poll_hook, [], $as_group)) {
            as_schedule_recurring_action(
                time() + HOUR_IN_SECONDS,
                self::POLL_INTERVAL_SEC,
                $poll_hook,
                [],
                $as_group
            );
        }
    }

    /**
     * Poll dự phòng cho các hãng hỗ trợ polling (`isReady() && supportsPolling()`).
     *
     * Chia ngân sách `lix_ship_poll_batch_limit` đều theo từng hãng còn lại (`ceil(remaining / carriers_left)`)
     * và dồn phần dư chưa dùng sang hãng kế tiếp để tổng số đơn mỗi lần chạy không vượt quá limit.
     */
    public function handlePoll(): void
    {
        $carriers = $this->pollableCarriers();
        if (empty($carriers)) {
            return;
        }

        $now = time();
        $stale_before = $now - self::POLL_STALE_SEC;
        $created_after = $now - (self::POLL_MAX_AGE_DAYS * DAY_IN_SECONDS);
        $remaining = max(1, absint(apply_filters('lix_ship_poll_batch_limit', self::POLL_BATCH_LIMIT)));
        $carrier_count = count($carriers);

        foreach ($carriers as $idx => $carrier) {
            if ($remaining <= 0) {
                break;
            }

            $carriers_left = $carrier_count - $idx;
            $quota = min($remaining, max(1, (int) ceil($remaining / $carriers_left)));
            $carrier_id = $carrier->id();

            $orders = wc_get_orders([
                'status'       => [OrderStatuses::wcShipped(), OrderStatuses::shipped()],
                'limit'        => $quota,
                'date_created' => '>' . $created_after,
                'meta_query'   => [
                    'relation' => 'AND',
                    [
                        'key'     => Names::orderMeta('poll_carriers'),
                        'value'   => '|' . $carrier_id . '|',
                        'compare' => 'LIKE',
                    ],
                    [
                        'relation' => 'OR',
                        [
                            'key'     => Names::orderMeta('tracking_checked_at'),
                            'compare' => 'NOT EXISTS',
                        ],
                        [
                            'key'     => Names::orderMeta('tracking_checked_at'),
                            'value'   => $stale_before,
                            'compare' => '<',
                            'type'    => 'NUMERIC',
                        ],
                    ],
                ],
            ]);

            if (!is_array($orders) || empty($orders)) {
                continue;
            }

            $remaining -= count($orders);

            foreach ($orders as $order) {
                if (!$order instanceof WC_Order) {
                    continue;
                }

                $api_shipments = array_filter(
                    ShipmentService::getActiveShipments($order),
                    static fn (Shipment $s): bool => !$s->manual && $s->carrier === $carrier_id && $s->tracking_no !== ''
                );

                if (empty($api_shipments)) {
                    $order->update_meta_data(Names::orderMeta('tracking_checked_at'), time());
                    $order->save();
                    continue;
                }

                $order_id = $order->get_id();
                $ship_lock_prefix = Names::optionPrefix('ship_lock_');
                if (!OrderLock::acquire($order_id, $ship_lock_prefix, 30, 1, 100000)) {
                    continue;
                }

                try {
                    OrderLock::clearOrderCache($order_id);
                    $fresh = wc_get_order($order_id);
                    if (!$fresh instanceof WC_Order) {
                        continue;
                    }

                    $all_events = [];
                    foreach ($api_shipments as $shipment) {
                        try {
                            $all_events = array_merge($all_events, $carrier->track($shipment->tracking_no));
                        } catch (Throwable $e) {
                            $this->logError(sprintf(
                                'Shipping poll (%s) failed for order #%d (%s): %s',
                                $carrier_id,
                                $order_id,
                                $shipment->tracking_no,
                                $e->getMessage()
                            ));
                        }
                    }

                    if (!empty($all_events)) {
                        ShipmentService::applyEvents($fresh, $all_events);
                    }
                } finally {
                    OrderLock::release($order_id, $ship_lock_prefix);
                }
            }
        }
    }

    /**
     * Tìm 1 đơn hàng khớp mã vận đơn qua meta phụ `_lix_tracking_numbers` (`|code1|code2|`).
     */
    public static function findOrderByTrackingCode(string $code): ?WC_Order
    {
        $orders = wc_get_orders([
            'limit'      => 1,
            'meta_query' => [
                [
                    'key'     => Names::orderMeta('tracking_numbers'),
                    'value'   => '|' . $code . '|',
                    'compare' => 'LIKE',
                ],
            ],
        ]);

        if (is_array($orders) && !empty($orders) && $orders[0] instanceof WC_Order) {
            return $orders[0];
        }

        return null;
    }

    /**
     * Kiểm tra mã vận đơn thuộc 1 vận đơn API đang hiệu lực của đúng hãng gửi webhook (so không phân biệt hoa thường).
     */
    private function orderHasActiveApiShipment(WC_Order $order, string $carrier_id, string $code): bool
    {
        $normalized = strtolower(trim($code));
        if ($normalized === '') {
            return false;
        }

        foreach (ShipmentService::getActiveShipments($order) as $shipment) {
            if (
                !$shipment->manual
                && $shipment->carrier === $carrier_id
                && strtolower(trim($shipment->tracking_no)) === $normalized
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Danh sách carrier API hỗ trợ nhận webhook đẩy trạng thái.
     *
     * @return array<string, LixCarrier>
     */
    private function webhookCarriers(): array
    {
        return array_filter(
            CarrierRegistry::apiCarriers(),
            static fn (Carrier $c): bool => $c->supportsWebhook()
        );
    }

    /**
     * Danh sách carrier API đang sẵn sàng và hỗ trợ polling.
     *
     * @return LixCarrier[]
     */
    private function pollableCarriers(): array
    {
        return array_values(array_filter(
            CarrierRegistry::apiCarriers(),
            static fn (Carrier $c): bool => $c->isReady() && $c->supportsPolling()
        ));
    }

    private function logWarning(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning($message, ['source' => self::LOG_SOURCE]);
        }
    }

    private function logError(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => self::LOG_SOURCE]);
        }
    }
}
