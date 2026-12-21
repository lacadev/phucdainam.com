<?php

/**
 * Phương thức vận chuyển quốc tế DHL Express cho WooCommerce Shipping Zones (`lix_dhl`).
 *
 * Kế thừa toàn bộ logic kiểm tra đích quốc tế, danh sách quốc gia chặn, cache 30 phút,
 * phí dự phòng mặc định rỗng và ngưỡng `free_over` từ `LixApiShippingMethod`.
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

class DhlShippingMethod extends ApiShippingMethod
{
    /** @deprecated Dùng self::methodId() hoặc Names::method('dhl'). */
    public const METHOD_ID = Names::METHODS['dhl'];

    public static function methodId(): string
    {
        return Names::method('dhl');
    }

    protected function scope(): string
    {
        return 'international';
    }

    protected function carrierId(): string
    {
        return 'dhl';
    }

    protected function defaultTitle(): string
    {
        return 'DHL Express';
    }

    protected function defaultDescription(): string
    {
        return __('Tính phí vận chuyển quốc tế tự động qua MyDHL API (DHL Express), quy đổi theo tỷ giá VND/USD và phụ phí dự phòng.', 'laca');
    }

    protected function isSandbox(): bool
    {
        return ShopSettings::isDhlSandbox();
    }
}
