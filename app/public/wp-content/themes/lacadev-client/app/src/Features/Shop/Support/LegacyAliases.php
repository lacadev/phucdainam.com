<?php

/**
 * Bản đồ alias tương thích ngược (`Lix*` → `App\Features\Shop\*`).
 *
 * Alias giúp template/helper của child theme và các script kiểm thử cũ tiếp tục chạy
 * bình thường sau khi module Shop chuyển sang parent (GĐ2A); sẽ được gỡ sau GĐ3.
 *
 * @package LacaDev
 */

namespace App\Features\Shop\Support;

use App\Features\Shop\Checkout\PaypalFee;
use App\Features\Shop\Checkout\PaypalUsd;
use App\Features\Shop\Order\OrderLocale;
use App\Features\Shop\Order\OrderStatuses;
use App\Features\Shop\Order\OrderTrackingGuard;
use App\Features\Shop\Order\UnpaidCanceller;
use App\Features\Shop\Payment\BankTransfer;
use App\Features\Shop\Payment\SepayWebhook;
use App\Features\Shop\Shipping\Admin\ShippingMetaBox;
use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Carriers\DhlCarrier;
use App\Features\Shop\Shipping\Carriers\DhlClient;
use App\Features\Shop\Shipping\Carriers\GhnAddress;
use App\Features\Shop\Shipping\Carriers\GhnCarrier;
use App\Features\Shop\Shipping\Carriers\UpsCarrier;
use App\Features\Shop\Shipping\Carriers\UpsClient;
use App\Features\Shop\Shipping\Carriers\VtpAddress;
use App\Features\Shop\Shipping\Carriers\VtpCarrier;
use App\Features\Shop\Shipping\Carriers\VtpClient;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Package;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\DTO\Shipment;
use App\Features\Shop\Shipping\DTO\TrackingEvent;
use App\Features\Shop\Shipping\Emails\EmailShipped;
use App\Features\Shop\Shipping\Front\OrderTracking;
use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Shipping\Methods\ApiShippingMethod;
use App\Features\Shop\Shipping\Methods\DhlShippingMethod;
use App\Features\Shop\Shipping\Methods\GhnShippingMethod;
use App\Features\Shop\Shipping\Methods\UpsShippingMethod;
use App\Features\Shop\Shipping\Methods\VtpShippingMethod;
use App\Features\Shop\Shipping\PackageBuilder;
use App\Features\Shop\Shipping\ShipmentService;
use App\Features\Shop\Shipping\ShippingWebhook;
use App\Features\Shop\Shipping\VnAddressFields;

if (!defined('ABSPATH')) {
    exit;
}

class LegacyAliases
{
    /**
     * Đủ 43 class/interface cũ (`Lix*`) → FQCN mới dưới `App\Features\Shop\`.
     *
     * @var array<string, class-string>
     */
    public const MAP = [
        // Support (7)
        'LixMoney'             => Money::class,
        'LixOrderLock'         => OrderLock::class,
        'LixShopGuide'         => ShopGuide::class,
        'LixShopHealth'        => ShopHealth::class,
        'LixShopHealthAjax'    => ShopHealthAjax::class,
        'LixShopHealthPage'    => ShopHealthPage::class,
        'LixShopSettings'      => ShopSettings::class,

        // Order (4)
        'LixOrderLocale'        => OrderLocale::class,
        'LixOrderStatuses'      => OrderStatuses::class,
        'LixOrderTrackingGuard' => OrderTrackingGuard::class,
        'LixUnpaidCanceller'    => UnpaidCanceller::class,

        // Checkout & Payment (4)
        'LixPaypalFee'    => PaypalFee::class,
        'LixPaypalUsd'    => PaypalUsd::class,
        'LixBankTransfer' => BankTransfer::class,
        'LixSepayWebhook' => SepayWebhook::class,

        // Shipping Core & DTOs & Contracts (11)
        'LixHttp'            => Http::class,
        'LixPackage'         => Package::class,
        'LixRate'            => Rate::class,
        'LixShipment'        => Shipment::class,
        'LixTrackingEvent'   => TrackingEvent::class,
        'LixCarrier'         => Carrier::class,
        'LixCarrierRegistry' => CarrierRegistry::class,
        'LixPackageBuilder'  => PackageBuilder::class,
        'LixVnAddressFields' => VnAddressFields::class,
        'LixShipmentService' => ShipmentService::class,
        'LixShippingWebhook' => ShippingWebhook::class,

        // Shipping Carriers (9)
        'LixGhnAddress' => GhnAddress::class,
        'LixGhnCarrier' => GhnCarrier::class,
        'LixVtpClient'  => VtpClient::class,
        'LixVtpAddress' => VtpAddress::class,
        'LixVtpCarrier' => VtpCarrier::class,
        'LixDhlClient'  => DhlClient::class,
        'LixDhlCarrier' => DhlCarrier::class,
        'LixUpsClient'  => UpsClient::class,
        'LixUpsCarrier' => UpsCarrier::class,

        // Shipping Admin, Front, Methods, Emails (8)
        'LixShippingMetaBox'    => ShippingMetaBox::class,
        'LixOrderTracking'      => OrderTracking::class,
        'LixApiShippingMethod'  => ApiShippingMethod::class,
        'LixGhnShippingMethod'  => GhnShippingMethod::class,
        'LixVtpShippingMethod'  => VtpShippingMethod::class,
        'LixDhlShippingMethod'  => DhlShippingMethod::class,
        'LixUpsShippingMethod'  => UpsShippingMethod::class,
        'LixEmailShipped'       => EmailShipped::class,
    ];

    /**
     * Các class phụ thuộc lớp cha WC nạp trễ (`WC_Shipping_Method`, `WC_Email`):
     * không ép `class_alias` ở thời điểm `boot()` trước khi WC nạp lớp cha,
     * mà đăng ký qua autoloader và khi filter WC tương ứng chạy.
     *
     * @var string[]
     */
    private const LAZY_WC_ALIASES = [
        'LixApiShippingMethod',
        'LixGhnShippingMethod',
        'LixVtpShippingMethod',
        'LixDhlShippingMethod',
        'LixUpsShippingMethod',
        'LixEmailShipped',
    ];

    private static bool $registered = false;

    /**
     * Đăng ký alias cho toàn bộ 43 class/interface cũ (an toàn, chỉ chạy 1 lần).
     */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        spl_autoload_register([self::class, 'autoload']);

        foreach (self::MAP as $old => $new) {
            if (in_array($old, self::LAZY_WC_ALIASES, true)) {
                continue;
            }
            self::aliasOne($old, $new);
        }
    }

    /**
     * Đăng ký nhóm alias phương thức vận chuyển (gọi khi `WC_Shipping_Method` đã nạp).
     */
    public static function registerShippingAliases(): void
    {
        foreach (self::LAZY_WC_ALIASES as $old) {
            if ($old !== 'LixEmailShipped' && isset(self::MAP[$old])) {
                self::aliasOne($old, self::MAP[$old]);
            }
        }
    }

    /**
     * Đăng ký alias email vận chuyển (gọi khi `WC_Email` đã nạp).
     */
    public static function registerEmailAliases(): void
    {
        if (isset(self::MAP['LixEmailShipped'])) {
            self::aliasOne('LixEmailShipped', self::MAP['LixEmailShipped']);
        }
    }

    /**
     * Autoloader cho các tên `Lix*` cũ (kể cả nhóm phụ thuộc `WC_Shipping_Method` / `WC_Email`).
     */
    public static function autoload(string $class): void
    {
        if (!isset(self::MAP[$class])) {
            return;
        }

        // Đảm bảo lớp cha WC đã được nạp trước khi tạo alias cho shipping method / email.
        if ($class === 'LixEmailShipped' && !class_exists('WC_Email', false) && function_exists('WC')) {
            WC()->mailer();
        } elseif (
            in_array($class, self::LAZY_WC_ALIASES, true)
            && $class !== 'LixEmailShipped'
            && !class_exists('WC_Shipping_Method', false)
            && function_exists('WC')
        ) {
            WC()->shipping();
        }

        self::aliasOne($class, self::MAP[$class]);
    }

    private static function aliasOne(string $old, string $new): void
    {
        if (class_exists($old, false) || interface_exists($old, false)) {
            return;
        }

        if (class_exists($new) || interface_exists($new)) {
            class_alias($new, $old);
        }
    }
}
