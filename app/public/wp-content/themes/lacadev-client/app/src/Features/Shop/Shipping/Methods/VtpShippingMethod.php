<?php

/**
 * Phương thức vận chuyển Viettel Post cho WooCommerce Shipping Zones (`lix_viettelpost`).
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

class VtpShippingMethod extends ApiShippingMethod
{
    /** @deprecated Dùng self::methodId() hoặc Names::method('viettelpost'). */
    public const METHOD_ID = Names::METHODS['viettelpost'];

    public static function methodId(): string
    {
        return Names::method('viettelpost');
    }

    protected function carrierId(): string
    {
        return 'viettelpost';
    }

    protected function defaultTitle(): string
    {
        return 'Viettel Post';
    }

    protected function defaultDescription(): string
    {
        return __('Tính phí vận chuyển tự động qua API Viettel Post, có phí dự phòng khi API gián đoạn.', 'laca');
    }

    protected function fallbackDescription(): string
    {
        return __('Áp dụng khi API Viettel Post lỗi hoặc quá thời gian chờ để không chặn khách đặt hàng.', 'laca');
    }

    protected function isSandbox(): bool
    {
        return ShopSettings::isVtpSandbox();
    }
}
