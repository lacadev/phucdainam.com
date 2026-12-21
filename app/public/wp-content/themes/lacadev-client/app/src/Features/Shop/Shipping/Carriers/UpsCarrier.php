<?php

/**
 * Tích hợp UPS REST API (`v2409`, OAuth2 Client Credentials) theo interface `LixCarrier`.
 *
 * - Báo giá (`quote`): `POST /api/rating/{version}/Shop` (timeout 6s), chỉ áp dụng cho đơn quốc tế,
 *   trọng lượng KGS (làm tròn lên 0.1), kích thước CM, `InvoiceLineTotal` USD, hỗ trợ `NegotiatedRatesIndicator`.
 * - Tạo vận đơn (`createShipment`): kiểm `LixPackageBuilder::customsProblems()` trước khi gọi
 *   `POST /api/shipments/{version}/ship` (timeout 20s); gửi `InternationalForms` (`FormType: 01`),
 *   `TermsOfShipment` (DAP/DDP; DDP thêm `ShipmentCharge` Type `02` BillShipper), nhận nhãn GIF 4×6 +
 *   hoá đơn thương mại PDF (lưu vào `_lix_ship_docs`, KHÔNG nhét base64 vào `_lix_shipments`).
 * - In nhãn (`printUrl`): `LixShippingMetaBox::ajaxPrint` ưu tiên đọc nhãn GIF đã lưu trong `_lix_ship_docs`;
 *   nếu không có nhãn lưu → `printUrl()` ném `RuntimeException`.
 * - Huỷ (`cancel`): `DELETE /api/shipments/{version}/void/cancel/{ShipmentIdentificationNumber}` (timeout 10s);
 *   nếu UPS từ chối (vd kiện đã quét/lấy hàng) → ném `RuntimeException`, KHÔNG huỷ cục bộ.
 * - Hành trình (`track`): `GET /api/track/v1/details/{inquiryNumber}?locale=en_US` qua poll mỗi 6 giờ
 *   (`supportsPolling() = true`, `supportsWebhook() = false`).
 *   Lưu ý giới hạn: `date` (`Ymd`) + `time` (`His`) từ UPS Track API không có offset múi giờ nên diễn giải theo `wp_timezone()`.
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
use DateTimeZone;
use RuntimeException;
use Throwable;
use WC_Order;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

class UpsCarrier implements Carrier
{
    public const GROUP = 'lix-shop';

    /**
     * Bảng ánh xạ `status.type` từ UPS Track API sang trạng thái chuẩn `LixTrackingEvent`.
     *
     * @var array<string, string>
     */
    public const STATUS_MAP = [
        'M'  => TrackingEvent::STATUS_CREATED,
        'P'  => TrackingEvent::STATUS_PICKED,
        'I'  => TrackingEvent::STATUS_IN_TRANSIT,
        'X'  => TrackingEvent::STATUS_EXCEPTION,
        'D'  => TrackingEvent::STATUS_DELIVERED,
        'RS' => TrackingEvent::STATUS_RETURNED,
        'MV' => TrackingEvent::STATUS_CANCELLED,
    ];

    public function id(): string
    {
        return 'ups';
    }

    public function label(): string
    {
        return 'UPS';
    }

    public function isReady(): bool
    {
        return ShopSettings::isUpsReady();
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
        throw new RuntimeException(__('UPS không hỗ trợ webhook; hành trình được cập nhật định kỳ qua API.', 'laca'));
    }

    /**
     * Tên hiển thị dịch vụ UPS quốc tế theo mã dịch vụ (đã qua gettext).
     */
    public static function serviceLabel(string $code): string
    {
        $clean = strtoupper(trim($code));
        $map = [
            '07' => __('UPS Worldwide Express', 'laca'),
            '08' => __('UPS Worldwide Expedited', 'laca'),
            '11' => __('UPS Standard', 'laca'),
            '54' => __('UPS Worldwide Express Plus', 'laca'),
            '65' => __('UPS Worldwide Saver', 'laca'),
        ];

        return $map[$clean] ?? sprintf('UPS %s', $clean);
    }

    /**
     * Báo giá các dịch vụ UPS khả dụng cho gói hàng quốc tế (`POST api/rating/{version}/Shop`, timeout 6s).
     *
     * @return LixRate[]
     */
    public function quote(Package $package): array
    {
        if (!$this->isReady() || !$package->is_international() || UpsClient::isCircuitOpen()) {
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
        $shipper_no = ShopSettings::upsShipperNumber();
        $weight_kg = max(0.1, ceil(($package->weight_g / 1000) * 10) / 10);

        $shipper_address = $this->buildAddress(
            $shipper['address_1'],
            $shipper['address_2'],
            $shipper['city'],
            $shipper['state'],
            $shipper['postcode'],
            $shipper['country']
        );

        $receiver_address = $this->buildAddress(
            $package->to_address !== '' ? $package->to_address : $package->to_city,
            $package->to_address_2,
            $package->to_city,
            $package->to_state,
            $package->to_postcode,
            $package->to_country
        );

        $shipment_node = [
            'Shipper'          => [
                'Name'          => mb_substr($shipper['company'], 0, 35),
                'ShipperNumber' => $shipper_no,
                'Address'       => $shipper_address,
            ],
            'ShipTo'           => [
                'Name'    => mb_substr($package->to_name !== '' ? $package->to_name : 'Customer', 0, 35),
                'Address' => $receiver_address,
            ],
            'ShipFrom'         => [
                'Name'    => mb_substr($shipper['company'], 0, 35),
                'Address' => $shipper_address,
            ],
            'PaymentDetails'   => [
                'ShipmentCharge' => [
                    [
                        'Type'        => '01',
                        'BillShipper' => [
                            'AccountNumber' => $shipper_no,
                        ],
                    ],
                ],
            ],
            'InvoiceLineTotal' => [
                'CurrencyCode'  => 'USD',
                'MonetaryValue' => number_format($declared_usd, 2, '.', ''),
            ],
            'Package'          => [
                [
                    'PackagingType' => [
                        'Code' => '02',
                    ],
                    'Dimensions'    => [
                        'UnitOfMeasurement' => ['Code' => 'CM'],
                        'Length'            => (string) max(1, $package->length_cm),
                        'Width'             => (string) max(1, $package->width_cm),
                        'Height'            => (string) max(1, $package->height_cm),
                    ],
                    'PackageWeight' => [
                        'UnitOfMeasurement' => ['Code' => 'KGS'],
                        'Weight'            => number_format($weight_kg, 1, '.', ''),
                    ],
                ],
            ],
        ];

        $use_negotiated = ShopSettings::isUpsNegotiated();
        if ($use_negotiated) {
            $shipment_node['ShipmentRatingOptions'] = [
                'NegotiatedRatesIndicator' => '',
            ];
        }

        $body = [
            'RateRequest' => [
                'Request'  => [
                    'RequestOption' => 'Shop',
                ],
                'Shipment' => $shipment_node,
            ],
        ];

        try {
            $res = UpsClient::request(
                'POST',
                'api/rating/' . UpsClient::apiVersion() . '/Shop',
                $body,
                6,
                false,
                true
            );
        } catch (Throwable $e) {
            return [];
        }

        $rated_list = UpsClient::asList($res['RateResponse']['RatedShipment'] ?? []);
        if (empty($rated_list)) {
            return [];
        }

        $allowed = ShopSettings::upsAllowedServices();
        $rates = [];

        foreach ($rated_list as $row) {
            if (!is_array($row)) {
                continue;
            }

            $code = strtoupper(trim((string) ($row['Service']['Code'] ?? '')));
            if ($code === '') {
                continue;
            }
            if (!empty($allowed) && !in_array($code, $allowed, true)) {
                continue;
            }

            $picked = $this->pickCharge($row, $use_negotiated);
            if ($picked === null) {
                continue;
            }

            $cost = Money::toStoreCurrency($picked['price'], $picked['currency']);
            if ($cost === null) {
                continue;
            }

            $eta_text = '';
            $days = absint($row['GuaranteedDelivery']['BusinessDaysInTransit'] ?? 0);
            if ($days > 0) {
                $eta_text = sprintf(
                    /* translators: %d: số ngày vận chuyển dự kiến */
                    _n('%d ngày làm việc', '%d ngày làm việc', $days, 'laca'),
                    $days
                );
            }

            $rates[] = new Rate(
                $this->id(),
                $code,
                self::serviceLabel($code),
                $cost,
                $eta_text
            );
        }

        return $rates;
    }

    /**
     * Tạo vận đơn UPS (`POST api/shipments/{version}/ship`, timeout 20s) kèm InternationalForms, nhãn GIF 4×6 và hoá đơn PDF.
     *
     * @throws RuntimeException Khi thiếu thông tin hải quan hoặc API UPS lỗi.
     */
    public function createShipment(WC_Order $order, Package $package, string $service_code): Shipment
    {
        if (!$package->is_international()) {
            throw new RuntimeException(__('UPS chỉ hỗ trợ đơn hàng giao quốc tế.', 'laca'));
        }

        $problems = PackageBuilder::customsProblems($package);
        if (!empty($problems)) {
            throw new RuntimeException(sprintf(
                /* translators: %s: danh sách thông tin hải quan còn thiếu */
                __('Chưa đủ thông tin hải quan: %s', 'laca'),
                implode(' ', $problems)
            ));
        }

        $clean_code = strtoupper(trim($service_code));
        if ($clean_code === '') {
            throw new RuntimeException(__('Vui lòng chọn gói dịch vụ UPS.', 'laca'));
        }

        $shipper = ShopSettings::intlShipper();
        $shipper_no = ShopSettings::upsShipperNumber();
        $incoterm = ShopSettings::intlIncoterm();
        $weight_kg = max(0.1, ceil(($package->weight_g / 1000) * 10) / 10);

        $products = [];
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
            $desc_en = mb_substr(trim((string) ($item['description_en'] ?? 'Roasted coffee')), 0, 35);
            if ($first_desc_en === '' && $desc_en !== '') {
                $first_desc_en = $desc_en;
            }

            $hs_code = trim((string) ($item['hs_code'] ?? '090121'));
            $origin = strtoupper(trim((string) ($item['origin_country'] ?? 'VN')));
            if (!preg_match('/^[A-Z]{2}$/', $origin)) {
                $origin = 'VN';
            }

            $products[] = [
                'Description'       => $desc_en,
                'CommodityCode'     => $hs_code,
                'OriginCountryCode' => $origin,
                'Unit'              => [
                    'Number'            => (string) $qty,
                    'Value'             => number_format($unit_usd, 2, '.', ''),
                    'UnitOfMeasurement' => ['Code' => 'PCS'],
                ],
                'ProductWeight'     => [
                    'UnitOfMeasurement' => ['Code' => 'KGS'],
                    'Weight'            => number_format($unit_weight_kg, 3, '.', ''),
                ],
            ];
        }

        if (empty($products)) {
            throw new RuntimeException(__('Đơn hàng không có sản phẩm hợp lệ để khai báo hải quan.', 'laca'));
        }

        $shipper_address = $this->buildAddress(
            $shipper['address_1'],
            $shipper['address_2'],
            $shipper['city'],
            $shipper['state'],
            $shipper['postcode'],
            $shipper['country']
        );

        $receiver_address = $this->buildAddress(
            $package->to_address,
            $package->to_address_2,
            $package->to_city,
            $package->to_state,
            $package->to_postcode,
            $package->to_country
        );

        $shipper_email = $shipper['email'] !== '' ? $shipper['email'] : sanitize_email((string) get_option('admin_email', ''));
        $shipper_attention = $shipper['contact'] !== '' ? $shipper['contact'] : $shipper['company'];

        $shipper_node = [
            'Name'          => mb_substr($shipper['company'], 0, 35),
            'AttentionName' => mb_substr($shipper_attention, 0, 35),
            'ShipperNumber' => $shipper_no,
            'Phone'         => ['Number' => mb_substr($shipper['phone'], 0, 15)],
            'EMailAddress'  => $shipper_email,
            'Address'       => $shipper_address,
        ];
        if ($shipper['tax_id'] !== '') {
            $shipper_node['TaxIdentificationNumber'] = mb_substr($shipper['tax_id'], 0, 15);
        }

        $receiver_name = $package->to_name !== '' ? $package->to_name : 'Customer';
        $receiver_company = $package->to_company !== '' ? $package->to_company : $receiver_name;
        $ship_to_node = [
            'Name'          => mb_substr($receiver_company, 0, 35),
            'AttentionName' => mb_substr($receiver_name, 0, 35),
            'Phone'         => ['Number' => mb_substr($package->to_phone, 0, 15)],
            'EMailAddress'  => $package->to_email,
            'Address'       => $receiver_address,
        ];

        $ship_from_node = [
            'Name'          => mb_substr($shipper['company'], 0, 35),
            'AttentionName' => mb_substr($shipper_attention, 0, 35),
            'Phone'         => ['Number' => mb_substr($shipper['phone'], 0, 15)],
            'Address'       => $shipper_address,
        ];

        $charges = [
            [
                'Type'        => '01',
                'BillShipper' => ['AccountNumber' => $shipper_no],
            ],
        ];
        if ($incoterm === 'DDP') {
            $charges[] = [
                'Type'        => '02',
                'BillShipper' => ['AccountNumber' => $shipper_no],
            ];
        }

        $invoice_number = class_exists(BankTransfer::class)
            ? BankTransfer::reference($order)
            : ('ORD' . $order->get_id());
        $goods_desc = mb_substr($first_desc_en !== '' ? $first_desc_en : 'Roasted coffee beans', 0, 50);

        $shipment_node = [
            'Description'            => $goods_desc,
            'Shipper'                => $shipper_node,
            'ShipTo'                 => $ship_to_node,
            'ShipFrom'               => $ship_from_node,
            'PaymentInformation'     => [
                'ShipmentCharge' => $charges,
            ],
            'Service'                => [
                'Code' => $clean_code,
            ],
            'ShipmentServiceOptions' => [
                'InternationalForms' => [
                    'FormType'        => '01',
                    'InvoiceNumber'   => mb_substr($invoice_number, 0, 35),
                    'InvoiceDate'     => wp_date('Ymd'),
                    'ReasonForExport' => 'SALE',
                    'CurrencyCode'    => 'USD',
                    'TermsOfShipment' => $incoterm,
                    'Product'         => $products,
                    'Contacts'        => [
                        'SoldTo' => $ship_to_node,
                    ],
                ],
            ],
            'Package'                => [
                [
                    'Description'   => mb_substr($goods_desc, 0, 35),
                    'Packaging'     => ['Code' => '02'],
                    'Dimensions'    => [
                        'UnitOfMeasurement' => ['Code' => 'CM'],
                        'Length'            => (string) max(1, $package->length_cm),
                        'Width'             => (string) max(1, $package->width_cm),
                        'Height'            => (string) max(1, $package->height_cm),
                    ],
                    'PackageWeight' => [
                        'UnitOfMeasurement' => ['Code' => 'KGS'],
                        'Weight'            => number_format($weight_kg, 1, '.', ''),
                    ],
                ],
            ],
        ];

        $use_negotiated = ShopSettings::isUpsNegotiated();
        if ($use_negotiated) {
            $shipment_node['ShipmentRatingOptions'] = [
                'NegotiatedRatesIndicator' => '',
            ];
        }

        $body = [
            'ShipmentRequest' => [
                'Request'            => [
                    'RequestOption' => 'nonvalidate',
                ],
                'Shipment'           => $shipment_node,
                'LabelSpecification' => [
                    'LabelImageFormat' => ['Code' => 'GIF'],
                    'LabelStockSize'   => [
                        'Height' => '6',
                        'Width'  => '4',
                    ],
                ],
            ],
        ];

        $res = UpsClient::request(
            'POST',
            'api/shipments/' . UpsClient::apiVersion() . '/ship',
            $body,
            20
        );

        $results = isset($res['ShipmentResponse']['ShipmentResults']) && is_array($res['ShipmentResponse']['ShipmentResults'])
            ? $res['ShipmentResponse']['ShipmentResults']
            : [];

        $shipment_id = sanitize_text_field((string) ($results['ShipmentIdentificationNumber'] ?? ''));
        $pkg_results = UpsClient::asList($results['PackageResults'] ?? []);
        $pkg0 = isset($pkg_results[0]) && is_array($pkg_results[0]) ? $pkg_results[0] : [];

        $tracking_no = sanitize_text_field((string) ($pkg0['TrackingNumber'] ?? ''));
        if ($tracking_no === '') {
            $tracking_no = $shipment_id;
        }
        if ($tracking_no === '') {
            throw new RuntimeException(__('UPS không trả về mã vận đơn.', 'laca'));
        }

        $picked_charge = $this->pickShipmentCharge($results, $use_negotiated);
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
                    __('Không thể quy đổi cước UPS (%1$s %2$s) sang tiền cửa hàng; tạm ghi nhận phí 0.', 'laca'),
                    (string) $raw_charge_price,
                    $raw_charge_currency
                ));
            }
        }

        $documents = $this->extractDocuments($pkg0, $results);

        $raw = [
            'shipment_id'     => $shipment_id !== '' ? $shipment_id : $tracking_no,
            'service'         => $clean_code,
            'incoterm'        => $incoterm,
            'charge_price'    => $raw_charge_price,
            'charge_currency' => $raw_charge_currency,
        ];

        return new Shipment(
            $this->id(),
            $tracking_no,
            $clean_code,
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
     * Chỉ được gọi khi đơn không có nhãn GIF lưu trong `_lix_ship_docs`.
     *
     * @throws RuntimeException
     */
    public function printUrl(Shipment $shipment): string
    {
        throw new RuntimeException(__('Không tìm thấy nhãn UPS đã lưu cho vận đơn này.', 'laca'));
    }

    /**
     * Huỷ vận đơn phía UPS (`DELETE api/shipments/{version}/void/cancel/{ShipmentIdentificationNumber}`).
     * Nếu UPS từ chối (vd kiện đã quét/lấy hàng) sẽ ném `RuntimeException` để giữ nguyên vận đơn.
     *
     * @throws RuntimeException
     */
    public function cancel(Shipment $shipment): bool
    {
        $void_id = isset($shipment->raw['shipment_id']) ? trim((string) $shipment->raw['shipment_id']) : '';
        if ($void_id === '') {
            $void_id = trim($shipment->tracking_no);
        }
        if ($void_id === '') {
            throw new RuntimeException(__('Thiếu mã vận đơn UPS để huỷ.', 'laca'));
        }

        $res = UpsClient::request(
            'DELETE',
            'api/shipments/' . UpsClient::apiVersion() . '/void/cancel/' . rawurlencode($void_id),
            null,
            10
        );

        $resp_status = $res['VoidShipmentResponse']['Response']['ResponseStatus'] ?? null;
        if (is_array($resp_status)) {
            $status_code = trim((string) ($resp_status['Code'] ?? ''));
            if ($status_code !== '' && $status_code !== '1') {
                $desc = sanitize_text_field((string) ($resp_status['Description'] ?? __('UPS từ chối huỷ vận đơn.', 'laca')));
                throw new RuntimeException($desc);
            }
        }

        return true;
    }

    /**
     * Truy vấn hành trình từ UPS Track API (`GET api/track/v1/details/{inquiryNumber}?locale=en_US`).
     *
     * @return LixTrackingEvent[]
     * @throws RuntimeException
     */
    public function track(string $tracking_no): array
    {
        $clean_tn = trim($tracking_no);
        if ($clean_tn === '') {
            throw new RuntimeException(__('Thiếu mã vận đơn UPS.', 'laca'));
        }

        $res = UpsClient::request(
            'GET',
            'api/track/v1/details/' . rawurlencode($clean_tn) . '?locale=en_US',
            null,
            10
        );

        $shipments = UpsClient::asList($res['trackResponse']['shipment'] ?? []);
        $packages = isset($shipments[0]['package']) ? UpsClient::asList($shipments[0]['package']) : [];
        $activities = isset($packages[0]['activity']) ? UpsClient::asList($packages[0]['activity']) : [];

        $tz = wp_timezone();
        $events = [];

        foreach ($activities as $act) {
            if (!is_array($act)) {
                continue;
            }

            $status_node = isset($act['status']) && is_array($act['status']) ? $act['status'] : [];
            $type = strtoupper(trim((string) ($status_node['type'] ?? '')));
            $raw_code = strtoupper(trim((string) ($status_node['code'] ?? '')));

            if ($type !== '' && isset(self::STATUS_MAP[$type])) {
                $status = self::STATUS_MAP[$type];
            } else {
                $status = TrackingEvent::STATUS_IN_TRANSIT;
                TrackingEvent::warnUnknownCode($this->id(), $type !== '' ? $type : $raw_code, $clean_tn);
            }

            $occurred_at = $this->parseEventTimestamp(
                (string) ($act['date'] ?? ''),
                (string) ($act['time'] ?? ''),
                $tz
            );

            $desc = sanitize_text_field((string) ($status_node['description'] ?? ''));
            $addr = isset($act['location']['address']) && is_array($act['location']['address'])
                ? $act['location']['address']
                : [];
            $loc_parts = array_filter([
                sanitize_text_field((string) ($addr['city'] ?? '')),
                strtoupper(sanitize_text_field((string) ($addr['countryCode'] ?? ''))),
            ], static fn (string $v): bool => $v !== '');
            $loc_str = implode(', ', $loc_parts);

            if ($loc_str !== '') {
                $desc = $desc !== '' ? ($desc . ' – ' . $loc_str) : $loc_str;
            }

            $events[] = new TrackingEvent(
                $clean_tn,
                $status,
                $occurred_at,
                $desc,
                $type !== '' ? $type : $raw_code
            );
        }

        return $events;
    }

    public function trackingUrl(string $tracking_no): string
    {
        return CarrierRegistry::trackingUrl($this->id(), $tracking_no);
    }

    /**
     * Dựng đối tượng `Address` chuẩn UPS (giới hạn 35 ký tự mỗi dòng `AddressLine`).
     *
     * @return array<string, mixed>
     */
    private function buildAddress(
        string $line1,
        string $line2,
        string $city,
        string $state,
        string $postcode,
        string $country
    ): array {
        $lines = [mb_substr(trim($line1), 0, 35)];
        if (trim($line2) !== '') {
            $lines[] = mb_substr(trim($line2), 0, 35);
        }

        $addr = [
            'AddressLine' => $lines,
            'City'        => mb_substr(trim($city), 0, 30),
            'PostalCode'  => mb_substr(trim($postcode), 0, 15),
            'CountryCode' => strtoupper(trim($country)),
        ];

        $clean_state = mb_substr(trim($state), 0, 5);
        if ($clean_state !== '') {
            $addr['StateProvinceCode'] = $clean_state;
        }

        return $addr;
    }

    /**
     * Chọn mức cước từ `RatedShipment` (ưu tiên `NegotiatedRateCharges.TotalCharge` nếu bật negotiated và có giá).
     *
     * @param array<string, mixed> $row
     * @return array{price: float, currency: string}|null
     */
    private function pickCharge(array $row, bool $use_negotiated): ?array
    {
        if ($use_negotiated && isset($row['NegotiatedRateCharges']['TotalCharge']) && is_array($row['NegotiatedRateCharges']['TotalCharge'])) {
            $neg = $this->parseMonetary($row['NegotiatedRateCharges']['TotalCharge']);
            if ($neg !== null) {
                return $neg;
            }
        }

        if (isset($row['TotalCharges']) && is_array($row['TotalCharges'])) {
            return $this->parseMonetary($row['TotalCharges']);
        }

        return null;
    }

    /**
     * Chọn mức cước từ `ShipmentResults` sau khi tạo vận đơn.
     *
     * @param array<string, mixed> $results
     * @return array{price: float, currency: string}|null
     */
    private function pickShipmentCharge(array $results, bool $use_negotiated): ?array
    {
        if ($use_negotiated && isset($results['NegotiatedRateCharges']['TotalCharge']) && is_array($results['NegotiatedRateCharges']['TotalCharge'])) {
            $neg = $this->parseMonetary($results['NegotiatedRateCharges']['TotalCharge']);
            if ($neg !== null) {
                return $neg;
            }
        }

        if (isset($results['ShipmentCharges']['TotalCharges']) && is_array($results['ShipmentCharges']['TotalCharges'])) {
            return $this->parseMonetary($results['ShipmentCharges']['TotalCharges']);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $node
     * @return array{price: float, currency: string}|null
     */
    private function parseMonetary(array $node): ?array
    {
        $currency = strtoupper(trim((string) ($node['CurrencyCode'] ?? '')));
        $price = isset($node['MonetaryValue']) ? (float) $node['MonetaryValue'] : 0.0;
        if ($currency === '' || $price <= 0) {
            return null;
        }

        return [
            'price'    => $price,
            'currency' => $currency,
        ];
    }

    /**
     * Rút trích nhãn vận đơn (GIF/PNG/PDF) và hoá đơn thương mại (PDF) từ `ShipmentResults`.
     *
     * @param array<string, mixed> $pkg0
     * @param array<string, mixed> $results
     * @return array<int, array{type: string, mime: string, content_base64: string}>
     */
    private function extractDocuments(array $pkg0, array $results): array
    {
        $docs = [];
        $mime_map = [
            'GIF' => 'image/gif',
            'PNG' => 'image/png',
            'PDF' => 'application/pdf',
        ];

        $label_node = isset($pkg0['ShippingLabel']) && is_array($pkg0['ShippingLabel']) ? $pkg0['ShippingLabel'] : [];
        $label_b64 = is_string($label_node['GraphicImage'] ?? null) ? trim($label_node['GraphicImage']) : '';
        if ($label_b64 !== '') {
            $fmt = strtoupper(trim((string) ($label_node['ImageFormat']['Code'] ?? 'GIF')));
            $docs[] = [
                'type'           => 'label',
                'mime'           => $mime_map[$fmt] ?? 'image/gif',
                'content_base64' => $label_b64,
            ];
        }

        $forms = UpsClient::asList($results['Form'] ?? []);
        foreach ($forms as $form) {
            if (!is_array($form) || !isset($form['Image']) || !is_array($form['Image'])) {
                continue;
            }
            $inv_b64 = is_string($form['Image']['GraphicImage'] ?? null) ? trim($form['Image']['GraphicImage']) : '';
            if ($inv_b64 === '') {
                continue;
            }
            $fmt = strtoupper(trim((string) ($form['Image']['ImageFormat']['Code'] ?? 'PDF')));
            $docs[] = [
                'type'           => 'invoice',
                'mime'           => $mime_map[$fmt] ?? 'application/pdf',
                'content_base64' => $inv_b64,
            ];
            break;
        }

        return $docs;
    }

    /**
     * Phân tích `date` (`Ymd`) + `time` (`His`) từ UPS Track API theo `wp_timezone()` (không có offset múi giờ).
     */
    private function parseEventTimestamp(string $date, string $time, DateTimeZone $tz): int
    {
        $clean_date = (string) preg_replace('/\D/', '', $date);
        $clean_time = (string) preg_replace('/\D/', '', $time);
        if (strlen($clean_date) !== 8) {
            return time();
        }

        if (strlen($clean_time) === 6) {
            $dt = DateTimeImmutable::createFromFormat('YmdHis', $clean_date . $clean_time, $tz);
            if ($dt instanceof DateTimeImmutable) {
                return $dt->getTimestamp();
            }
        }

        $dt = DateTimeImmutable::createFromFormat('YmdHis', $clean_date . '000000', $tz);

        return $dt instanceof DateTimeImmutable ? $dt->getTimestamp() : time();
    }
}
