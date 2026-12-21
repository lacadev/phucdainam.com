<?php

/**
 * DTO mốc hành trình vận chuyển chuẩn hoá.
 *
 * Trạng thái chuẩn: `created|picked|in_transit|exception|delivered|failed|returned|cancelled`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\DTO;

use App\Features\Shop\Support\Names;

if (!defined('ABSPATH')) {
    exit;
}

final class TrackingEvent
{
    public const STATUS_CREATED = 'created';
    public const STATUS_PICKED = 'picked';
    public const STATUS_IN_TRANSIT = 'in_transit';
    public const STATUS_EXCEPTION = 'exception';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';
    public const STATUS_RETURNED = 'returned';
    public const STATUS_CANCELLED = 'cancelled';

    public string $tracking_no;
    public string $status;
    public int $occurred_at;
    public string $description;
    public string $raw_status;

    public function __construct(
        string $tracking_no,
        string $status,
        int $occurred_at,
        string $description,
        string $raw_status
    ) {
        $this->tracking_no = $tracking_no;
        $this->status = $status;
        $this->occurred_at = $occurred_at > 0 ? $occurred_at : time();
        $this->description = $description;
        $this->raw_status = $raw_status;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tracking_no' => $this->tracking_no,
            'status'      => $this->status,
            'occurred_at' => $this->occurred_at,
            'description' => $this->description,
            'raw_status'  => $this->raw_status,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['tracking_no'] ?? ''),
            (string) ($data['status'] ?? self::STATUS_CREATED),
            (int) ($data['occurred_at'] ?? 0),
            (string) ($data['description'] ?? ''),
            (string) ($data['raw_status'] ?? '')
        );
    }

    /**
     * Nhãn hiển thị đã dịch cho 8 trạng thái vận chuyển chuẩn hoá (dùng chung cho admin & phía khách).
     */
    public static function statusLabel(string $status): string
    {
        $map = [
            self::STATUS_CREATED    => __('Đã tạo đơn', 'laca'),
            self::STATUS_PICKED     => __('Đã lấy hàng', 'laca'),
            self::STATUS_IN_TRANSIT => __('Đang giao hàng', 'laca'),
            self::STATUS_EXCEPTION  => __('Đang xử lý sự cố (chậm/giữ hàng)', 'laca'),
            self::STATUS_DELIVERED  => __('Đã giao thành công', 'laca'),
            self::STATUS_FAILED     => __('Giao thất bại / Đang hoàn', 'laca'),
            self::STATUS_RETURNED   => __('Đã hoàn về', 'laca'),
            self::STATUS_CANCELLED  => __('Đã huỷ', 'laca'),
        ];

        return $map[$status] ?? $status;
    }

    /**
     * Key transient giới hạn log cảnh báo mã tracking lạ (1 lần/hãng/mã/ngày).
     */
    public static function unknownCodeTransientKey(string $carrier, string $code): string
    {
        return Names::optionPrefix('trk_unk_') . md5(strtolower(trim($carrier)) . '|' . strtoupper(trim($code)));
    }

    /**
     * Ghi cảnh báo mã trạng thái tracking chưa biết vào `lix-shop` tối đa 1 lần/hãng/mã/ngày.
     *
     * @return bool `true` nếu đã ghi log lần này, `false` nếu đã log trong 24 giờ qua.
     */
    public static function warnUnknownCode(string $carrier, string $code, string $tracking_no): bool
    {
        $clean_carrier = strtolower(trim($carrier));
        $clean_code = strtoupper(trim($code));
        $key = self::unknownCodeTransientKey($clean_carrier, $clean_code);

        if (get_transient($key)) {
            return false;
        }

        set_transient($key, 1, DAY_IN_SECONDS);

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning(
                sprintf(
                    'Unknown %s tracking status code "%s" for %s; defaulting to in_transit.',
                    $clean_carrier,
                    $clean_code,
                    trim($tracking_no)
                ),
                ['source' => 'lix-shop']
            );
        }

        return true;
    }
}
