<?php

/**
 * Interface chuẩn cho mọi hãng vận chuyển tích hợp API (GHN, VTP, DHL, UPS…).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Contracts;

use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Shipping\DTO\Shipment;
use WC_Order;
use WP_REST_Request;

if (!defined('ABSPATH')) {
    exit;
}

interface Carrier
{
    public function id(): string;

    public function label(): string;

    public function isReady(): bool;

    /**
     * Hãng có hỗ trợ chủ động truy vấn hành trình định kỳ (`track()`) hay không.
     */
    public function supportsPolling(): bool;

    /**
     * Hãng có hỗ trợ nhận webhook đẩy trạng thái hành trình hay không.
     */
    public function supportsWebhook(): bool;

    /**
     * Xác thực request webhook gửi về từ hãng (dùng `hash_equals` với secret của hãng).
     */
    public function authorizeWebhook(WP_REST_Request $request): bool;

    /**
     * Phân tích payload webhook thành mã vận đơn, mã tham chiếu đơn (nếu có) và danh sách mốc hành trình.
     *
     * @param array<string, mixed> $payload
     * @return array{tracking_no: string, reference: ?string, events: LixTrackingEvent[]}
     * @throws RuntimeException Khi cần gọi ngược API mà gặp lỗi để trả HTTP 500 cho hãng gửi lại.
     */
    public function eventsFromWebhook(array $payload): array;

    /**
     * Báo giá các dịch vụ vận chuyển cho gói hàng.
     *
     * @return LixRate[]
     */
    public function quote(Package $package): array;

    /**
     * Tạo vận đơn thật phía hãng; ném `RuntimeException` với thông điệp đã dịch khi lỗi.
     *
     * @throws RuntimeException
     */
    public function createShipment(WC_Order $order, Package $package, string $service_code): Shipment;

    /**
     * Sinh URL in nhãn vận đơn (không lưu token hết hạn vào meta).
     *
     * @throws RuntimeException
     */
    public function printUrl(Shipment $shipment): string;

    /**
     * Huỷ vận đơn phía hãng.
     *
     * @throws RuntimeException
     */
    public function cancel(Shipment $shipment): bool;

    /**
     * Truy vấn danh sách mốc hành trình từ hãng.
     *
     * @return LixTrackingEvent[]
     * @throws RuntimeException
     */
    public function track(string $tracking_no): array;

    /**
     * Link trang tra cứu hành trình công khai của hãng.
     */
    public function trackingUrl(string $tracking_no): string;
}
