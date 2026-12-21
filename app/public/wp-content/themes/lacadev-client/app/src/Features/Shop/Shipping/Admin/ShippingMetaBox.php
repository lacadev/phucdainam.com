<?php

/**
 * Metabox "Vận chuyển" trên trang sửa đơn hàng WooCommerce (HPOS + legacy).
 *
 * - Hiển thị phương thức giao khách chọn, cân nặng/kích thước kiện hàng (sửa được),
 *   danh sách vận đơn kèm link tra cứu / in nhãn A5 / huỷ, 5 mốc hành trình gần nhất.
 * - Form tạo vận đơn GHN (lấy giá động qua AJAX) và form nhập mã vận đơn tay cho mọi hãng.
 * - Mọi AJAX handler đều bắt buộc `current_user_can('edit_shop_orders')` và
 *   `check_ajax_referer('lix_ship_' . $order_id, 'nonce', false)`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Admin;

use App\Features\Shop\Shipping\CarrierRegistry;
use App\Features\Shop\Shipping\Contracts\Carrier;
use App\Features\Shop\Shipping\DTO\Rate;
use App\Features\Shop\Shipping\DTO\TrackingEvent;
use App\Features\Shop\Shipping\PackageBuilder;
use App\Features\Shop\Shipping\ShipmentService;
use App\Features\Shop\Support\ShopAssets;
use App\Features\Shop\Support\ShopSettings;
use Throwable;
use WC_Order;
use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

class ShippingMetaBox
{
    public const METABOX_ID = 'lix-shipping-metabox';
    public const SCRIPT_HANDLE = 'lix-ship-metabox';

    public function __construct()
    {
        add_action('add_meta_boxes', [$this, 'registerMetaBox']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminScripts']);

        add_action('wp_ajax_lix_ship_quote', [$this, 'ajaxQuote']);
        add_action('wp_ajax_lix_ship_create', [$this, 'ajaxCreate']);
        add_action('wp_ajax_lix_ship_manual', [$this, 'ajaxManual']);
        add_action('wp_ajax_lix_ship_cancel', [$this, 'ajaxCancel']);
        add_action('wp_ajax_lix_ship_print', [$this, 'ajaxPrint']);
        add_action('wp_ajax_lix_ship_doc', [$this, 'ajaxDoc']);
    }

    /**
     * Đăng ký metabox trên cả màn hình đơn HPOS và legacy post type `shop_order`.
     */
    public function registerMetaBox(): void
    {
        $screens = ['shop_order'];
        if (function_exists('wc_get_page_screen_id')) {
            $hpos_screen = wc_get_page_screen_id('shop-order');
            if (is_string($hpos_screen) && $hpos_screen !== '' && !in_array($hpos_screen, $screens, true)) {
                $screens[] = $hpos_screen;
            }
        }

        foreach ($screens as $screen) {
            add_meta_box(
                self::METABOX_ID,
                __('Vận chuyển', 'laca'),
                [$this, 'renderMetaBox'],
                $screen,
                'normal',
                'high'
            );
        }
    }

    /**
     * Nạp JS metabox (`dist/admin-child.js`) chỉ trên màn hình sửa đơn hàng.
     */
    public function enqueueAdminScripts(): void
    {
        if (!function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $order_screens = ['shop_order'];
        if (function_exists('wc_get_page_screen_id')) {
            $order_screens[] = wc_get_page_screen_id('shop-order');
        }

        if (!in_array($screen->id, $order_screens, true)) {
            return;
        }

        if (!ShopAssets::enqueueAdminChildScript(self::SCRIPT_HANDLE)) {
            return;
        }

        wp_localize_script(
            self::SCRIPT_HANDLE,
            'lixShipMetaBox',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'labels'  => [
                    'loading'           => __('Đang xử lý…', 'laca'),
                    'networkError'      => __('Không thể kết nối máy chủ. Vui lòng thử lại.', 'laca'),
                    'selectCarrier'     => __('Vui lòng chọn hãng vận chuyển.', 'laca'),
                    'selectService'     => __('Vui lòng lấy giá và chọn gói dịch vụ trước.', 'laca'),
                    'fetchRatesPrompt'  => __('Bấm "Lấy giá" để chọn dịch vụ', 'laca'),
                    'enterTracking'     => __('Vui lòng nhập mã vận đơn.', 'laca'),
                    'confirmCancel'     => __('Bạn có chắc chắn muốn huỷ vận đơn này không?', 'laca'),
                    'noRates'           => __('Không có gói dịch vụ khả dụng cho địa chỉ này.', 'laca'),
                    'ratesLoaded'       => __('Đã tải bảng giá vận chuyển.', 'laca'),
                    'popupBlocked'      => __('Trình duyệt chặn mở tab mới. Hãy cho phép cửa sổ bật lên để in nhãn.', 'laca'),
                ],
            ]
        );
    }

    /**
     * Hiển thị nội dung metabox "Vận chuyển".
     *
     * @param WP_Post|WC_Order $post_or_order
     */
    public function renderMetaBox($post_or_order): void
    {
        $order = $post_or_order instanceof WC_Order
            ? $post_or_order
            : wc_get_order($post_or_order instanceof WP_Post ? $post_or_order->ID : 0);

        if (!$order instanceof WC_Order) {
            echo '<p class="lix-ship-empty">' . esc_html__('Không tìm thấy dữ liệu đơn hàng.', 'laca') . '</p>';
            return;
        }

        $order_id = $order->get_id();
        $nonce = wp_create_nonce('lix_ship_' . $order_id);
        $package = PackageBuilder::fromOrder($order);
        $shipments = ShipmentService::getShipments($order);
        $events = array_slice(array_reverse(ShipmentService::getTrackingEvents($order)), 0, 5);
        $ready_carriers = array_values(array_filter(
            CarrierRegistry::apiCarriers(),
            static fn (Carrier $c): bool => $c->isReady()
        ));
        $shipping_choice = ShipmentService::extractShippingChoice($order);
        $default_carrier_id = '';
        foreach ($ready_carriers as $rc) {
            if ($shipping_choice['carrier'] !== '' && $rc->id() === $shipping_choice['carrier']) {
                $default_carrier_id = $rc->id();
                break;
            }
        }
        if ($default_carrier_id === '' && !empty($ready_carriers)) {
            $default_carrier_id = $ready_carriers[0]->id();
        }
        $chosen_service = ($default_carrier_id !== '' && $default_carrier_id === $shipping_choice['carrier'])
            ? $shipping_choice['service']
            : '';
        $shipping_summary = $this->formatShippingSelection($order);
        $manual_carriers = CarrierRegistry::manualCarriers();
        ?>
        <div class="lix-ship-box" data-order-id="<?php echo esc_attr((string) $order_id); ?>" data-nonce="<?php echo esc_attr($nonce); ?>">
            <div class="lix-ship-notice" role="status" aria-live="polite" hidden></div>

            <div class="lix-ship-section">
                <h4 class="lix-ship-section__title"><?php esc_html_e('Thông tin giao hàng & kiện hàng', 'laca'); ?></h4>
                <p class="lix-ship-meta-line">
                    <span class="lix-ship-meta-line__label"><?php esc_html_e('Phương thức khách chọn:', 'laca'); ?></span>
                    <span class="lix-ship-meta-line__value"><?php echo esc_html($shipping_summary); ?></span>
                </p>

                <div class="lix-ship-dims">
                    <div class="lix-ship-dims__field">
                        <label for="lix-ship-weight"><?php esc_html_e('Cân nặng (g)', 'laca'); ?></label>
                        <input type="number" id="lix-ship-weight" class="small-text" min="1" step="1" value="<?php echo esc_attr((string) $package->weight_g); ?>">
                    </div>
                    <div class="lix-ship-dims__field">
                        <label for="lix-ship-length"><?php esc_html_e('Dài (cm)', 'laca'); ?></label>
                        <input type="number" id="lix-ship-length" class="small-text" min="1" step="1" value="<?php echo esc_attr((string) $package->length_cm); ?>">
                    </div>
                    <div class="lix-ship-dims__field">
                        <label for="lix-ship-width"><?php esc_html_e('Rộng (cm)', 'laca'); ?></label>
                        <input type="number" id="lix-ship-width" class="small-text" min="1" step="1" value="<?php echo esc_attr((string) $package->width_cm); ?>">
                    </div>
                    <div class="lix-ship-dims__field">
                        <label for="lix-ship-height"><?php esc_html_e('Cao (cm)', 'laca'); ?></label>
                        <input type="number" id="lix-ship-height" class="small-text" min="1" step="1" value="<?php echo esc_attr((string) $package->height_cm); ?>">
                    </div>
                </div>
            </div>

            <div class="lix-ship-section">
                <h4 class="lix-ship-section__title"><?php esc_html_e('Danh sách vận đơn', 'laca'); ?></h4>
                <?php if (empty($shipments)) : ?>
                    <p class="lix-ship-empty"><?php esc_html_e('Chưa có vận đơn nào.', 'laca'); ?></p>
                <?php else : ?>
                    <table class="widefat fixed striped lix-ship-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('Hãng', 'laca'); ?></th>
                                <th><?php esc_html_e('Mã vận đơn', 'laca'); ?></th>
                                <th><?php esc_html_e('Phí vận chuyển', 'laca'); ?></th>
                                <th><?php esc_html_e('Ngày tạo', 'laca'); ?></th>
                                <th><?php esc_html_e('Trạng thái', 'laca'); ?></th>
                                <th><?php esc_html_e('Thao tác', 'laca'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shipments as $index => $shipment) : ?>
                                <?php
                                $carrier_label = CarrierRegistry::label($shipment->carrier);
                                $track_url = CarrierRegistry::trackingUrl($shipment->carrier, $shipment->tracking_no);
                                $is_cancelled = $shipment->isCancelled();
                                ?>
                                <tr class="<?php echo $is_cancelled ? 'lix-ship-table__row--cancelled' : ''; ?>">
                                    <td>
                                        <?php echo esc_html($carrier_label); ?>
                                        <?php if ($shipment->manual) : ?>
                                            <span class="lix-ship-badge"><?php esc_html_e('Nhập tay', 'laca'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($track_url !== '') : ?>
                                            <a href="<?php echo esc_url($track_url); ?>" target="_blank" rel="noopener noreferrer">
                                                <code><?php echo esc_html($shipment->tracking_no); ?></code>
                                            </a>
                                        <?php else : ?>
                                            <code><?php echo esc_html($shipment->tracking_no); ?></code>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo $shipment->cost > 0 ? wp_kses_post(wc_price($shipment->cost, ['currency' => $order->get_currency()])) : '—'; ?>
                                    </td>
                                    <td><?php echo esc_html(wp_date('d/m/Y H:i', $shipment->created_at)); ?></td>
                                    <td>
                                        <?php if ($is_cancelled) : ?>
                                            <span class="lix-ship-badge lix-ship-badge--muted"><?php esc_html_e('Đã huỷ', 'laca'); ?></span>
                                        <?php else : ?>
                                            <span class="lix-ship-badge lix-ship-badge--active"><?php esc_html_e('Hiệu lực', 'laca'); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="lix-ship-actions">
                                        <?php if (!$is_cancelled && !$shipment->manual) : ?>
                                            <button type="button" class="button button-small lix-ship-btn-print" data-index="<?php echo esc_attr((string) $index); ?>">
                                                <?php esc_html_e('In nhãn', 'laca'); ?>
                                            </button>
                                        <?php endif; ?>
                                        <?php if (!$is_cancelled && ShipmentService::getDocument($order, $shipment->tracking_no, 'invoice') !== null) : ?>
                                            <a
                                                class="button button-small"
                                                href="<?php echo esc_url(self::documentUrl($order_id, $shipment->tracking_no, 'invoice')); ?>"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >
                                                <?php esc_html_e('Hoá đơn thương mại', 'laca'); ?>
                                            </a>
                                        <?php endif; ?>
                                        <?php if (!$is_cancelled) : ?>
                                            <button type="button" class="button button-small lix-ship-btn-cancel" data-index="<?php echo esc_attr((string) $index); ?>">
                                                <?php esc_html_e('Huỷ', 'laca'); ?>
                                            </button>
                                        <?php else : ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>

            <?php if (!empty($events)) : ?>
                <div class="lix-ship-section">
                    <h4 class="lix-ship-section__title"><?php esc_html_e('Hành trình vận chuyển (gần nhất)', 'laca'); ?></h4>
                    <ul class="lix-ship-timeline">
                        <?php foreach ($events as $event) : ?>
                            <li class="lix-ship-timeline__item">
                                <span class="lix-ship-timeline__time"><?php echo esc_html(wp_date('d/m/Y H:i', $event->occurred_at)); ?></span>
                                <span class="lix-ship-timeline__status"><?php echo esc_html($this->statusLabel($event->status)); ?></span>
                                <span class="lix-ship-timeline__desc">
                                    <?php echo esc_html($event->description !== '' ? $event->description : $event->raw_status); ?>
                                    (<code><?php echo esc_html($event->tracking_no); ?></code>)
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="lix-ship-forms">
                <div class="lix-ship-panel">
                    <h4 class="lix-ship-section__title"><?php esc_html_e('Tạo vận đơn', 'laca'); ?></h4>
                    <?php if (empty($ready_carriers)) : ?>
                        <?php
                        $settings_url = ShopSettings::tabUrl('domestic');
                        ?>
                        <p class="lix-ship-empty">
                            <?php
                            echo wp_kses(
                                sprintf(
                                    /* translators: %s: liên kết tới trang cài đặt Lix – Tự động hoá đơn hàng */
                                    __('Chưa có hãng vận chuyển API nào được bật hoặc cấu hình đầy đủ (%s).', 'laca'),
                                    '<a href="' . esc_url($settings_url) . '">' . esc_html__('WooCommerce → Cài đặt → Nâng cao → Lix – Tự động hoá đơn hàng', 'laca') . '</a>'
                                ),
                                ['a' => ['href' => []]]
                            );
                            ?>
                        </p>
                    <?php elseif (!$order->is_paid()) : ?>
                        <p class="lix-ship-empty"><?php esc_html_e('Đơn hàng chưa thanh toán — chỉ tạo vận đơn sau khi đơn đã thanh toán.', 'laca'); ?></p>
                    <?php else : ?>
                        <div class="lix-ship-form-row">
                            <label for="lix-ship-api-carrier"><?php esc_html_e('Hãng vận chuyển', 'laca'); ?></label>
                            <select id="lix-ship-api-carrier" class="lix-ship-select">
                                <?php foreach ($ready_carriers as $api_carrier) : ?>
                                    <option value="<?php echo esc_attr($api_carrier->id()); ?>" <?php selected($default_carrier_id, $api_carrier->id()); ?>>
                                        <?php echo esc_html($api_carrier->label()); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="lix-ship-form-row">
                            <button type="button" class="button lix-ship-btn-quote">
                                <?php esc_html_e('Lấy giá', 'laca'); ?>
                            </button>
                        </div>
                        <div class="lix-ship-form-row">
                            <label for="lix-ship-api-service"><?php esc_html_e('Gói dịch vụ', 'laca'); ?></label>
                            <select
                                id="lix-ship-api-service"
                                class="lix-ship-select"
                                data-selected-carrier="<?php echo esc_attr($shipping_choice['carrier']); ?>"
                                data-selected-service="<?php echo esc_attr($chosen_service); ?>"
                            >
                                <?php if ($chosen_service !== '') : ?>
                                    <option value="<?php echo esc_attr($chosen_service); ?>">
                                        <?php
                                        echo esc_html(sprintf(
                                            /* translators: %s: mã dịch vụ vận chuyển */
                                            __('Dịch vụ đã chọn (%s)', 'laca'),
                                            $chosen_service
                                        ));
                                        ?>
                                    </option>
                                <?php else : ?>
                                    <option value=""><?php esc_html_e('Bấm "Lấy giá" để chọn dịch vụ', 'laca'); ?></option>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div class="lix-ship-form-row">
                            <button type="button" class="button button-primary lix-ship-btn-create">
                                <?php esc_html_e('Tạo vận đơn', 'laca'); ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="lix-ship-panel">
                    <h4 class="lix-ship-section__title"><?php esc_html_e('Nhập mã vận đơn tay', 'laca'); ?></h4>
                    <div class="lix-ship-form-row">
                        <label for="lix-ship-manual-carrier"><?php esc_html_e('Hãng vận chuyển', 'laca'); ?></label>
                        <select id="lix-ship-manual-carrier" class="lix-ship-select">
                            <?php foreach ($manual_carriers as $code => $name) : ?>
                                <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lix-ship-form-row">
                        <label for="lix-ship-manual-tracking"><?php esc_html_e('Mã vận đơn', 'laca'); ?></label>
                        <input
                            type="text"
                            id="lix-ship-manual-tracking"
                            class="regular-text"
                            maxlength="40"
                            placeholder="<?php esc_attr_e('VD: EB123456789VN', 'laca'); ?>"
                        >
                    </div>
                    <div class="lix-ship-form-row">
                        <button type="button" class="button button-primary lix-ship-btn-manual">
                            <?php esc_html_e('Lưu mã vận đơn', 'laca'); ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX: Lấy bảng giá dịch vụ theo hãng API đã chọn cho đơn hàng.
     */
    public function ajaxQuote(): void
    {
        $order = $this->authorizeAjaxOrder();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Đã xác thực trong authorizeAjaxOrder().
        $carrier_id = isset($_POST['carrier']) ? sanitize_key(wp_unslash((string) $_POST['carrier'])) : '';
        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier || !$carrier->isReady()) {
            wp_send_json_error(['message' => __('Hãng vận chuyển không hợp lệ hoặc chưa cấu hình đầy đủ.', 'laca')], 400);
        }

        $override = $this->readDimsOverride();
        $package = PackageBuilder::fromOrder($order, $override);
        $rates = $carrier->quote($package);

        $currency = (string) $order->get_currency();
        $formatted = array_map(
            static function (Rate $rate) use ($currency): array {
                return [
                    'service_code' => $rate->service_code,
                    'label'        => $rate->label,
                    'cost'         => $rate->cost,
                    'cost_text'    => html_entity_decode(wp_strip_all_tags(wc_price($rate->cost, ['currency' => $currency])), ENT_QUOTES, 'UTF-8'),
                ];
            },
            $rates
        );

        wp_send_json_success(['rates' => $formatted]);
    }

    /**
     * AJAX: Tạo vận đơn qua API theo hãng đã chọn.
     */
    public function ajaxCreate(): void
    {
        $order = $this->authorizeAjaxOrder();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Đã xác thực trong authorizeAjaxOrder().
        $carrier_id = isset($_POST['carrier']) ? sanitize_key(wp_unslash((string) $_POST['carrier'])) : '';
        $service_code = isset($_POST['service_code']) ? sanitize_text_field(wp_unslash((string) $_POST['service_code'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $carrier = CarrierRegistry::getApiCarrier($carrier_id);
        if (!$carrier instanceof Carrier || !$carrier->isReady()) {
            wp_send_json_error(['message' => __('Hãng vận chuyển không hợp lệ hoặc chưa cấu hình đầy đủ.', 'laca')], 400);
        }

        if ($service_code === '') {
            wp_send_json_error(['message' => __('Vui lòng chọn gói dịch vụ vận chuyển.', 'laca')], 400);
        }

        try {
            $shipment = ShipmentService::createViaApi($order, $carrier->id(), $service_code, $this->readDimsOverride());
        } catch (Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }

        wp_send_json_success([
            'tracking_no' => $shipment->tracking_no,
            'message'     => sprintf(
                /* translators: 1: tên hãng vận chuyển, 2: mã vận đơn */
                __('Đã tạo vận đơn %1$s %2$s.', 'laca'),
                $carrier->label(),
                $shipment->tracking_no
            ),
        ]);
    }

    /**
     * AJAX: Nhập mã vận đơn tay cho bất kỳ hãng nào.
     */
    public function ajaxManual(): void
    {
        $order = $this->authorizeAjaxOrder();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Đã xác thực trong authorizeAjaxOrder().
        $carrier_id = isset($_POST['carrier']) ? sanitize_key(wp_unslash((string) $_POST['carrier'])) : '';
        $tracking_no = isset($_POST['tracking_no']) ? sanitize_text_field(wp_unslash((string) $_POST['tracking_no'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        try {
            $shipment = ShipmentService::addManual($order, $carrier_id, $tracking_no);
        } catch (Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }

        wp_send_json_success([
            'tracking_no' => $shipment->tracking_no,
            'message'     => sprintf(
                /* translators: %s: mã vận đơn */
                __('Đã lưu mã vận đơn %s.', 'laca'),
                $shipment->tracking_no
            ),
        ]);
    }

    /**
     * AJAX: Huỷ vận đơn theo vị trí index.
     */
    public function ajaxCancel(): void
    {
        $order = $this->authorizeAjaxOrder();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Đã xác thực trong authorizeAjaxOrder().
        $index = isset($_POST['index']) ? (int) $_POST['index'] : -1;
        if ($index < 0) {
            wp_send_json_error(['message' => __('Chỉ mục vận đơn không hợp lệ.', 'laca')], 400);
        }

        try {
            ShipmentService::cancel($order, $index);
        } catch (Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }

        wp_send_json_success(['message' => __('Đã huỷ vận đơn.', 'laca')]);
    }

    /**
     * AJAX: Sinh URL in nhãn A5 động (không lưu token in vào meta vì hết hạn).
     */
    public function ajaxPrint(): void
    {
        $order = $this->authorizeAjaxOrder();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Đã xác thực trong authorizeAjaxOrder().
        $index = isset($_POST['index']) ? (int) $_POST['index'] : -1;
        $shipments = ShipmentService::getShipments($order);

        if (!isset($shipments[$index]) || $shipments[$index]->isCancelled() || $shipments[$index]->manual) {
            wp_send_json_error(['message' => __('Vận đơn này không hỗ trợ in nhãn tự động.', 'laca')], 400);
        }

        $shipment = $shipments[$index];

        // Ưu tiên xuất nhãn đã lưu trong `_lix_ship_docs` (vd nhãn PDF của DHL) trước khi gọi API hãng.
        if (ShipmentService::getDocument($order, $shipment->tracking_no, 'label') !== null) {
            wp_send_json_success([
                'url' => self::documentUrl($order->get_id(), $shipment->tracking_no, 'label'),
            ]);
        }

        $carrier = CarrierRegistry::getApiCarrier($shipment->carrier);
        if (!$carrier instanceof Carrier) {
            wp_send_json_error(['message' => __('Không tìm thấy hãng vận chuyển hỗ trợ in nhãn.', 'laca')], 400);
        }

        try {
            $url = $carrier->printUrl($shipment);
        } catch (Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }

        wp_send_json_success(['url' => $url]);
    }

    /**
     * Tạo URL tải/xem chứng từ vận đơn qua `admin-ajax.php?action=lix_ship_doc` kèm nonce theo đơn.
     */
    public static function documentUrl(int $order_id, string $tracking_no, string $type): string
    {
        return add_query_arg(
            [
                'action'   => 'lix_ship_doc',
                'order_id' => $order_id,
                'tracking' => $tracking_no,
                'type'     => sanitize_key($type),
                'nonce'    => wp_create_nonce('lix_ship_doc_' . $order_id),
            ],
            admin_url('admin-ajax.php')
        );
    }

    /**
     * Xác thực quyền/nonce/đơn hàng và chuẩn bị header + dữ liệu nhị phân chứng từ để xuất (tách riêng để dễ test).
     *
     * @return array{ok: bool, status: int, message?: string, headers?: array<string, string>, body?: string}
     */
    public function prepareDocumentResponse(int $order_id, string $tracking_no, string $type, string $nonce): array
    {
        if (!current_user_can('edit_shop_orders')) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => __('Bạn không có quyền xem chứng từ vận chuyển.', 'laca'),
            ];
        }

        if ($order_id <= 0 || $nonce === '' || !wp_verify_nonce($nonce, 'lix_ship_doc_' . $order_id)) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => __('Phiên làm việc không hợp lệ hoặc đã hết hạn.', 'laca'),
            ];
        }

        $clean_type = sanitize_key($type);
        if (!in_array($clean_type, ShipmentService::ALLOWED_DOC_TYPES, true)) {
            return [
                'ok'      => false,
                'status'  => 400,
                'message' => __('Loại chứng từ không hợp lệ.', 'laca'),
            ];
        }

        $clean_tracking = trim(sanitize_text_field($tracking_no));
        if ($clean_tracking === '') {
            return [
                'ok'      => false,
                'status'  => 400,
                'message' => __('Thiếu mã vận đơn.', 'laca'),
            ];
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return [
                'ok'      => false,
                'status'  => 404,
                'message' => __('Không tìm thấy đơn hàng.', 'laca'),
            ];
        }

        $belongs = false;
        foreach (ShipmentService::getShipments($order) as $s) {
            if ($s->tracking_no === $clean_tracking) {
                $belongs = true;
                break;
            }
        }
        if (!$belongs) {
            return [
                'ok'      => false,
                'status'  => 404,
                'message' => __('Mã vận đơn không thuộc đơn hàng này.', 'laca'),
            ];
        }

        $doc = ShipmentService::getDocument($order, $clean_tracking, $clean_type);
        if ($doc === null) {
            return [
                'ok'      => false,
                'status'  => 404,
                'message' => __('Không tìm thấy chứng từ đã lưu cho vận đơn này.', 'laca'),
            ];
        }

        $mime = (string) ($doc['mime'] ?? '');
        if (!in_array($mime, ShipmentService::ALLOWED_DOC_MIMES, true)) {
            return [
                'ok'      => false,
                'status'  => 400,
                'message' => __('Định dạng chứng từ không được hỗ trợ.', 'laca'),
            ];
        }

        $decoded = base64_decode((string) $doc['content'], true);
        if ($decoded === false || $decoded === '') {
            return [
                'ok'      => false,
                'status'  => 404,
                'message' => __('Dữ liệu chứng từ không hợp lệ.', 'laca'),
            ];
        }

        $ext_map = [
            'application/pdf' => 'pdf',
            'image/gif'       => 'gif',
            'image/png'       => 'png',
        ];
        $ext = $ext_map[$mime] ?? 'pdf';
        $safe_track = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $clean_tracking);
        if ($safe_track === '') {
            $safe_track = 'shipment';
        }
        $filename = $safe_track . '-' . $clean_type . '.' . $ext;

        return [
            'ok'      => true,
            'status'  => 200,
            'headers' => [
                'Content-Type'           => $mime,
                'Content-Disposition'    => 'inline; filename="' . $filename . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control'          => 'private, no-store',
            ],
            'body'    => $decoded,
        ];
    }

    /**
     * AJAX (GET): Xuất nguyên bản chứng từ (nhãn PDF, hoá đơn thương mại) đã lưu trên đơn hàng.
     */
    public function ajaxDoc(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Đã xác thực trong prepareDocumentResponse().
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        $tracking = isset($_GET['tracking']) ? sanitize_text_field(wp_unslash((string) $_GET['tracking'])) : '';
        $type = isset($_GET['type']) ? sanitize_key(wp_unslash((string) $_GET['type'])) : '';
        $nonce = isset($_GET['nonce']) ? sanitize_text_field(wp_unslash((string) $_GET['nonce'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $res = $this->prepareDocumentResponse($order_id, $tracking, $type, $nonce);
        if (!$res['ok']) {
            wp_die(
                esc_html((string) ($res['message'] ?? __('Không thể tải chứng từ.', 'laca'))),
                '',
                ['response' => (int) $res['status']]
            );
        }

        status_header(200);
        foreach ((array) ($res['headers'] ?? []) as $header_name => $header_value) {
            header($header_name . ': ' . $header_value);
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Dữ liệu nhị phân PDF/ảnh đã kiểm tra MIME + nosniff.
        echo (string) ($res['body'] ?? '');
        exit;
    }

    /**
     * Xác thực quyền `edit_shop_orders`, nonce `lix_ship_{order_id}` và nạp đơn hàng hợp lệ.
     */
    private function authorizeAjaxOrder(): WC_Order
    {
        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error(['message' => __('Bạn không có quyền thực hiện thao tác này.', 'laca')], 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Đang lấy order_id để kiểm tra nonce ngay dòng tiếp theo.
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        if ($order_id <= 0 || !check_ajax_referer('lix_ship_' . $order_id, 'nonce', false)) {
            wp_send_json_error(['message' => __('Phiên làm việc không hợp lệ hoặc đã hết hạn.', 'laca')], 403);
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            wp_send_json_error(['message' => __('Không tìm thấy đơn hàng.', 'laca')], 404);
        }

        return $order;
    }

    /**
     * Đọc cân nặng/kích thước admin chỉnh sửa trên metabox (nếu có).
     *
     * @return array<string, int>
     */
    private function readDimsOverride(): array
    {
        $override = [];
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Chỉ gọi sau authorizeAjaxOrder().
        foreach (['weight_g', 'length_cm', 'width_cm', 'height_cm'] as $key) {
            if (isset($_POST[$key]) && absint($_POST[$key]) > 0) {
                $override[$key] = absint($_POST[$key]);
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return $override;
    }

    private function formatShippingSelection(WC_Order $order): string
    {
        $parts = [];
        foreach ($order->get_shipping_methods() as $item) {
            $title = trim((string) $item->get_name());
            if ($title !== '') {
                $parts[] = $title;
            }
        }

        return !empty($parts) ? implode(', ', $parts) : __('Chưa có phương thức vận chuyển', 'laca');
    }

    private function statusLabel(string $status): string
    {
        return TrackingEvent::statusLabel($status);
    }
}
