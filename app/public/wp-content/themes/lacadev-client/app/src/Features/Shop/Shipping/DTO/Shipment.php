<?php

/**
 * DTO vận đơn gắn trên đơn hàng (API hoặc nhập mã tay).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\DTO;

if (!defined('ABSPATH')) {
    exit;
}

final class Shipment
{
    public string $carrier;
    public string $tracking_no;
    public string $service_code;
    public int $cost;
    public ?string $label_url;
    public int $created_at;
    public bool $manual;
    /**
     * Dữ liệu bổ sung không chứa thông tin cá nhân của khách.
     *
     * @var array<string, mixed>
     */
    public array $raw;
    public ?int $cancelled_at;
    /**
     * Chứng từ đính kèm (nhãn PDF, hoá đơn thương mại) — KHÔNG tuần tự hoá vào `toArray()` / `_lix_shipments`.
     * Lưu riêng tại `_lix_ship_docs` qua `LixShipmentService::saveDocuments()`.
     *
     * @var array<int, array{type: string, mime: string, content_base64: string}>
     */
    public array $documents;

    /**
     * @param array<string, mixed>                                                  $raw
     * @param array<int, array{type: string, mime: string, content_base64: string}> $documents
     */
    public function __construct(
        string $carrier,
        string $tracking_no,
        string $service_code = '',
        int $cost = 0,
        ?string $label_url = null,
        int $created_at = 0,
        bool $manual = false,
        array $raw = [],
        ?int $cancelled_at = null,
        array $documents = []
    ) {
        $this->carrier = $carrier;
        $this->tracking_no = $tracking_no;
        $this->service_code = $service_code;
        $this->cost = max(0, $cost);
        $this->label_url = $label_url;
        $this->created_at = $created_at > 0 ? $created_at : time();
        $this->manual = $manual;
        $this->raw = $raw;
        $this->cancelled_at = $cancelled_at;
        $this->documents = $documents;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null && $this->cancelled_at > 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'carrier'      => $this->carrier,
            'tracking_no'  => $this->tracking_no,
            'service_code' => $this->service_code,
            'cost'         => $this->cost,
            'label_url'    => $this->label_url,
            'created_at'   => $this->created_at,
            'manual'       => $this->manual,
            'raw'          => $this->raw,
            'cancelled_at' => $this->cancelled_at,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['carrier'] ?? ''),
            (string) ($data['tracking_no'] ?? ''),
            (string) ($data['service_code'] ?? ''),
            (int) ($data['cost'] ?? 0),
            isset($data['label_url']) && is_string($data['label_url']) && $data['label_url'] !== '' ? $data['label_url'] : null,
            (int) ($data['created_at'] ?? 0),
            !empty($data['manual']),
            isset($data['raw']) && is_array($data['raw']) ? $data['raw'] : [],
            isset($data['cancelled_at']) && $data['cancelled_at'] !== null ? (int) $data['cancelled_at'] : null
        );
    }
}
