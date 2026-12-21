<?php

/**
 * Tích hợp DHL Express (MyDHL API OAS3 v2.9.x) theo interface `LixCarrier`.
 *
 * - Báo giá (`quote`): `POST rates` (timeout 6s), chỉ áp dụng cho đơn quốc tế, trọng lượng kg (làm tròn lên 0.1),
 *   khai giá USD qua `LixMoney::fromStoreCurrency()`, chọn `BILLC` → quy đổi tiền cửa hàng qua `LixMoney::toStoreCurrency()`.
 * - Tạo vận đơn (`createShipment`): kiểm `LixPackageBuilder::customsProblems()` trước khi gọi `POST shipments`;
 *   gửi `exportDeclaration` (HS code, xuất xứ, mô tả EN, giá USD), `incoterm` (DAP/DDP + `DD`), yêu cầu nhãn PDF
 *   và hoá đơn thương mại PDF (lưu vào `_lix_ship_docs`, KHÔNG nhét base64 vào `_lix_shipments`).
 * - In nhãn (`printUrl`): `LixShippingMetaBox::ajaxPrint` ưu tiên đọc nhãn đã lưu trong `_lix_ship_docs`;
 *   nếu không có nhãn lưu → `printUrl()` ném `RuntimeException`.
 * - Huỷ (`cancel`): MyDHL API KHÔNG có endpoint huỷ/void vận đơn (nhãn chưa quét không bị tính phí) →
 *   huỷ cục bộ trong hệ thống và trả ghi chú hướng dẫn qua `cancelNote()`.
 * - Hành trình (`track`): `GET shipments/{tracking_no}/tracking` qua Action Scheduler poll mỗi 6 giờ
 *   (`supportsPolling() = true`, `supportsWebhook() = false`).
 *   Lưu ý giới hạn: `date` + `time` trong sự kiện tracking của MyDHL không có offset múi giờ nên được diễn giải
 *   theo `wp_timezone()`.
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
use App\Features\Shop\Shipping\PackageBuilder;
use App\Features\Shop\Support\Money;
use App\Features\Shop\Support\ShopSettings;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RuntimeException;
use Throwable;
use WC_Order;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class DhlCarrier implements Carrier
{
    public const GROUP = 'lix-shop';

    /**
     * Bảng ánh xạ `typeCode` sự kiện tracking MyDHL sang trạng thái chuẩn hoá của `LixTrackingEvent`.
     * Lưu ý: các mã lõi (PU, OK, RT, NH) đã đối chiếu tài liệu MyDHL; bảng đầy đủ cần xác minh thêm trên tài khoản live.
     *
     * @var array<string, string>
     */
    public const STATUS_MAP = [
        'PU' => TrackingEvent::STATUS_PICKED,
        'PL' => TrackingEvent::STATUS_IN_TRANSIT,
        'DF' => TrackingEvent::STATUS_IN_TRANSIT,
        'AF' => TrackingEvent::STATUS_IN_TRANSIT,
        'AR' => TrackingEvent::STATUS_IN_TRANSIT,
        'CC' => TrackingEvent::STATUS_IN_TRANSIT,
        'CR' => TrackingEvent::STATUS_IN_TRANSIT,
        'TR' => TrackingEvent::STATUS_IN_TRANSIT,
        'RW' => TrackingEvent::STATUS_IN_TRANSIT,
        'WC' => TrackingEvent::STATUS_IN_TRANSIT,
        'FD' => TrackingEvent::STATUS_IN_TRANSIT,
        'HP' => TrackingEvent::STATUS_IN_TRANSIT,
        'OK' => TrackingEvent::STATUS_DELIVERED,
        'DD' => TrackingEvent::STATUS_DELIVERED,
        'RT' => TrackingEvent::STATUS_RETURNED,
        'RD' => TrackingEvent::STATUS_RETURNED,
        'NH' => TrackingEvent::STATUS_FAILED,
        'CA' => TrackingEvent::STATUS_FAILED,
        'BA' => TrackingEvent::STATUS_FAILED,
        'MS' => TrackingEvent::STATUS_EXCEPTION,
        'CM' => TrackingEvent::STATUS_FAILED,
        'OH' => TrackingEvent::STATUS_EXCEPTION,
        'SS' => TrackingEvent::STATUS_EXCEPTION,
        'TD' => TrackingEvent::STATUS_EXCEPTION,
        'UD' => TrackingEvent::STATUS_EXCEPTION,
        'IA' => TrackingEvent::STATUS_EXCEPTION,
        'MD' => TrackingEvent::STATUS_FAILED,
        'CD' => TrackingEvent::STATUS_EXCEPTION,
    ];

    public function id(): string
    {
        return 'dhl';
    }

    public function label(): string
    {
        return 'DHL Express';
    }

    public function isReady(): bool
    {
        return ShopSettings::isDhlReady();
    }

    public function supportsPolling(): bool
    {
        return true;
    }

    public function supportsWebhook(): bool
    {
        return false;
    }

    public function authorizeWebhook(WP_REST_Request $request): bool
    {
        return false;
    }

    public function eventsFromWebhook(array $payload): array
    {
        throw new RuntimeException(__('DHL Express không hỗ trợ webhook; hành trình được cập nhật định kỳ qua API.', 'laca'));
    }

    /**
     * Tính thời điểm dự kiến gửi hàng: ngày làm việc kế tiếp (bỏ Thứ 7 & Chủ nhật) lúc 10:00 theo `wp_timezone()`,
     * định dạng MyDHL `Y-m-d\TH:i:s GMT+07:00`.
     */
    public static function plannedShippingDate(?DateTimeInterface $now = null): string
    {
        $tz = wp_timezone();
        $base = $now !== null
            ? DateTimeImmutable::createFromInterface($now)->setTimezone($tz)
            : new DateTimeImmutable('now', $tz);

        $dt = $base->modify('+1 day')->setTime(10, 0, 0);
        while ((int) $dt->format('N') >= 6) {
            $dt = $dt->modify('+1 day');
        }

        return $dt->format('Y-m-d\TH:i:s') . ' GMT' . $dt->format('P');
    }

    /**
     * Báo giá các dịch vụ DHL Express cho gói hàng quốc tế (`POST rates`, timeout 6s).
     *
     * @return LixRate[]
     */
    public function quote(Package $package): array
    {
        if (!$this->isReady() || !$package->is_international() || DhlClient::isCircuitOpen()) {
            return [];
        }

        $declared_usd = Money::fromStoreCurrency(max(0, $package->declared_value), 'USD');
        if ($declared_usd === null) {
            return [];
        }
        if ($declared_usd < 0.01) {
            $declared_usd = 1.0;
        }

        $shipper = ShopSettings::intlShipper();
        $weight_kg = max(0.1, ceil(($package->weight_g / 1000) * 10) / 10);

        $body = [
            'customerDetails'            => [
                'shipperDetails'  => [
                    'postalCode'  => $shipper['postcode'],
                    'cityName'    => $shipper['city'],
                    'countryCode' => $shipper['country'],
                ],
                'receiverDetails' => [
                    'postalCode'  => $package->to_postcode,
                    'cityName'    => $package->to_city,
                    'countryCode' => $package->to_country,
                ],
            ],
            'accounts'                   => [
                [
                    'typeCode' => 'shipper',
                    'number'   => ShopSettings::dhlAccountNumber(),
                ],
            ],
            'plannedShippingDateAndTime' => self::plannedShippingDate(),
            'unitOfMeasurement'          => 'metric',
            'isCustomsDeclarable'        => true,
            'monetaryAmount'             => [
                [
                    'typeCode' => 'declaredValue',
                    'value'    => $declared_usd,
                    'currency' => 'USD',
                ],
            ],
            'packages'                   => [
                [
                    'weight'     => $weight_kg,
                    'dimensions' => [
                        'length' => max(1, $package->length_cm),
                        'width'  => max(1, $package->width_cm),
                        'height' => max(1, $package->height_cm),
                    ],
                ],
            ],
        ];

        try {
            $res = DhlClient::request('POST', 'rates', $body, 6);
        } catch (Throwable $e) {
            return [];
        }

        $products = isset($res['products']) && is_array($res['products']) ? $res['products'] : [];
        if (empty($products)) {
            return [];
        }

        $allowed = ShopSettings::dhlAllowedProducts();
        $rates = [];

        foreach ($products as $prod) {
            if (!is_array($prod)) {
                continue;
            }

            $code = strtoupper(trim((string) ($prod['productCode'] ?? '')));
            if ($code === '') {
                continue;
            }
            if (!empty($allowed) && !in_array($code, $allowed, true)) {
                continue;
            }

            $picked = $this->pickBillablePrice(isset($prod['totalPrice']) && is_array($prod['totalPrice']) ? $prod['totalPrice'] : []);
            if ($picked === null) {
                continue;
            }

            $cost = Money::toStoreCurrency($picked['price'], $picked['currency']);
            if ($cost === null) {
                continue;
            }

            $name = sanitize_text_field((string) ($prod['productName'] ?? $code));
            if ($name === '') {
                $name = $code;
            }

            $eta_text = $this->formatEta($prod['deliveryCapabilities'] ?? null);
            $rates[] = new Rate($this->id(), $code, $name, $cost, $eta_text);
        }

        return $rates;
    }

    /**
     * Tạo vận đơn DHL Express (`POST shipments`) kèm khai báo hải quan, nhãn PDF và hoá đơn thương mại (nếu bật).
     *
     * @throws RuntimeException Khi thiếu thông tin hải quan hoặc API DHL lỗi.
     */
    public function createShipment(WC_Order $order, Package $package, string $service_code): Shipment
    {
        if (!$package->is_international()) {
            throw new RuntimeException(__('DHL Express chỉ hỗ trợ đơn hàng giao quốc tế.', 'laca'));
        }

        $problems = PackageBuilder::customsProblems($package);
        if (!empty($problems)) {
            throw new RuntimeException(sprintf(
                /* translators: %s: danh sách thông tin hải quan còn thiếu */
                __('Chưa đủ thông tin hải quan: %s', 'laca'),
                implode(' ', $problems)
            ));
        }

        $product_code = strtoupper(trim($service_code));
        if ($product_code === '') {
            throw new RuntimeException(__('Vui lòng chọn gói dịch vụ DHL Express.', 'laca'));
        }

        $shipper = ShopSettings::intlShipper();
        $incoterm = ShopSettings::intlIncoterm();
        $weight_kg = max(0.1, ceil(($package->weight_g / 1000) * 10) / 10);

        $line_items = [];
        $line_no = 1;
        $sum_declared_usd = 0.0;
        $first_desc_en = '';

        foreach ($package->items as $item) {
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $unit_store = max(0, (int) ($item['unit_value'] ?? 0));
            $unit_usd = Money::fromStoreCurrency($unit_store, 'USD');
            if ($unit_usd === null) {
                throw new RuntimeException(__('Không thể quy đổi giá trị hàng sang USD để khai báo hải quan (vui lòng kiểm tra tỷ giá VND/USD).', 'laca'));
            }
            if ($unit_usd < 0.01) {
                $unit_usd = 0.01;
            }

            $item_weight_g = max(1, (int) ($item['weight_g'] ?? 250));
            $unit_weight_kg = max(0.01, round($item_weight_g / 1000, 3));
            $desc_en = mb_substr(trim((string) ($item['description_en'] ?? 'Roasted coffee')), 0, 75);
            if ($first_desc_en === '' && $desc_en !== '') {
                $first_desc_en = $desc_en;
            }

            $hs_code = trim((string) ($item['hs_code'] ?? '090121'));
            $origin = strtoupper(trim((string) ($item['origin_country'] ?? 'VN')));
            if (!preg_match('/^[A-Z]{2}$/', $origin)) {
                $origin = 'VN';
            }

            $line_items[] = [
                'number'              => $line_no++,
                'description'         => $desc_en,
                'price'               => $unit_usd,
                'quantity'            => [
                    'value'             => $qty,
                    'unitOfMeasurement' => 'PCS',
                ],
                'commodityCodes'      => [
                    [
                        'typeCode' => 'outbound',
                        'value'    => $hs_code,
                    ],
                ],
                'manufacturerCountry' => $origin,
                'weight'              => [
                    'netValue'   => $unit_weight_kg,
                    'grossValue' => $unit_weight_kg,
                ],
            ];

            $sum_declared_usd += round($unit_usd * $qty, 2);
        }

        if (empty($line_items)) {
            throw new RuntimeException(__('Đơn hàng không có sản phẩm hợp lệ để khai báo hải quan.', 'laca'));
        }

        $declared_usd = round($sum_declared_usd, 2);
        if ($declared_usd < 0.01) {
            $declared_usd = 1.0;
        }

        $shipper_address = [
            'postalCode'   => $shipper['postcode'],
            'cityName'     => $shipper['city'],
            'countryCode'  => $shipper['country'],
            'addressLine1' => mb_substr($shipper['address_1'], 0, 45),
        ];
        if ($shipper['address_2'] !== '') {
            $shipper_address['addressLine2'] = mb_substr($shipper['address_2'], 0, 45);
        }
        if ($shipper['state'] !== '') {
            $shipper_address['provinceCode'] = mb_substr($shipper['state'], 0, 10);
        }

        $shipper_email = $shipper['email'] !== '' ? $shipper['email'] : sanitize_email((string) get_option('admin_email', ''));
        $shipper_details = [
            'postalAddress'      => $shipper_address,
            'contactInformation' => [
                'fullName'    => $shipper['contact'] !== '' ? $shipper['contact'] : $shipper['company'],
                'companyName' => $shipper['company'],
                'phone'       => $shipper['phone'],
                'email'       => $shipper_email,
            ],
        ];

        if ($shipper['tax_id'] !== '') {
            $shipper_details['registrationNumbers'] = [
                [
                    'typeCode'          => 'VAT',
                    'number'            => $shipper['tax_id'],
                    'issuerCountryCode' => 'VN',
                ],
            ];
        }

        $receiver_address = [
            'postalCode'   => $package->to_postcode,
            'cityName'     => $package->to_city,
            'countryCode'  => $package->to_country,
            'addressLine1' => mb_substr($package->to_address, 0, 45),
        ];
        if ($package->to_address_2 !== '') {
            $receiver_address['addressLine2'] = mb_substr($package->to_address_2, 0, 45);
        }
        if ($package->to_state !== '') {
            $receiver_address['provinceCode'] = mb_substr($package->to_state, 0, 10);
        }

        $receiver_details = [
            'postalAddress'      => $receiver_address,
            'contactInformation' => [
                'fullName'    => $package->to_name !== '' ? $package->to_name : 'Customer',
                'companyName' => $package->to_company !== '' ? $package->to_company : ($package->to_name !== '' ? $package->to_name : 'Individual'),
                'phone'       => $package->to_phone,
                'email'       => $package->to_email,
            ],
        ];

        $image_options = [
            ['typeCode' => 'label'],
        ];
        if (ShopSettings::isDhlInvoiceEnabled()) {
            $image_options[] = [
                'typeCode'    => 'invoice',
                'isRequested' => true,
                'invoiceType' => 'commercial',
            ];
        }

        $invoice_number = class_exists(BankTransfer::class)
            ? BankTransfer::reference($order)
            : ('ORD' . $order->get_id());

        $body = [
            'plannedShippingDateAndTime' => self::plannedShippingDate(),
            'pickup'                     => [
                'isRequested' => false,
            ],
            'productCode'                => $product_code,
            'accounts'                   => [
                [
                    'typeCode' => 'shipper',
                    'number'   => ShopSettings::dhlAccountNumber(),
                ],
            ],
            'outputImageProperties'      => [
                'encodingFormat' => 'pdf',
                'imageOptions'   => $image_options,
            ],
            'customerDetails'            => [
                'shipperDetails'  => $shipper_details,
                'receiverDetails' => $receiver_details,
            ],
            'content'                    => [
                'packages'              => [
                    [
                        'weight'     => $weight_kg,
                        'dimensions' => [
                            'length' => max(1, $package->length_cm),
                            'width'  => max(1, $package->width_cm),
                            'height' => max(1, $package->height_cm),
                        ],
                    ],
                ],
                'isCustomsDeclarable'   => true,
                'declaredValue'         => $declared_usd,
                'declaredValueCurrency' => 'USD',
                'exportDeclaration'     => [
                    'lineItems' => $line_items,
                    'invoice'   => [
                        'number' => $invoice_number,
                        'date'   => wp_date('Y-m-d'),
                    ],
                ],
                'description'           => mb_substr($first_desc_en !== '' ? $first_desc_en : 'Roasted coffee beans', 0, 70),
                'incoterm'              => $incoterm,
                'unitOfMeasurement'     => 'metric',
            ],
        ];

        if ($incoterm === 'DDP') {
            $body['valueAddedServices'] = [
                ['serviceCode' => 'DD'],
            ];
        }

        $res = DhlClient::request('POST', 'shipments', $body, 15);

        $tracking_no = sanitize_text_field((string) ($res['shipmentTrackingNumber'] ?? ''));
        if ($tracking_no === '') {
            throw new RuntimeException(__('DHL Express không trả về mã vận đơn.', 'laca'));
        }

        $picked_charge = $this->pickBillablePrice(
            isset($res['shipmentCharges']) && is_array($res['shipmentCharges']) ? $res['shipmentCharges'] : []
        );

        $cost_store = 0;
        $raw_charge_price = null;
        $raw_charge_currency = '';

        if ($picked_charge !== null) {
            $raw_charge_price = $picked_charge['price'];
            $raw_charge_currency = $picked_charge['currency'];
            $converted = Money::toStoreCurrency($raw_charge_price, $raw_charge_currency);
            if ($converted !== null) {
                $cost_store = $converted;
            } else {
                $order->add_order_note(sprintf(
                    /* translators: 1: số tiền gốc, 2: mã tiền tệ gốc */
                    __('Không thể quy đổi cước DHL Express (%1$s %2$s) sang tiền cửa hàng; tạm ghi nhận phí 0.', 'laca'),
                    (string) $raw_charge_price,
                    $raw_charge_currency
                ));
            }
        }

        $documents = $this->extractDocuments(
            isset($res['documents']) && is_array($res['documents']) ? $res['documents'] : []
        );

        $raw = [
            'product'         => $product_code,
            'incoterm'        => $incoterm,
            'charge_price'    => $raw_charge_price,
            'charge_currency' => $raw_charge_currency,
        ];

        return new Shipment(
            $this->id(),
            $tracking_no,
            $product_code,
            $cost_store,
            null,
            time(),
            false,
            $raw,
            null,
            $documents
        );
    }

    /**
     * Chỉ được gọi khi đơn không có chứng từ nhãn đã lưu trong `_lix_ship_docs`.
     *
     * @throws RuntimeException
     */
    public function printUrl(Shipment $shipment): string
    {
        throw new RuntimeException(__('Không tìm thấy nhãn DHL đã lưu cho vận đơn này.', 'laca'));
    }

    /**
     * MyDHL API không có endpoint huỷ/void vận đơn (nhãn chưa quét không bị tính phí).
     * Chỉ huỷ cục bộ trong hệ thống.
     */
    public function cancel(Shipment $shipment): bool
    {
        return true;
    }

    /**
     * Ghi chú hướng dẫn đi kèm khi huỷ vận đơn DHL trong `LixShipmentService::cancel()`.
     */
    public function cancelNote(Shipment $shipment): string
    {
        return sprintf(
            /* translators: %s: mã vận đơn DHL Express */
            __('Đã huỷ vận đơn DHL %s trong hệ thống. DHL không có API huỷ: nhãn chưa dùng không bị tính phí; nếu đã đặt lịch lấy hàng, hãy liên hệ DHL để huỷ.', 'laca'),
            $shipment->tracking_no
        );
    }

    /**
     * Truy vấn danh sách mốc hành trình từ MyDHL (`GET shipments/{tracking_no}/tracking`).
     *
     * @return LixTrackingEvent[]
     * @throws RuntimeException
     */
    public function track(string $tracking_no): array
    {
        $clean_tn = trim($tracking_no);
        if ($clean_tn === '') {
            throw new RuntimeException(__('Thiếu mã vận đơn DHL Express.', 'laca'));
        }

        $res = DhlClient::request('GET', 'shipments/' . rawurlencode($clean_tn) . '/tracking', null, 10);
        $shipments = isset($res['shipments']) && is_array($res['shipments']) ? $res['shipments'] : [];
        $raw_events = isset($shipments[0]['events']) && is_array($shipments[0]['events'])
            ? $shipments[0]['events']
            : [];

        $tz = wp_timezone();
        $events = [];

        foreach ($raw_events as $ev) {
            if (!is_array($ev)) {
                continue;
            }

            $type_code = strtoupper(trim((string) ($ev['typeCode'] ?? '')));
            if ($type_code !== '' && isset(self::STATUS_MAP[$type_code])) {
                $status = self::STATUS_MAP[$type_code];
            } else {
                $status = TrackingEvent::STATUS_IN_TRANSIT;
                TrackingEvent::warnUnknownCode($this->id(), $type_code, $clean_tn);
            }

            $occurred_at = $this->parseEventTimestamp(
                (string) ($ev['date'] ?? ''),
                (string) ($ev['time'] ?? ''),
                $tz
            );

            $desc = sanitize_text_field((string) ($ev['description'] ?? ''));
            $area = '';
            if (isset($ev['serviceArea']) && is_array($ev['serviceArea']) && isset($ev['serviceArea'][0]['description'])) {
                $area = sanitize_text_field((string) $ev['serviceArea'][0]['description']);
            }
            if ($area !== '') {
                $desc = $desc !== '' ? ($desc . ' – ' . $area) : $area;
            }

            $events[] = new TrackingEvent(
                $clean_tn,
                $status,
                $occurred_at,
                $desc,
                $type_code
            );
        }

        return $events;
    }

    public function trackingUrl(string $tracking_no): string
    {
        return CarrierRegistry::trackingUrl($this->id(), $tracking_no);
    }

    /**
     * Chọn mức giá `BILLC` (ưu tiên tiền tệ tài khoản), rơi về phần tử hợp lệ đầu tiên.
     *
     * @param array<int, mixed> $prices
     * @return array{price: float, currency: string}|null
     */
    private function pickBillablePrice(array $prices): ?array
    {
        $first = null;

        foreach ($prices as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $currency = strtoupper(trim((string) ($entry['priceCurrency'] ?? '')));
            $price = isset($entry['price']) ? (float) $entry['price'] : 0.0;
            if ($currency === '' || $price <= 0) {
                continue;
            }

            $item = [
                'price'    => $price,
                'currency' => $currency,
            ];

            if (strtoupper(trim((string) ($entry['currencyType'] ?? ''))) === 'BILLC') {
                return $item;
            }

            if ($first === null) {
                $first = $item;
            }
        }

        return $first;
    }

    /**
     * Rút trích chứng từ (`label`, `invoice`) từ phản hồi `POST shipments` của MyDHL.
     *
     * @param array<int, mixed> $raw_docs
     * @return array<int, array{type: string, mime: string, content_base64: string}>
     */
    private function extractDocuments(array $raw_docs): array
    {
        $docs = [];
        $format_map = [
            'PDF' => 'application/pdf',
            'PNG' => 'image/png',
            'GIF' => 'image/gif',
        ];

        foreach ($raw_docs as $doc) {
            if (!is_array($doc)) {
                continue;
            }

            $raw_type = strtolower(trim((string) ($doc['typeCode'] ?? '')));
            if ($raw_type === 'label' || $raw_type === 'waybilldoc') {
                $type = 'label';
            } elseif ($raw_type === 'invoice' || $raw_type === 'commercialinvoice') {
                $type = 'invoice';
            } else {
                continue;
            }

            $fmt = strtoupper(trim((string) ($doc['imageFormat'] ?? 'PDF')));
            $mime = $format_map[$fmt] ?? 'application/pdf';
            $content = is_string($doc['content'] ?? null) ? trim($doc['content']) : '';
            if ($content === '') {
                continue;
            }

            $docs[] = [
                'type'           => $type,
                'mime'           => $mime,
                'content_base64' => $content,
            ];
        }

        return $docs;
    }

    /**
     * Tạo chuỗi thời gian giao dự kiến từ `deliveryCapabilities`.
     *
     * @param mixed $capabilities
     */
    private function formatEta($capabilities): string
    {
        if (!is_array($capabilities)) {
            return '';
        }

        $days = isset($capabilities['totalTransitDays']) ? absint($capabilities['totalTransitDays']) : 0;
        if ($days > 0) {
            return sprintf(
                /* translators: %d: số ngày vận chuyển dự kiến */
                _n('%d ngày làm việc', '%d ngày làm việc', $days, 'laca'),
                $days
            );
        }

        $est = isset($capabilities['estimatedDeliveryDateAndTime']) && is_string($capabilities['estimatedDeliveryDateAndTime'])
            ? sanitize_text_field($capabilities['estimatedDeliveryDateAndTime'])
            : '';

        return $est;
    }

    /**
     * Phân tích `date` + `time` từ sự kiện tracking DHL theo `wp_timezone()` (MyDHL không trả offset múi giờ).
     */
    private function parseEventTimestamp(string $date, string $time, DateTimeZone $tz): int
    {
        $date = trim($date);
        $time = trim($time);
        if ($date === '') {
            return time();
        }

        $combined = $time !== '' ? ($date . ' ' . $time) : ($date . ' 00:00:00');
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $combined, $tz);
            if ($dt instanceof DateTimeImmutable) {
                return $dt->getTimestamp();
            }
        }

        $ts = strtotime($combined);

        return $ts !== false ? $ts : time();
    }
}
