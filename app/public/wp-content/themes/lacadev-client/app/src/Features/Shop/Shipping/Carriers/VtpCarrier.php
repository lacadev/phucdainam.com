<?php

/**
 * Tích hợp API Viettel Post (Partner API v2) theo interface `LixCarrier`.
 *
 * - Báo giá (`quote`): `POST order/getPriceAll` (timeout 5s), lọc theo `lix_vtp_services`.
 * - Tạo vận đơn (`createShipment`): `POST order/createOrder` (`ORDER_PAYMENT=1`, `MONEY_COLLECTION=0`,
 *   `ORDER_NUMBER` = `LixBankTransfer::reference($order)`), lưu meta `_lix_vtp_province_id/district_id/ward_id`.
 * - In nhãn (`printUrl`): `POST order/printing-code` → URL in (mở filter `lix_vtp_print_url`).
 * - Huỷ (`cancel`): `POST order/UpdateOrder` (`TYPE: 4`).
 * - Hành trình: Viettel Post Partner API v2 không có endpoint truy vấn hành trình theo mã ổn định cho đối tác
 *   → `supportsPolling() = false`, chỉ cập nhật qua webhook (`authorizeWebhook` + `eventsFromWebhook`).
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
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use DateTimeImmutable;
use RuntimeException;
use Throwable;
use WC_Order;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class VtpCarrier implements Carrier
{
    /** @deprecated Dùng Names::orderMeta('vtp_province_id'). */
    public const META_PROVINCE_ID = Names::ORDER_META['vtp_province_id'];

    /** @deprecated Dùng Names::orderMeta('vtp_district_id'). */
    public const META_DISTRICT_ID = Names::ORDER_META['vtp_district_id'];

    /** @deprecated Dùng Names::orderMeta('vtp_ward_id'). */
    public const META_WARD_ID = Names::ORDER_META['vtp_ward_id'];

    public const DEFAULT_PRINT_URL_TEMPLATE = 'https://digitalize.viettelpost.vn/DigitalizePrint/report.do?type=1&bill=%s&showPostage=1';

    /**
     * Bảng ánh xạ mã `ORDER_STATUS` của Viettel Post sang trạng thái chuẩn `LixTrackingEvent`.
     * Lưu ý: cần xác minh đầy đủ mã trạng thái trên sandbox Viettel Post thật khi có tài khoản.
     *
     * @var array<int, string>
     */
    public const STATUS_MAP = [
        -100 => TrackingEvent::STATUS_CREATED,
        -108 => TrackingEvent::STATUS_CREATED,
        100  => TrackingEvent::STATUS_CREATED,
        102  => TrackingEvent::STATUS_CREATED,
        103  => TrackingEvent::STATUS_CREATED,
        104  => TrackingEvent::STATUS_CREATED,
        105  => TrackingEvent::STATUS_PICKED,
        200  => TrackingEvent::STATUS_PICKED,
        202  => TrackingEvent::STATUS_PICKED,
        300  => TrackingEvent::STATUS_IN_TRANSIT,
        310  => TrackingEvent::STATUS_IN_TRANSIT,
        320  => TrackingEvent::STATUS_IN_TRANSIT,
        400  => TrackingEvent::STATUS_IN_TRANSIT,
        500  => TrackingEvent::STATUS_IN_TRANSIT,
        506  => TrackingEvent::STATUS_IN_TRANSIT,
        508  => TrackingEvent::STATUS_IN_TRANSIT,
        550  => TrackingEvent::STATUS_IN_TRANSIT,
        570  => TrackingEvent::STATUS_IN_TRANSIT,
        501  => TrackingEvent::STATUS_DELIVERED,
        502  => TrackingEvent::STATUS_FAILED,
        505  => TrackingEvent::STATUS_FAILED,
        507  => TrackingEvent::STATUS_FAILED,
        515  => TrackingEvent::STATUS_FAILED,
        504  => TrackingEvent::STATUS_RETURNED,
        101  => TrackingEvent::STATUS_CANCELLED,
        107  => TrackingEvent::STATUS_CANCELLED,
        201  => TrackingEvent::STATUS_CANCELLED,
        503  => TrackingEvent::STATUS_CANCELLED,
    ];

    public function id(): string
    {
        return 'viettelpost';
    }

    public function label(): string
    {
        return 'Viettel Post';
    }

    public function isReady(): bool
    {
        return ShopSettings::isVtpReady();
    }

    public function supportsPolling(): bool
    {
        return false;
    }

    public function supportsWebhook(): bool
    {
        return true;
    }

    /**
     * Chấp nhận secret khớp qua query `?token=` HOẶC trường `TOKEN` trong JSON body (so `hash_equals`).
     */
    public function authorizeWebhook(WP_REST_Request $request): bool
    {
        $expected = ShopSettings::vtpWebhookSecret();
        if ($expected === '') {
            return false;
        }

        $query_token = (string) $request->get_param('token');
        if ($query_token !== '' && hash_equals($expected, $query_token)) {
            return true;
        }

        $json = $request->get_json_params();
        if (is_array($json) && isset($json['TOKEN']) && is_string($json['TOKEN'])) {
            $body_token = $json['TOKEN'];
            if ($body_token !== '' && hash_equals($expected, $body_token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Phân tích payload webhook Viettel Post (đã xác thực secret ở `authorizeWebhook`).
     *
     * @param array<string, mixed> $payload
     * @return array{tracking_no: string, reference: ?string, events: LixTrackingEvent[]}
     */
    public function eventsFromWebhook(array $payload): array
    {
        $data = $payload['DATA'] ?? null;
        if (is_string($data) && trim($data) !== '') {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($data)) {
            return [
                'tracking_no' => '',
                'reference'   => null,
                'events'      => [],
            ];
        }

        $tracking_no = sanitize_text_field((string) ($data['ORDER_NUMBER'] ?? ''));
        if ($tracking_no === '') {
            return [
                'tracking_no' => '',
                'reference'   => null,
                'events'      => [],
            ];
        }

        $raw_ref = sanitize_text_field((string) ($data['ORDER_REFERENCE'] ?? ''));
        $reference = $raw_ref !== '' ? $raw_ref : null;

        $status_code = isset($data['ORDER_STATUS']) && is_numeric($data['ORDER_STATUS'])
            ? (int) $data['ORDER_STATUS']
            : null;
        $raw_status = $status_code !== null ? (string) $status_code : '';

        if ($status_code !== null && array_key_exists($status_code, self::STATUS_MAP)) {
            $normalized_status = self::STATUS_MAP[$status_code];
        } else {
            $normalized_status = TrackingEvent::STATUS_IN_TRANSIT;
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(
                    sprintf('Viettel Post webhook unknown ORDER_STATUS="%s" for tracking %s.', $raw_status, $tracking_no),
                    ['source' => VtpClient::GROUP]
                );
            }
        }

        $occurred_at = $this->parseStatusDate((string) ($data['ORDER_STATUSDATE'] ?? ''));

        $parts = [];
        $status_name = sanitize_text_field((string) ($data['STATUS_NAME'] ?? ''));
        $location = sanitize_text_field((string) ($data['LOCALION_CURRENTLY'] ?? ($data['LOCATION_CURRENTLY'] ?? '')));
        $note = sanitize_text_field((string) ($data['NOTE'] ?? ''));

        if ($status_name !== '') {
            $parts[] = $status_name;
        }
        if ($location !== '') {
            $parts[] = $location;
        }
        if ($note !== '') {
            $parts[] = $note;
        }

        $description = !empty($parts)
            ? mb_substr(implode(' — ', $parts), 0, 255)
            : sprintf('Viettel Post: %s', $raw_status !== '' ? $raw_status : $normalized_status);

        return [
            'tracking_no' => $tracking_no,
            'reference'   => $reference,
            'events'      => [
                new TrackingEvent(
                    $tracking_no,
                    $normalized_status,
                    $occurred_at,
                    $description,
                    $raw_status
                ),
            ],
        ];
    }

    /**
     * Báo giá các dịch vụ Viettel Post khả dụng cho gói hàng.
     *
     * Dùng timeout ngắn 3s cho các request phụ (login/kho/danh mục), 5s cho `getPriceAll`,
     * và bỏ qua ngay nếu cầu dao `LixVtpClient::isCircuitOpen()` đang bật để không treo checkout.
     *
     * @return LixRate[]
     */
    public function quote(Package $package): array
    {
        if (!$this->isReady() || $package->is_international() || VtpClient::isCircuitOpen()) {
            return [];
        }

        $aux_timeout = 3;

        $mapped = VtpAddress::mapFromGhn(
            $package->to_province_id,
            (int) ($package->to_district_id ?? 0),
            $package->to_ward_code,
            $aux_timeout
        );

        if ($mapped === null) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->warning(
                    sprintf(
                        'Viettel Post quote: could not map GHN address (province=%d, district=%d, ward=%s).',
                        $package->to_province_id,
                        (int) ($package->to_district_id ?? 0),
                        $package->to_ward_code
                    ),
                    ['source' => VtpClient::GROUP]
                );
            }
            return [];
        }

        if (VtpClient::isCircuitOpen()) {
            return [];
        }

        $inventory = VtpClient::inventory($aux_timeout);
        if (!is_array($inventory) || empty($inventory['PROVINCE_ID']) || empty($inventory['DISTRICT_ID'])) {
            return [];
        }

        if (VtpClient::isCircuitOpen()) {
            return [];
        }

        $payload = [
            'SENDER_PROVINCE'   => (int) $inventory['PROVINCE_ID'],
            'SENDER_DISTRICT'   => (int) $inventory['DISTRICT_ID'],
            'RECEIVER_PROVINCE' => $mapped['province'],
            'RECEIVER_DISTRICT' => $mapped['district'],
            'PRODUCT_TYPE'      => 'HH',
            'PRODUCT_WEIGHT'    => $package->weight_g,
            'PRODUCT_PRICE'     => $package->declared_value,
            'MONEY_COLLECTION'  => 0,
            'TYPE'              => 1,
        ];

        try {
            $res = VtpClient::request('POST', 'order/getPriceAll', $payload, 5, $aux_timeout);
        } catch (Throwable $e) {
            return [];
        }

        $rows = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $allowed = ShopSettings::vtpAllowedServices();
        $rates = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = strtoupper(sanitize_text_field((string) ($row['MA_DV_CHINH'] ?? '')));
            if ($code === '') {
                continue;
            }
            if (!empty($allowed) && !in_array($code, $allowed, true)) {
                continue;
            }

            $label = sanitize_text_field((string) ($row['TEN_DICHVU'] ?? $code));
            $cost = max(0, (int) round((float) ($row['GIA_CUOC'] ?? 0)));
            $eta = sanitize_text_field((string) ($row['THOI_GIAN'] ?? ''));

            $rates[] = new Rate($this->id(), $code, $label, $cost, $eta);
        }

        return $rates;
    }

    /**
     * Tạo vận đơn Viettel Post (`ORDER_PAYMENT=1`, `MONEY_COLLECTION=0`, `ORDER_NUMBER`=reference).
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
            throw new RuntimeException(__('Viettel Post chưa được cấu hình đầy đủ (bật VTP, thông tin xác thực, kho gửi và nguồn địa chỉ VN).', 'laca'));
        }

        $mapped = $this->resolveOrderVtpAddress($order, $package);
        if ($mapped === null) {
            throw new RuntimeException(__('Không khớp được địa chỉ người nhận với danh mục Viettel Post. Hãy kiểm tra địa chỉ hoặc nhập mã vận đơn tay.', 'laca'));
        }

        $inventory = VtpClient::inventory();
        if (!is_array($inventory) || empty($inventory['GROUPADDRESS_ID'])) {
            throw new RuntimeException(__('Không tìm thấy thông tin kho gửi Viettel Post đã chọn.', 'laca'));
        }

        $item_names = [];
        $total_qty = 0;
        $list_item = [];

        foreach ($package->items as $item) {
            $name = sanitize_text_field((string) ($item['name'] ?? __('Sản phẩm', 'laca')));
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $weight = max(1, (int) ($item['weight_g'] ?? 1));

            $item_names[] = $name;
            $total_qty += $qty;
            $list_item[] = [
                'PRODUCT_NAME'     => mb_substr($name, 0, 100),
                'PRODUCT_PRICE'    => 0,
                'PRODUCT_WEIGHT'   => $weight,
                'PRODUCT_QUANTITY' => $qty,
            ];
        }

        // Phân bổ giá trị khai báo cho dòng đầu nếu có bảo hiểm và chỉ có thông tin item cơ bản.
        if (!empty($list_item) && $package->declared_value > 0) {
            $list_item[0]['PRODUCT_PRICE'] = $package->declared_value;
        }

        $product_name = !empty($item_names)
            ? mb_substr(implode('; ', $item_names), 0, 200)
            : __('Hàng hoá', 'laca');

        $reference = class_exists(BankTransfer::class)
            ? BankTransfer::reference($order)
            : (Names::defaultOrderPrefix() . $order->get_order_number());

        $payload = [
            'ORDER_NUMBER'      => $reference,
            'GROUPADDRESS_ID'   => (int) $inventory['GROUPADDRESS_ID'],
            'CUS_ID'            => (int) ($inventory['CUS_ID'] ?? 0),
            'SENDER_FULLNAME'   => (string) ($inventory['NAME'] !== '' ? $inventory['NAME'] : get_bloginfo('name')),
            'SENDER_ADDRESS'    => (string) ($inventory['ADDRESS'] ?? ''),
            'SENDER_PHONE'      => (string) ($inventory['PHONE'] ?? ''),
            'SENDER_WARD'       => (int) ($inventory['WARDS_ID'] ?? 0),
            'SENDER_DISTRICT'   => (int) ($inventory['DISTRICT_ID'] ?? 0),
            'SENDER_PROVINCE'   => (int) ($inventory['PROVINCE_ID'] ?? 0),
            'RECEIVER_FULLNAME' => $package->to_name,
            'RECEIVER_ADDRESS'  => $package->to_address,
            'RECEIVER_PHONE'    => $package->to_phone,
            'RECEIVER_WARD'     => $mapped['ward'],
            'RECEIVER_DISTRICT' => $mapped['district'],
            'RECEIVER_PROVINCE' => $mapped['province'],
            'PRODUCT_NAME'      => $product_name,
            'PRODUCT_QUANTITY'  => max(1, $total_qty),
            'PRODUCT_PRICE'     => $package->declared_value,
            'PRODUCT_WEIGHT'    => $package->weight_g,
            'PRODUCT_LENGTH'    => $package->length_cm,
            'PRODUCT_WIDTH'     => $package->width_cm,
            'PRODUCT_HEIGHT'    => $package->height_cm,
            'PRODUCT_TYPE'      => 'HH',
            'ORDER_PAYMENT'     => 1,
            'ORDER_SERVICE'     => sanitize_text_field($service_code),
            'ORDER_SERVICE_ADD' => '',
            'ORDER_NOTE'        => ShopSettings::vtpOrderNote(),
            'MONEY_COLLECTION'  => 0,
            'LIST_ITEM'         => $list_item,
        ];

        try {
            $res = VtpClient::request('POST', 'order/createOrder', $payload, 8);
        } catch (Throwable $e) {
            throw new RuntimeException(sprintf(
                /* translators: %s: nội dung lỗi từ Viettel Post */
                __('Lỗi tạo vận đơn Viettel Post: %s', 'laca'),
                $e->getMessage()
            ), 0, $e);
        }

        $data = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $tracking_no = sanitize_text_field((string) ($data['ORDER_NUMBER'] ?? ''));
        if ($tracking_no === '') {
            throw new RuntimeException(__('Viettel Post không trả về mã vận đơn.', 'laca'));
        }

        $total_fee = max(0, (int) round((float) ($data['MONEY_TOTAL'] ?? 0)));
        $safe_raw = [
            'money_total_fee' => (int) round((float) ($data['MONEY_TOTAL_FEE'] ?? $total_fee)),
            'exchange_weight' => (int) ($data['EXCHANGE_WEIGHT'] ?? 0),
            'sandbox'         => ShopSettings::isVtpSandbox(),
        ];

        return new Shipment(
            $this->id(),
            $tracking_no,
            sanitize_text_field($service_code),
            $total_fee,
            null,
            time(),
            false,
            $safe_raw,
            null
        );
    }

    /**
     * Sinh URL in nhãn Viettel Post mới mỗi lần bấm (không lưu token in vào meta).
     *
     * @throws RuntimeException
     */
    public function printUrl(Shipment $shipment): string
    {
        if (!$this->isReady()) {
            throw new RuntimeException(__('Viettel Post chưa được cấu hình đầy đủ.', 'laca'));
        }

        $payload = [
            'EXPIRY_TIME' => (time() + HOUR_IN_SECONDS) * 1000,
            'ORDER_ARRAY' => [$shipment->tracking_no],
        ];

        $res = VtpClient::request('POST', 'order/printing-code', $payload, 8);

        $print_token = '';
        if (!empty($res['message']) && is_string($res['message'])) {
            $print_token = trim($res['message']);
        } elseif (!empty($res['data']) && is_string($res['data'])) {
            $print_token = trim($res['data']);
        }

        if ($print_token === '') {
            throw new RuntimeException(__('Không lấy được mã in nhãn Viettel Post.', 'laca'));
        }

        $template = (string) apply_filters(
            'lix_vtp_print_url',
            self::DEFAULT_PRINT_URL_TEMPLATE,
            $print_token,
            $shipment
        );

        if (strpos($template, '%s') !== false) {
            return sprintf($template, rawurlencode($print_token));
        }

        return $template;
    }

    /**
     * Huỷ vận đơn Viettel Post qua `order/UpdateOrder` (`TYPE: 4`).
     *
     * @throws RuntimeException
     */
    public function cancel(Shipment $shipment): bool
    {
        if (!$this->isReady()) {
            throw new RuntimeException(__('Viettel Post chưa được cấu hình đầy đủ.', 'laca'));
        }

        try {
            VtpClient::request(
                'POST',
                'order/UpdateOrder',
                [
                    'TYPE'         => 4,
                    'ORDER_NUMBER' => $shipment->tracking_no,
                    'NOTE'         => __('Huỷ vận đơn từ cửa hàng', 'laca'),
                ],
                8
            );
        } catch (Throwable $e) {
            throw new RuntimeException(sprintf(
                /* translators: %s: thông báo lỗi từ Viettel Post */
                __('Lỗi huỷ vận đơn Viettel Post: %s', 'laca'),
                sanitize_text_field($e->getMessage())
            ), 0, $e);
        }

        return true;
    }

    /**
     * Viettel Post không hỗ trợ truy vấn hành trình chủ động qua Partner API v2.
     *
     * @return LixTrackingEvent[]
     * @throws RuntimeException
     */
    public function track(string $tracking_no): array
    {
        throw new RuntimeException(__('Viettel Post không hỗ trợ tra cứu hành trình chủ động qua API; hành trình được cập nhật qua webhook.', 'laca'));
    }

    public function trackingUrl(string $tracking_no): string
    {
        return CarrierRegistry::trackingUrl($this->id(), $tracking_no);
    }

    /**
     * Đọc mã địa chỉ VTP đã lưu trên đơn, hoặc ánh xạ từ GHN rồi lưu lại 1 lần lên meta đơn.
     *
     * @return array{province: int, district: int, ward: int}|null
     */
    private function resolveOrderVtpAddress(WC_Order $order, Package $package): ?array
    {
        $province_key = Names::orderMeta('vtp_province_id');
        $district_key = Names::orderMeta('vtp_district_id');
        $ward_key = Names::orderMeta('vtp_ward_id');

        $saved_province = absint($order->get_meta($province_key));
        $saved_district = absint($order->get_meta($district_key));
        $saved_ward = absint($order->get_meta($ward_key));

        if ($saved_province > 0 && $saved_district > 0 && $saved_ward > 0) {
            return [
                'province' => $saved_province,
                'district' => $saved_district,
                'ward'     => $saved_ward,
            ];
        }

        $mapped = VtpAddress::mapFromGhn(
            $package->to_province_id,
            (int) ($package->to_district_id ?? 0),
            $package->to_ward_code
        );

        if ($mapped === null) {
            return null;
        }

        $order->update_meta_data($province_key, $mapped['province']);
        $order->update_meta_data($district_key, $mapped['district']);
        $order->update_meta_data($ward_key, $mapped['ward']);
        $order->save();

        return $mapped;
    }

    /**
     * Parse chuỗi ngày `dd/mm/YYYY HH:ii:ss` theo múi giờ site (`wp_timezone()`); lỗi thì trả `time()`.
     */
    private function parseStatusDate(string $raw_date): int
    {
        $trimmed = trim($raw_date);
        if ($trimmed === '') {
            return time();
        }

        $dt = DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', $trimmed, wp_timezone());
        if ($dt instanceof DateTimeImmutable) {
            return $dt->getTimestamp();
        }

        $ts = strtotime($trimmed);

        return ($ts !== false && $ts > 0) ? (int) $ts : time();
    }
}
