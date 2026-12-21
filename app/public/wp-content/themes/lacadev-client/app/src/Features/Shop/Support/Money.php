<?php

/**
 * Quy đổi tiền tệ phục vụ vận chuyển quốc tế (tái dụng tỷ giá `lix_shop_usd_vnd_rate` của Phase 1).
 *
 * - `toStoreCurrency($amount, $currency)`: quy đổi cước hãng trả về sang tiền cửa hàng;
 *   USD → VND nhân tỷ giá × (1 + `lix_ship_intl_surcharge_pct`%) rồi làm tròn LÊN tới 1.000đ.
 * - `fromStoreCurrency($amount_store, $to_currency)`: quy đổi giá trị hàng sang USD để khai báo hải quan
 *   (KHÔNG cộng phụ phí, làm tròn 2 chữ số thập phân).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

if (!defined('ABSPATH')) {
    exit;
}

class Money
{
    public const GROUP = 'lix-shop';

    /**
     * Tiền tệ hiện tại của cửa hàng WooCommerce (mặc định VND).
     */
    public static function storeCurrency(): string
    {
        $cur = function_exists('get_woocommerce_currency')
            ? (string) get_woocommerce_currency()
            : (string) get_option('woocommerce_currency', 'VND');

        $cur = strtoupper(trim($cur));

        return $cur !== '' ? $cur : 'VND';
    }

    /**
     * Tỷ giá VND/USD dùng chung với PayPal USD (`lix_shop_usd_vnd_rate`).
     */
    public static function usdVndRate(): float
    {
        $rate = (float) ShopSettings::get('usd_vnd_rate', 0);

        return $rate > 0 ? $rate : 0.0;
    }

    /**
     * Quy đổi số tiền từ `$currency` sang tiền tệ cửa hàng (có phụ phí % cho cước USD→VND, làm tròn lên 1.000đ).
     * Trả null + log warning nếu thiếu tỷ giá hoặc cặp tiền tệ không được hỗ trợ.
     */
    public static function toStoreCurrency(float $amount, string $currency): ?int
    {
        $from = strtoupper(trim($currency));
        $store = self::storeCurrency();

        if ($from === '') {
            self::logWarning('Money::toStoreCurrency called with empty currency.');
            return null;
        }

        if ($from === $store) {
            return max(0, (int) round($amount));
        }

        if ($from === 'USD' && $store === 'VND') {
            $rate = self::usdVndRate();
            if ($rate <= 0) {
                self::logWarning(sprintf('Money::toStoreCurrency cannot convert USD to VND: %s is missing or <= 0.', Names::option('usd_vnd_rate')));
                return null;
            }

            $surcharge_pct = max(0.0, min(100.0, (float) ShopSettings::get('ship_intl_surcharge_pct', 10)));
            $raw_vnd = $amount * $rate * (1.0 + ($surcharge_pct / 100.0));
            // Làm tròn 6 chữ số thập phân trước khi ceil để tránh lệch dấu phẩy động IEEE-754 (vd 10*25000*1.1 = 275000.00000000006).
            $clean_vnd = round($raw_vnd, 6);
            if ($clean_vnd <= 0) {
                return 0;
            }

            return (int) (ceil($clean_vnd / 1000) * 1000);
        }

        self::logWarning(sprintf('Money::toStoreCurrency unsupported currency pair %s -> %s.', $from, $store));

        return null;
    }

    /**
     * Quy đổi tiền từ tiền tệ cửa hàng sang `$to_currency` để khai báo hải quan (KHÔNG cộng phụ phí).
     * Trả null + log warning nếu thiếu tỷ giá hoặc cặp tiền tệ không được hỗ trợ.
     */
    public static function fromStoreCurrency(int $amount_store, string $to_currency): ?float
    {
        $to = strtoupper(trim($to_currency));
        $store = self::storeCurrency();

        if ($to === '') {
            self::logWarning('Money::fromStoreCurrency called with empty target currency.');
            return null;
        }

        if ($to === $store) {
            return round((float) $amount_store, 2);
        }

        if ($store === 'VND' && $to === 'USD') {
            $rate = self::usdVndRate();
            if ($rate <= 0) {
                self::logWarning(sprintf('Money::fromStoreCurrency cannot convert VND to USD: %s is missing or <= 0.', Names::option('usd_vnd_rate')));
                return null;
            }

            return round($amount_store / $rate, 2);
        }

        self::logWarning(sprintf('Money::fromStoreCurrency unsupported currency pair %s -> %s.', $store, $to));

        return null;
    }

    private static function logWarning(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning($message, ['source' => self::GROUP]);
        }
    }
}
