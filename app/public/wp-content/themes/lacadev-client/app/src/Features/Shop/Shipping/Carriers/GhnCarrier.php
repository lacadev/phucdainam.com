<?php

/**
 * Tích hợp API Giao Hàng Nhanh (GHN) theo interface `LixCarrier`.
 *
 * Đối chiếu tài liệu api.ghn.vn:
 * - Header: `Token` + `ShopId` (int) + `Content-Type: application/json`; kiểm cả HTTP 2xx lẫn `body.code == 200`.
 * - Báo giá (`quote`): `v2/shipping-order/available-services` → `v2/shipping-order/fee` (timeout 5s).
 * - Tạo vận đơn (`createShipment`): `v2/shipping-order/create` (`payment_type_id=1`, `cod_amount=0`,
 *   `client_order_code` = `LixBankTransfer::reference($order)` chống tạo trùng).
 * - In nhãn (`printUrl`): `v2/a5/gen-token` → `printA5?token=...` (sinh mỗi lần bấm, không lưu meta).
 * - Huỷ (`cancel`): `v2/switch-status/cancel` (`order_codes`).
 * - Hành trình (`track`): `v2/shipping-order/detail` (`order_code`) → map qua bảng hằng `STATUS_MAP`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Payment\BankTransfer;
use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\DTO\Shipment;
use App\Features\Shop\Shipping\DTO\TrackingEvent;
use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Shipping\ShippingWebhook;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;
use WC_Order;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class GhnCarrier implements Carrier
{
    /**
     * Bảng ánh xạ trạng thái GHN sang trạng thái chuẩn hoá của `LixTrackingEvent`.
     *
     * @var array<string, string>
     */
    public const STATUS_MAP = [
        'ready_to_pick'            => TrackingEvent::STATUS_CREATED,
        'picking'                  => TrackingEvent::STATUS_PICKED,
        'money_collect_picking'    => TrackingEvent::STATUS_PICKED,
        'picked'                   => TrackingEvent::STATUS_PICKED,
        'storing'                  => TrackingEvent::STATUS_PICKED,
        'sorting'                  => TrackingEvent::STATUS_IN_TRANSIT,
        'transporting'             => TrackingEvent::STATUS_IN_TRANSIT,
        'delivering'               => TrackingEvent::STATUS_IN_TRANSIT,
        'money_collect_delivering' => TrackingEvent::STATUS_IN_TRANSIT,
        'delivered'                => TrackingEvent::STATUS_DELIVERED,
        'delivery_fail'            => TrackingEvent::STATUS_FAILED,
        'waiting_to_return'        => TrackingEvent::STATUS_FAILED,
        'return'                   => TrackingEvent::STATUS_FAILED,
        'return_transporting'      => TrackingEvent::STATUS_FAILED,
        'return_sorting'           => TrackingEvent::STATUS_FAILED,
        'returning'                => TrackingEvent::STATUS_FAILED,
        'return_fail'              => TrackingEvent::STATUS_FAILED,
        'exception'                => TrackingEvent::STATUS_FAILED,
        'lost'                     => TrackingEvent::STATUS_FAILED,
        'damage'                   => TrackingEvent::STATUS_FAILED,
        'scrap'                    => TrackingEvent::STATUS_FAILED,
        'returned'                 => TrackingEvent::STATUS_RETURNED,
        'cancel'                   => TrackingEvent::STATUS_CANCELLED,
    ];

    public function id(): string
    {
        return 'ghn';
    }

    public function label(): string
    {
        return 'GHN';
    }

    public function isReady(): bool
    {
        return ShopSettings::isGhnReady();
    }

    public function supportsPolling(): bool
    {
        return true;
    }

    public function supportsWebhook(): bool
    {
        return true;
    }

    public function authorizeWebhook(WP_REST_Request $request): bool
    {
        $expected = ShopSettings::ghnWebhookSecret();
        $given = (string) $request->get_param('token');

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    /**
     * Payload webhook GHN không ký HMAC → chỉ đọc `OrderCode` rồi gọi ngược `track()`.
     *
     * @param array<string, mixed> $payload
     * @return array{tracking_no: string, reference: ?string, events: LixTrackingEvent[]}
     */
    public function eventsFromWebhook(array $payload): array
    {
        $code = sanitize_text_field((string) ($payload['OrderCode'] ?? ($payload['order_code'] ?? '')));
        if ($code === '') {
            return [
                'tracking_no' => '',
                'reference'   => null,
                'events'      => [],
            ];
        }

        // Chỉ gọi ngược API GHN khi mã vận đơn thực sự thuộc 1 đơn WooCommerce
        // (tránh lỗi 500 / gọi thừa cho đơn tạo ngoài WooCommerce).
        if (!ShippingWebhook::findOrderByTrackingCode($code) instanceof WC_Order) {
            return [
                'tracking_no' => $code,
                'reference'   => null,
                'events'      => [],
            ];
        }

        return [
            'tracking_no' => $code,
            'reference'   => null,
            'events'      => $this->track($code),
        ];
    }

    /**
     * Báo giá các dịch vụ GHN khả dụng cho gói hàng (timeout 5s).
     *
     * @return LixRate[]
     */
    public function quote(Package $package): array
    {
        if (!$this->isReady() || $package->is_international()) {
            return [];
        }

        $from_district = absint(ShopSettings::get('ship_sender_district_id', 0));
        $from_ward = trim((string) ShopSettings::get('ship_sender_ward_code', ''));
        $to_district = (int) ($package->to_district_id ?? 0);

        if ($package->to_ward_code === '' || (!GhnAddress::isNewMode() && ($from_district <= 0 || $to_district <= 0))) {
            return [];
        }

        $svc_payload = [
            'shop_id'       => ShopSettings::ghnShopId(),
            'from_district' => $from_district,
            'to_district'   => $to_district,
        ];

        $svc_res = $this->post('v2/shipping-order/available-services', $svc_payload, 5);
        if (!$svc_res['ok'] || empty($svc_res['data']) || !is_array($svc_res['data'])) {
            return [];
        }

        $rates = [];
        foreach ($svc_res['data'] as $svc) {
            if (!is_array($svc)) {
                continue;
            }
            $service_id = absint($svc['service_id'] ?? 0);
            $service_type_id = absint($svc['service_type_id'] ?? 0);
            if ($service_id <= 0 && $service_type_id <= 0) {
                continue;
            }

            $short_name = sanitize_text_field((string) ($svc['short_name'] ?? __('Tiêu chuẩn', 'laca')));

            $fee_payload = [
                'from_district_id' => $from_district,
                'from_ward_code'   => $from_ward,
                'to_district_id'   => $to_district,
                'to_ward_code'     => $package->to_ward_code,
                'weight'           => $package->weight_g,
                'length'           => $package->length_cm,
                'width'            => $package->width_cm,
                'height'           => $package->height_cm,
                'insurance_value'  => $package->declared_value,
            ];
            if ($service_id > 0) {
                $fee_payload['service_id'] = $service_id;
            }
            if ($service_type_id > 0) {
                $fee_payload['service_type_id'] = $service_type_id;
            }

            $fee_res = $this->post('v2/shipping-order/fee', $fee_payload, 5);
            if (!$fee_res['ok'] || !is_array($fee_res['data'])) {
                continue;
            }

            $total_fee = (int) round((float) ($fee_res['data']['total'] ?? 0));
            $code = $service_id > 0 ? (string) $service_id : ('type_' . $service_type_id);

            $rates[] = new Rate(
                $this->id(),
                $code,
                $short_name,
                $total_fee
            );
        }

        return $rates;
    }

    /**
     * Tạo vận đơn GHN (`payment_type_id=1`, `cod_amount=0`, `client_order_code` chống trùng).
     *
     * @throws RuntimeException
     */
    public function createShipment(WC_Order $order, Package $package, string $service_code): Shipment
    {
        if ($package->is_international()) {
            throw new RuntimeException(sprintf(
                /* translators: %s: tên hãng vận chuyển nội địa */
                __('%s chỉ hỗ trợ giao hàng trong nước.', 'laca'),
                $this->label()
            ));
        }

        if (!$this->isReady()) {
            throw new RuntimeException(__('GHN chưa được cấu hình đầy đủ (bật GHN, token, Shop ID và địa chỉ kho gửi).', 'laca'));
        }

        if ($package->to_ward_code === '' || (!GhnAddress::isNewMode() && ($package->to_district_id === null || $package->to_district_id <= 0))) {
            throw new RuntimeException(__('Đơn hàng thiếu mã Quận/Huyện hoặc Phường/Xã theo chuẩn GHN.', 'laca'));
        }

        $items = [];
        foreach ($package->items as $item) {
            $items[] = [
                'name'     => mb_substr((string) $item['name'], 0, 100),
                'quantity' => max(1, (int) $item['qty']),
                'weight'   => max(1, (int) $item['weight_g']),
            ];
        }

        $required_note = (string) ShopSettings::get('ship_required_note', 'KHONGCHOXEMHANG');
        if (!in_array($required_note, ['CHOTHUHANG', 'CHOXEMHANGKHONGTHU', 'KHONGCHOXEMHANG'], true)) {
            $required_note = 'KHONGCHOXEMHANG';
        }

        $client_order_code = class_exists(BankTransfer::class)
            ? BankTransfer::reference($order)
            : (Names::defaultOrderPrefix() . $order->get_order_number());

        $payload = [
            'payment_type_id'   => 1,
            'cod_amount'        => 0,
            'required_note'     => $required_note,
            'client_order_code' => $client_order_code,
            'from_name'         => sanitize_text_field((string) ShopSettings::get('ship_sender_name', get_bloginfo('name'))),
            'from_phone'        => sanitize_text_field((string) ShopSettings::get('ship_sender_phone', '')),
            'from_address'      => sanitize_text_field((string) ShopSettings::get('ship_sender_address', '')),
            'from_district_id'  => absint(ShopSettings::get('ship_sender_district_id', 0)),
            'from_ward_code'    => trim((string) ShopSettings::get('ship_sender_ward_code', '')),
            'to_name'           => $package->to_name,
            'to_phone'          => $package->to_phone,
            'to_address'        => $package->to_address,
            'to_district_id'    => (int) ($package->to_district_id ?? 0),
            'to_ward_code'      => $package->to_ward_code,
            'weight'            => $package->weight_g,
            'length'            => $package->length_cm,
            'width'             => $package->width_cm,
            'height'            => $package->height_cm,
            'insurance_value'   => $package->declared_value,
            'note'              => mb_substr(trim((string) $order->get_customer_note()), 0, 500),
            'items'             => $items,
        ];

        if (strpos($service_code, 'type_') === 0) {
            $payload['service_type_id'] = absint(substr($service_code, 5));
        } elseif (is_numeric($service_code) && (int) $service_code > 0) {
            $payload['service_id'] = (int) $service_code;
        } else {
            $payload['service_type_id'] = 2;
        }

        if (GhnAddress::isNewMode()) {
            $payload['is_new_to_address'] = true;
        }

        $res = $this->post('v2/shipping-order/create', $payload, 8);
        if (!$res['ok'] || !is_array($res['data']) || empty($res['data']['order_code'])) {
            $msg = $res['error'] !== '' ? $res['error'] : __('Không thể tạo vận đơn GHN.', 'laca');
            throw new RuntimeException(sprintf(
                /* translators: %s: thông báo lỗi từ GHN */
                __('Lỗi tạo vận đơn GHN: %s', 'laca'),
                $msg
            ));
        }

        $order_code = sanitize_text_field((string) $res['data']['order_code']);
        $total_fee = (int) round((float) ($res['data']['total_fee'] ?? 0));

        // Chỉ lưu các trường kỹ thuật không chứa dữ liệu cá nhân của khách.
        $safe_raw = [
            'expected_delivery_time' => sanitize_text_field((string) ($res['data']['expected_delivery_time'] ?? '')),
            'sort_code'              => sanitize_text_field((string) ($res['data']['sort_code'] ?? '')),
            'trans_type'             => sanitize_text_field((string) ($res['data']['trans_type'] ?? '')),
            'sandbox'                => ShopSettings::isGhnSandbox(),
        ];

        return new Shipment(
            $this->id(),
            $order_code,
            $service_code,
            $total_fee,
            null,
            time(),
            false,
            $safe_raw
        );
    }

    /**
     * Sinh URL in nhãn A5 mới từ GHN (token in hết hạn nên sinh mỗi lần bấm).
     *
     * @throws RuntimeException
     */
    public function printUrl(Shipment $shipment): string
    {
        if (!$this->isReady()) {
            throw new RuntimeException(__('GHN chưa được cấu hình đầy đủ.', 'laca'));
        }

        $res = $this->post('v2/a5/gen-token', ['order_codes' => [$shipment->tracking_no]], 8);
        $token = is_array($res['data']) ? trim((string) ($res['data']['token'] ?? '')) : '';

        if (!$res['ok'] || $token === '') {
            $msg = $res['error'] !== '' ? $res['error'] : __('Không lấy được mã in nhãn GHN.', 'laca');
            throw new RuntimeException($msg);
        }

        return add_query_arg('token', rawurlencode($token), ShopSettings::ghnPrintBaseUrl());
    }

    /**
     * Huỷ vận đơn trên GHN.
     *
     * @throws RuntimeException
     */
    public function cancel(Shipment $shipment): bool
    {
        if (!$this->isReady()) {
            throw new RuntimeException(__('GHN chưa được cấu hình đầy đủ.', 'laca'));
        }

        $res = $this->post('v2/switch-status/cancel', ['order_codes' => [$shipment->tracking_no]], 8);
        if (!$res['ok']) {
            $msg = $res['error'] !== '' ? $res['error'] : __('Không thể huỷ vận đơn trên GHN.', 'laca');
            throw new RuntimeException(sprintf(
                /* translators: %s: thông báo lỗi từ GHN */
                __('Lỗi huỷ vận đơn GHN: %s', 'laca'),
                $msg
            ));
        }

        // GHN trả mảng kết quả từng mã trong `data[]`; kiểm tra cờ `result` nếu có.
        if (is_array($res['data'])) {
            foreach ($res['data'] as $entry) {
                if (is_array($entry) && isset($entry['result']) && !$entry['result']) {
                    $msg = sanitize_text_field((string) ($entry['message'] ?? __('GHN từ chối huỷ vận đơn.', 'laca')));
                    throw new RuntimeException($msg);
                }
            }
        }

        return true;
    }

    /**
     * Lấy hành trình thực tế từ `v2/shipping-order/detail`.
     *
     * @return LixTrackingEvent[]
     * @throws RuntimeException
     */
    public function track(string $tracking_no): array
    {
        if (!$this->isReady()) {
            throw new RuntimeException(__('GHN chưa được cấu hình đầy đủ.', 'laca'));
        }

        $res = $this->post('v2/shipping-order/detail', ['order_code' => $tracking_no], 8);
        if (!$res['ok'] || !is_array($res['data'])) {
            $msg = $res['error'] !== '' ? $res['error'] : __('Không tra cứu được hành trình GHN.', 'laca');
            throw new RuntimeException($msg);
        }

        $data = $res['data'];
        $events = [];

        if (!empty($data['log']) && is_array($data['log'])) {
            foreach ($data['log'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $raw_status = strtolower(sanitize_text_field((string) ($entry['status'] ?? '')));
                if ($raw_status === '') {
                    continue;
                }
                $ts = !empty($entry['updated_date']) ? (int) strtotime((string) $entry['updated_date']) : time();
                $events[] = new TrackingEvent(
                    $tracking_no,
                    self::mapStatus($raw_status),
                    $ts > 0 ? $ts : time(),
                    self::describeStatus($raw_status),
                    $raw_status
                );
            }
        }

        $current_raw = strtolower(sanitize_text_field((string) ($data['status'] ?? '')));
        if ($current_raw !== '') {
            $has_current = false;
            foreach ($events as $ev) {
                if ($ev->raw_status === $current_raw) {
                    $has_current = true;
                    break;
                }
            }
            if (!$has_current) {
                $updated = !empty($data['updated_date']) ? (int) strtotime((string) $data['updated_date']) : time();
                $events[] = new TrackingEvent(
                    $tracking_no,
                    self::mapStatus($current_raw),
                    $updated > 0 ? $updated : time(),
                    self::describeStatus($current_raw),
                    $current_raw
                );
            }
        }

        return $events;
    }

    public function trackingUrl(string $tracking_no): string
    {
        return CarrierRegistry::trackingUrl($this->id(), $tracking_no);
    }

    /**
     * Map mã trạng thái gốc của GHN sang mã chuẩn hoá.
     */
    public static function mapStatus(string $raw_status): string
    {
        $key = strtolower(trim($raw_status));

        return self::STATUS_MAP[$key] ?? TrackingEvent::STATUS_IN_TRANSIT;
    }

    /**
     * Mô tả dễ đọc cho mã trạng thái GHN.
     */
    public static function describeStatus(string $raw_status): string
    {
        $labels = [
            'ready_to_pick'            => __('GHN: Chờ lấy hàng', 'laca'),
            'picking'                  => __('GHN: Đang đến lấy hàng', 'laca'),
            'picked'                   => __('GHN: Đã lấy hàng', 'laca'),
            'storing'                  => __('GHN: Đang ở kho lấy hàng', 'laca'),
            'sorting'                  => __('GHN: Đang phân loại', 'laca'),
            'transporting'             => __('GHN: Đang trung chuyển', 'laca'),
            'delivering'               => __('GHN: Đang giao cho khách', 'laca'),
            'money_collect_delivering' => __('GHN: Đang giao hàng', 'laca'),
            'delivered'                => __('GHN: Đã giao thành công', 'laca'),
            'delivery_fail'            => __('GHN: Giao hàng thất bại', 'laca'),
            'waiting_to_return'        => __('GHN: Chờ hoàn hàng', 'laca'),
            'return'                   => __('GHN: Yêu cầu hoàn hàng', 'laca'),
            'returning'                => __('GHN: Đang hoàn hàng về kho', 'laca'),
            'returned'                 => __('GHN: Đã hoàn hàng về kho', 'laca'),
            'cancel'                   => __('GHN: Vận đơn đã huỷ', 'laca'),
            'exception'                => __('GHN: Sự cố vận chuyển', 'laca'),
            'lost'                     => __('GHN: Thất lạc hàng hoá', 'laca'),
            'damage'                   => __('GHN: Hàng hoá hư hỏng', 'laca'),
        ];

        $key = strtolower(trim($raw_status));

        return $labels[$key] ?? sprintf('GHN: %s', $raw_status);
    }

    /**
     * Gọi POST tới GHN và kiểm tra cả HTTP 2xx lẫn `body.code == 200`.
     *
     * @param string               $path
     * @param array<string, mixed> $payload
     * @param int                  $timeout
     * @return array{ok: bool, data: mixed, error: string}
     */
    private function post(string $path, array $payload, int $timeout): array
    {
        $url = ShopSettings::ghnBaseUrl() . ltrim($path, '/');
        $headers = [
            'Token'  => ShopSettings::ghnToken(),
            'ShopId' => (string) ShopSettings::ghnShopId(),
        ];

        $res = Http::request('POST', $url, $headers, $payload, $timeout);
        if (!$res['ok']) {
            return ['ok' => false, 'data' => null, 'error' => $res['error']];
        }

        $body = $res['body'];
        if (!is_array($body) || (int) ($body['code'] ?? 0) !== 200) {
            $msg = is_array($body) && !empty($body['message'])
                ? sanitize_text_field((string) $body['message'])
                : __('Phản hồi GHN không hợp lệ.', 'laca');
            return ['ok' => false, 'data' => null, 'error' => $msg];
        }

        return ['ok' => true, 'data' => $body['data'] ?? null, 'error' => ''];
    }
}
