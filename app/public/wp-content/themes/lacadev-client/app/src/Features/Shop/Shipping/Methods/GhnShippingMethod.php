<?php

/**
 * Phương thức vận chuyển GHN cho WooCommerce Shipping Zones (`lix_ghn`).
 *
 * Kế thừa toàn bộ logic tính phí/cache/fallback/`free_over` từ `LixApiShippingMethod`.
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

class GhnShippingMethod extends ApiShippingMethod
{
    /** @deprecated Dùng self::methodId() hoặc Names::method('ghn'). */
    public const METHOD_ID = Names::METHODS['ghn'];

    public static function methodId(): string
    {
        return Names::method('ghn');
    }

    protected function carrierId(): string
    {
        return 'ghn';
    }

    protected function defaultTitle(): string
    {
        return __('Giao hàng nhanh (GHN)', 'laca');
    }

    protected function defaultDescription(): string
    {
        return __('Tính phí vận chuyển tự động qua API Giao Hàng Nhanh (GHN), có phí dự phòng khi API gián đoạn.', 'laca');
    }

    protected function fallbackDescription(): string
    {
        return __('Áp dụng khi API GHN lỗi hoặc quá thời gian chờ để không chặn khách đặt hàng.', 'laca');
    }

    protected function isSandbox(): bool
    {
        return ShopSettings::isGhnSandbox();
    }
}
