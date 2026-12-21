<?php

/**
 * Phương thức vận chuyển quốc tế UPS cho WooCommerce Shipping Zones (`lix_ups`).
 *
 * Kế thừa toàn bộ logic kiểm tra đích quốc tế, danh sách quốc gia chặn, cache 30 phút
 * (+ negative-cache 5 phút), phí dự phòng mặc định rỗng và ngưỡng `free_over` từ `LixApiShippingMethod`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Methods;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists(ApiShippingMethod::class)) {
    return;
}

class UpsShippingMethod extends ApiShippingMethod
{
    /** @deprecated Dùng self::methodId() hoặc Names::method('ups'). */
    public const METHOD_ID = Names::METHODS['ups'];

    public static function methodId(): string
    {
        return Names::method('ups');
    }

    protected function scope(): string
    {
        return 'international';
    }

    protected function carrierId(): string
    {
        return 'ups';
    }

    protected function defaultTitle(): string
    {
        return 'UPS';
    }

    protected function defaultDescription(): string
    {
        return __('Tính phí vận chuyển quốc tế tự động qua UPS REST API (OAuth2), quy đổi theo tỷ giá VND/USD và phụ phí dự phòng.', 'laca');
    }

    protected function isSandbox(): bool
    {
        return ShopSettings::isUpsSandbox();
    }
}
