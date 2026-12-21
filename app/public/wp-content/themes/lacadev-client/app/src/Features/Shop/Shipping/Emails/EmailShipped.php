<?php

/**
 * Email WooCommerce gửi khách hàng: "Đơn hàng đã được gửi đi".
 *
 * - Tự động kích hoạt khi đơn chuyển sang `lix-shipped` (`woocommerce_order_status_lix-shipped_notification`)
 *   hoặc khi `LixShipmentService::triggerShippedEmail()` gọi trực tiếp lúc thêm vận đơn mới cho đơn đã `lix-shipped`.
 * - Chống gửi trùng cùng 1 mã vận đơn qua meta `_lix_shipped_emailed`.
 * - Hỗ trợ đa ngôn ngữ theo `_lix_locale` (thông qua `LixOrderLocale` + `get_default_subject/heading()` động).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Emails;

use App\Features\Shop\Order\OrderLocale;
use App\Features\Shop\Order\OrderStatuses;
use App\Features\Shop\Shipping\ShipmentService;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use WC_Email;
use WC_Order;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WC_Email')) {
    return;
}

class EmailShipped extends WC_Email
{
    /**
     * Danh sách vận đơn mới chưa gửi email trong lần trigger hiện tại.
     *
     * @var LixShipment[]
     */
    public array $shipments_to_send = [];

    public function __construct()
    {
        $this->id = Names::emailId();
        $this->customer_email = true;
        $this->title = __('Đơn hàng đã được gửi đi', 'laca');
        $this->description = __('Email thông báo khách hàng khi đơn hàng đã có mã vận đơn và bắt đầu giao.', 'laca');

        $this->template_base = defined('CHILD_THEME_DIR')
            ? trailingslashit((string) constant('CHILD_THEME_DIR')) . 'woocommerce/'
            : trailingslashit(get_template_directory()) . 'woocommerce/';
        $this->template_html = 'emails/lix-customer-shipped.php';
        $this->template_plain = 'emails/plain/lix-customer-shipped.php';

        $this->placeholders = [
            '{order_date}'   => '',
            '{order_number}' => '',
        ];

        add_action(
            'woocommerce_order_status_' . OrderStatuses::shipped() . '_notification',
            [$this, 'trigger'],
            10,
            2
        );

        parent::__construct();
    }

    /**
     * Tiêu đề mặc định (gọi động sau `setup_locale()` để dịch đúng theo `_lix_locale`).
     */
    public function get_default_subject(): string
    {
        return __('Đơn hàng #{order_number} đã được gửi đi', 'laca');
    }

    /**
     * Heading mặc định (gọi động sau `setup_locale()` để dịch đúng theo `_lix_locale`).
     */
    public function get_default_heading(): string
    {
        return __('Đơn hàng của bạn đang trên đường giao', 'laca');
    }

    /**
     * Gửi email khi có ít nhất 1 vận đơn hiệu lực chưa từng gửi thông báo cho khách.
     *
     * @param int            $order_id
     * @param WC_Order|false $order
     */
    public function trigger($order_id, $order = false): void
    {
        $this->setup_locale();

        if ($order_id && !$order instanceof WC_Order) {
            $order = wc_get_order($order_id);
        }

        if (!$order instanceof WC_Order) {
            $this->restore_locale();
            return;
        }

        $active = ShipmentService::getActiveShipments($order);
        if (empty($active)) {
            $this->restore_locale();
            return;
        }

        $emailed_key = Names::orderMeta('shipped_emailed');
        $emailed = $order->get_meta($emailed_key);
        if (!is_array($emailed)) {
            $emailed = [];
        }

        $unsent = [];
        foreach ($active as $shipment) {
            if ($shipment->tracking_no !== '' && !in_array($shipment->tracking_no, $emailed, true)) {
                $unsent[] = $shipment;
            }
        }

        if (empty($unsent)) {
            $this->restore_locale();
            return;
        }

        $this->object = $order;
        $this->recipient = $order->get_billing_email();
        $this->shipments_to_send = $unsent;
        $this->placeholders['{order_date}'] = wc_format_datetime($order->get_date_created());
        $this->placeholders['{order_number}'] = $order->get_order_number();

        if ($this->is_enabled() && $this->get_recipient()) {
            foreach ($unsent as $shipment) {
                $emailed[] = $shipment->tracking_no;
            }
            $order->update_meta_data($emailed_key, array_values(array_unique($emailed)));
            $order->save();

            $this->send(
                $this->get_recipient(),
                $this->get_subject(),
                $this->get_content(),
                $this->get_headers(),
                $this->get_attachments()
            );
        }

        $this->shipments_to_send = [];
        $this->restore_locale();
    }

    /**
     * Trả liên kết "Xem hành trình đơn hàng" cho email gửi khách:
     * - Khách có tài khoản (`customer_id > 0`): trang Xem đơn trong My Account.
     * - Khách vãng lai: trang tra cứu đơn theo ngôn ngữ đơn hàng kèm `?lix_order=ID` (KHÔNG đưa email lên URL).
     * - Không có trang tra cứu phù hợp → trả rỗng.
     */
    public static function orderTrackingLink(WC_Order $order): string
    {
        if ($order->get_customer_id() > 0) {
            $view_url = $order->get_view_order_url();

            return is_string($view_url) ? $view_url : '';
        }

        if (!class_exists(ShopSettings::class)) {
            return '';
        }

        $order_locale = class_exists(OrderLocale::class) ? OrderLocale::getLocale($order) : '';
        $lang = $order_locale !== '' ? $order_locale : determine_locale();
        $page_url = ShopSettings::trackingPageUrl($lang);
        if ($page_url === '') {
            return '';
        }

        return add_query_arg('lix_order', $order->get_id(), $page_url);
    }

    public function get_content_html(): string
    {
        return wc_get_template_html(
            $this->template_html,
            [
                'order'              => $this->object,
                'shipments'          => !empty($this->shipments_to_send) ? $this->shipments_to_send : ($this->object instanceof WC_Order ? ShipmentService::getActiveShipments($this->object) : []),
                'email_heading'      => $this->get_heading(),
                'additional_content' => $this->get_additional_content(),
                'sent_to_admin'      => false,
                'plain_text'         => false,
                'email'              => $this,
            ],
            '',
            $this->template_base
        );
    }

    public function get_content_plain(): string
    {
        return wc_get_template_html(
            $this->template_plain,
            [
                'order'              => $this->object,
                'shipments'          => !empty($this->shipments_to_send) ? $this->shipments_to_send : ($this->object instanceof WC_Order ? ShipmentService::getActiveShipments($this->object) : []),
                'email_heading'      => $this->get_heading(),
                'additional_content' => $this->get_additional_content(),
                'sent_to_admin'      => false,
                'plain_text'         => true,
                'email'              => $this,
            ],
            '',
            $this->template_base
        );
    }
}
