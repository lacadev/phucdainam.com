<?php

/**
 * Danh bạ hãng vận chuyển (API & nhập tay) và mẫu link tra cứu hành trình.
 *
 * Mẫu URL mở qua filter `lix_shipping_tracking_url_templates` để chỉnh sửa
 * không cần đụng code khi hãng đổi đường dẫn.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

use App\Features\Shop\Shipping\Carriers\DhlCarrier;
use App\Features\Shop\Shipping\Carriers\GhnCarrier;
use App\Features\Shop\Shipping\Carriers\UpsCarrier;
use App\Features\Shop\Shipping\Carriers\VtpCarrier;
use App\Features\Shop\Shipping\Contracts\Carrier;

if (!defined('ABSPATH')) {
    exit;
}

class CarrierRegistry
{
    /**
     * @var array<string, LixCarrier>|null
     */
    private static ?array $apiCarriers = null;

    /**
     * Danh sách hãng tích hợp API hiện có.
     *
     * @return array<string, LixCarrier>
     */
    public static function apiCarriers(): array
    {
        if (self::$apiCarriers === null) {
            self::$apiCarriers = [];
            if (class_exists(GhnCarrier::class)) {
                $ghn = new GhnCarrier();
                self::$apiCarriers[$ghn->id()] = $ghn;
            }
            if (class_exists(VtpCarrier::class)) {
                $vtp = new VtpCarrier();
                self::$apiCarriers[$vtp->id()] = $vtp;
            }
            if (class_exists(DhlCarrier::class)) {
                $dhl = new DhlCarrier();
                self::$apiCarriers[$dhl->id()] = $dhl;
            }
            if (class_exists(UpsCarrier::class)) {
                $ups = new UpsCarrier();
                self::$apiCarriers[$ups->id()] = $ups;
            }
        }

        return self::$apiCarriers;
    }

    /**
     * Lấy instance carrier API theo mã hãng (trả null nếu chưa tích hợp API).
     */
    public static function getApiCarrier(string $carrier_id): ?Carrier
    {
        $carriers = self::apiCarriers();

        return $carriers[$carrier_id] ?? null;
    }

    /**
     * Danh sách hãng hỗ trợ nhập mã vận đơn tay trong metabox admin.
     *
     * @return array<string, string>
     */
    public static function manualCarriers(): array
    {
        return [
            'ghn'         => 'GHN',
            'viettelpost' => 'Viettel Post',
            'vnpost'      => 'VNPost',
            'dhl'         => 'DHL Express',
            'ups'         => 'UPS',
            'other'       => __('Khác', 'laca'),
        ];
    }

    /**
     * Tên hiển thị của một hãng vận chuyển.
     */
    public static function label(string $carrier_id): string
    {
        $manual = self::manualCarriers();
        if (isset($manual[$carrier_id])) {
            return $manual[$carrier_id];
        }

        $api = self::getApiCarrier($carrier_id);

        return $api ? $api->label() : strtoupper($carrier_id);
    }

    /**
     * Bảng mẫu URL tra cứu theo từng hãng (mở filter `lix_shipping_tracking_url_templates`).
     *
     * @return array<string, string>
     */
    public static function trackingUrlTemplates(): array
    {
        $defaults = [
            'ghn'         => 'https://donhang.ghn.vn/?order_code=%s',
            'viettelpost' => 'https://viettelpost.com.vn/tra-cuu-hanh-trinh-don/?code=%s',
            // VNPost đã bỏ trang /tra-cuu-hanh-trinh/buu-pham (404), chuyển về trang tra cứu mới trên vnpost.vn.
            'vnpost'      => 'https://vnpost.vn/vi/ca-nhan/chuyen-phat/chuyen-phat-trong-nuoc#!?tab=tra-cuu-hanh-trinh',
            'dhl'         => 'https://www.dhl.com/vn-en/home/tracking.html?tracking-id=%s',
            'ups'         => 'https://www.ups.com/track?tracknum=%s',
            'other'       => '',
        ];

        $templates = apply_filters('lix_shipping_tracking_url_templates', $defaults);

        return is_array($templates) ? $templates : $defaults;
    }

    /**
     * Dựng URL tra cứu hành trình cho 1 hãng + mã vận đơn (rỗng nếu hãng không có link).
     */
    public static function trackingUrl(string $carrier_id, string $tracking_no): string
    {
        $tracking_no = trim($tracking_no);
        if ($tracking_no === '') {
            return '';
        }

        $templates = self::trackingUrlTemplates();
        $template = isset($templates[$carrier_id]) ? (string) $templates[$carrier_id] : '';
        if ($template === '') {
            return '';
        }

        if (strpos($template, '%s') !== false) {
            return sprintf($template, rawurlencode($tracking_no));
        }

        return $template;
    }
}
