<?php

/**
 * Điểm khởi động module tự động hoá đơn hàng WooCommerce (`App\Features\Shop`).
 *
 * Nạp từ `P/app/hooks.php`, chỉ kích hoạt khi WooCommerce đang hoạt động và
 * không bị tắt qua filter `laca_shop/enabled` (hoặc hằng `LACA_SHOP_DISABLED`).
 * Giữ nguyên 100% thứ tự khởi tạo, điều kiện `is_admin()` và các filter như
 * `bootstrap.php` trước đây.
 *
 * @package LacaDev
 */

namespace App\Features\Shop;

use App\Features\Shop\Checkout\PaypalFee;
use App\Features\Shop\Checkout\PaypalUsd;
use App\Features\Shop\Order\OrderLocale;
use App\Features\Shop\Order\OrderStatuses;
use App\Features\Shop\Order\OrderTrackingGuard;
use App\Features\Shop\Order\UnpaidCanceller;
use App\Features\Shop\Payment\BankTransfer;
use App\Features\Shop\Payment\SepayWebhook;
use App\Features\Shop\Shipping\Admin\CustomsFields;
use App\Features\Shop\Shipping\Admin\ShippingMetaBox;
use App\Features\Shop\Shipping\Emails\EmailShipped;
use App\Features\Shop\Shipping\Front\OrderTracking;
use App\Features\Shop\Shipping\Methods\DhlShippingMethod;
use App\Features\Shop\Shipping\Methods\GhnShippingMethod;
use App\Features\Shop\Shipping\Methods\UpsShippingMethod;
use App\Features\Shop\Shipping\Methods\VtpShippingMethod;
use App\Features\Shop\Shipping\ShipmentService;
use App\Features\Shop\Shipping\ShippingWebhook;
use App\Features\Shop\Shipping\VnAddressFields;
use App\Features\Shop\Support\LegacyAliases;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopGuide;
use App\Features\Shop\Support\ShopHealth;
use App\Features\Shop\Support\ShopHealthAjax;
use App\Features\Shop\Support\ShopHealthPage;
use App\Features\Shop\Support\ShopSettings;

if (!defined('ABSPATH')) {
    exit;
}

class ShopModule
{
    private static bool $booted = false;

    /**
     * Khởi động module Shop đúng 1 lần trong vòng đời request.
     */
    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }

        if (defined('LACA_SHOP_DISABLED') && constant('LACA_SHOP_DISABLED')) {
            return;
        }

        if (!class_exists('WooCommerce')) {
            return;
        }

        if (!apply_filters('laca_shop/enabled', true)) {
            return;
        }

        self::$booted = true;

        LegacyAliases::register();

        // Khởi tạo các module chính (đúng thứ tự và điều kiện như bootstrap.php cũ).
        new ShopSettings();
        ShopHealth::registerCacheInvalidation();
        new ShopHealthAjax();
        if (is_admin()) {
            new ShopHealthPage();
            new ShopGuide();
        }
        new OrderLocale();
        new OrderStatuses();
        new PaypalFee();
        new PaypalUsd();
        new BankTransfer();
        new SepayWebhook();
        new UnpaidCanceller();
        new OrderTrackingGuard();
        new VnAddressFields();
        new ShipmentService();
        new ShippingMetaBox();
        new CustomsFields();
        new OrderTracking();
        new ShippingWebhook();

        // Đăng ký các phương thức vận chuyển API khi WooCommerce khởi tạo shipping.
        add_filter('woocommerce_shipping_methods', static function (array $methods): array {
            LegacyAliases::registerShippingAliases();
            $methods[GhnShippingMethod::methodId()] = GhnShippingMethod::class;
            $methods[VtpShippingMethod::methodId()] = VtpShippingMethod::class;
            $methods[DhlShippingMethod::methodId()] = DhlShippingMethod::class;
            $methods[UpsShippingMethod::methodId()] = UpsShippingMethod::class;

            return $methods;
        });

        // Đăng ký email khách "Đơn hàng đã được gửi đi" và action trigger đi kèm.
        add_filter('woocommerce_email_actions', static function (array $actions): array {
            $action = 'woocommerce_order_status_' . OrderStatuses::shipped();
            if (!in_array($action, $actions, true)) {
                $actions[] = $action;
            }

            return $actions;
        });

        add_filter('woocommerce_email_classes', static function (array $emails): array {
            LegacyAliases::registerEmailAliases();
            $emails[Names::emailKey()] = new EmailShipped();

            return $emails;
        });
    }

    /**
     * Kiểm tra module Shop đã khởi động trong request hiện tại chưa.
     */
    public static function booted(): bool
    {
        return self::$booted;
    }
}
