<?php

/**
 * Cộng phụ phí giao dịch PayPal (mặc định 5%) tại trang thanh toán classic.
 *
 * - Tính trên tổng sau giảm giá + phí vận chuyển (cộng thêm thuế khi bật tính thuế).
 * - Khi khách đổi phương thức thanh toán ở checkout classic, tự kích hoạt
 *   `update_checkout` để cập nhật dòng phí và tổng tiền ngay.
 * - KHÔNG tự cộng phí ở trang "Pay for order" (`order-pay`) vì đơn đã cố định.
 * - Lưu giá trị phí vào meta `_lix_paypal_fee` trên đơn (HPOS-safe) để đối soát.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Checkout;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

class PaypalFee
{
    private float $lastCalculatedFee = 0.0;

    public function __construct()
    {
        add_action('woocommerce_cart_calculate_fees', [$this, 'addCartFee'], 20);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCheckoutScript'], 30);
        add_filter('woocommerce_gateway_description', [$this, 'appendGatewayDescription'], 10, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'saveOrderFeeMeta'], 20, 2);
    }

    /**
     * Hàm thuần tính phí giao dịch PayPal.
     */
    public static function compute(float $base, float $pct, int $decimals = 2): float
    {
        if ($base <= 0 || $pct <= 0) {
            return 0.0;
        }

        return round(($base * $pct) / 100, max(0, $decimals));
    }

    /**
     * Danh sách payment gateway ID áp dụng phí PayPal.
     *
     * @return string[]
     */
    public static function gatewayIds(): array
    {
        $raw = (string) ShopSettings::get(
            'paypal_gateway_ids',
            ShopSettings::DEFAULT_PAYPAL_GATEWAY_IDS
        );

        $ids = array_map('trim', explode(',', $raw));
        $ids = array_filter($ids, static fn ($id) => $id !== '');

        return array_values(array_unique($ids));
    }

    /**
     * Phần trăm phí PayPal đang cấu hình.
     */
    public static function feePercent(): float
    {
        $pct = (float) ShopSettings::get('paypal_fee_percent', 5);

        return $pct > 0 ? $pct : 0.0;
    }

    /**
     * Nhãn dòng phí trong giỏ hàng/checkout.
     */
    public static function feeLabel(float $pct): string
    {
        return sprintf(
            /* translators: %s: phần trăm phí giao dịch PayPal */
            __('Phí giao dịch PayPal (%s%%)', 'laca'),
            wc_format_localized_decimal($pct)
        );
    }

    /**
     * Thêm dòng phí vào giỏ khi khách chọn cổng thuộc danh sách PayPal.
     *
     * @param WC_Cart $cart
     */
    public function addCartFee($cart): void
    {
        $this->lastCalculatedFee = 0.0;

        if (is_admin() && !wp_doing_ajax()) {
            return;
        }

        // Trang "Pay for order" (order-pay): KHÔNG tự thêm phí vì đơn đã cố định.
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            return;
        }

        if (!function_exists('WC') || !WC()->session) {
            return;
        }

        $chosen_method = (string) WC()->session->get('chosen_payment_method');
        if ($chosen_method === '' || !in_array($chosen_method, self::gatewayIds(), true)) {
            return;
        }

        $pct = self::feePercent();
        if ($pct <= 0) {
            return;
        }

        $base = (float) $cart->get_subtotal()
            - (float) $cart->get_discount_total()
            + (float) $cart->get_shipping_total();

        if (get_option('woocommerce_calc_taxes') === 'yes') {
            $base += (float) $cart->get_subtotal_tax()
                + (float) $cart->get_shipping_tax()
                - (float) $cart->get_discount_tax();
        }

        $fee = self::compute($base, $pct, wc_get_price_decimals());
        if ($fee <= 0) {
            return;
        }

        $this->lastCalculatedFee = $fee;
        $cart->add_fee(self::feeLabel($pct), $fee, false);
    }

    /**
     * Kích hoạt tính lại checkout khi khách đổi radio payment_method.
     */
    public function enqueueCheckoutScript(): void
    {
        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }

        if (is_wc_endpoint_url('order-pay') || is_wc_endpoint_url('order-received')) {
            return;
        }

        $inline_js = <<<'JS'
(function () {
	document.addEventListener('change', function (event) {
		var target = event.target;
		if (!target || target.name !== 'payment_method') {
			return;
		}
		if (!target.closest('form.checkout')) {
			return;
		}
		// Ngoại lệ hợp lệ duy nhất: sự kiện update_checkout của WooCommerce là jQuery event.
		if (window.jQuery) {
			window.jQuery(document.body).trigger('update_checkout');
		}
	});
})();
JS;

        wp_add_inline_script('wc-checkout', $inline_js);
    }

    /**
     * Thêm dòng lưu ý phụ phí dưới mô tả cổng PayPal ở checkout.
     *
     * @param string $description
     * @param string $gateway_id
     */
    public function appendGatewayDescription($description, $gateway_id): string
    {
        $description = (string) $description;
        if (!in_array((string) $gateway_id, self::gatewayIds(), true)) {
            return $description;
        }

        $pct = self::feePercent();
        if ($pct <= 0) {
            return $description;
        }

        $note = sprintf(
            /* translators: %s: phần trăm phí giao dịch PayPal */
            __('Thanh toán qua PayPal cộng thêm %s%% phí giao dịch.', 'laca'),
            wc_format_localized_decimal($pct)
        );

        return $description . '<p class="lix-paypal-fee-note">' . esc_html($note) . '</p>';
    }

    /**
     * Lưu số tiền phí PayPal vào meta đơn hàng (HPOS-safe) để đối soát.
     *
     * @param WC_Order             $order
     * @param array<string, mixed> $data
     */
    public function saveOrderFeeMeta($order, $data): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        if (!in_array((string) $order->get_payment_method(), self::gatewayIds(), true)) {
            return;
        }

        $pct = self::feePercent();
        $expected_label = $pct > 0 ? self::feeLabel($pct) : '';
        $fee = 0.0;

        foreach ($order->get_fees() as $fee_item) {
            if ($expected_label !== '' && $fee_item->get_name() === $expected_label) {
                $fee += (float) $fee_item->get_total();
            }
        }

        if ($fee <= 0 && $this->lastCalculatedFee > 0) {
            $fee = $this->lastCalculatedFee;
        }

        if ($fee > 0) {
            $order->update_meta_data(Names::orderMeta('paypal_fee'), $fee);
        }
    }
}
