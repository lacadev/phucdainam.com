<?php

/**
 * Cài đặt tự động hoá đơn hàng WooCommerce (WooCommerce › Settings › Advanced).
 *
 * Tất cả option dùng prefix `lix_shop_`. Secret API của các phase sau sẽ ưu tiên
 * hằng số trong wp-config trước khi rơi về option ở đây.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use App\Features\Shop\Shipping\Carriers\GhnAddress;
use App\Features\Shop\Shipping\Carriers\UpsClient;
use App\Features\Shop\Shipping\Carriers\VtpClient;
use Throwable;
use WP_Post;

if (!defined('ABSPATH')) {
    exit;
}

class ShopSettings
{
    /** @deprecated Dùng Names::section(). */
    public const SECTION_ID = Names::SECTIONS[''];

    public const TAB_QUERY_VAR = 'lix_tab';

    public const DEFAULT_TAB = 'payment';

    public const SCRIPT_HANDLE = 'lix-shop-settings';

    /**
     * Danh sách mã tab hợp lệ (whitelist theo đúng thứ tự hiển thị).
     *
     * @var string[]
     */
    public const TABS = [
        'payment',
        'bank',
        'orders',
        'warehouse',
        'domestic',
        'intl',
    ];

    public const DEFAULT_PAYPAL_GATEWAY_IDS = 'ppcp-gateway,ppcp-credit-card-gateway,ppcp-card-button-gateway,ppcp-googlepay,ppcp-applepay';

    private static bool $uiHooksRegistered = false;

    public function __construct()
    {
        add_filter('woocommerce_get_sections_advanced', [$this, 'addSection']);
        add_filter('woocommerce_get_settings_advanced', [$this, 'addSettings'], 10, 2);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('sepay_api_key'), [$this, 'sanitizeSepayApiKey'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('ghn_token'), [$this, 'sanitizeGhnToken'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('vtp_token'), [$this, 'sanitizeVtpToken'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('vtp_password'), [$this, 'sanitizeVtpPassword'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('vtp_services'), [$this, 'sanitizeVtpServices'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('dhl_api_secret'), [$this, 'sanitizeDhlApiSecret'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('dhl_products'), [$this, 'sanitizeDhlProducts'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('ups_client_secret'), [$this, 'sanitizeUpsClientSecret'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('ups_shipper_number'), [$this, 'sanitizeUpsShipperNumber'], 10, 3);
        add_filter('woocommerce_admin_settings_sanitize_option_' . Names::option('ups_services'), [$this, 'sanitizeUpsServices'], 10, 3);
        add_action('woocommerce_update_options_advanced_' . Names::section(), [$this, 'afterSaveSettings'], 20);

        if (!self::$uiHooksRegistered) {
            self::$uiHooksRegistered = true;
            add_action('woocommerce_settings_advanced', [$this, 'renderLayoutStart'], 5);
            add_action('woocommerce_settings_advanced', [$this, 'renderLayoutEnd'], 15);
            add_action('woocommerce_admin_field_lix_card_start', [$this, 'renderCardStart']);
            add_action('woocommerce_admin_field_lix_card_end', [$this, 'renderCardEnd']);
            add_action('woocommerce_admin_field_lix_note', [$this, 'renderNoteField']);
            add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 25);
        }
    }

    /**
     * Danh sách nhãn 6 tab cài đặt theo đúng thứ tự.
     *
     * @return array<string, string>
     */
    public static function tabs(): array
    {
        return [
            'payment'   => _x('Thanh toán', 'shop settings tab', 'laca'),
            'bank'      => _x('Chuyển khoản', 'shop settings tab', 'laca'),
            'orders'    => _x('Đơn hàng', 'shop settings tab', 'laca'),
            'warehouse' => _x('Kho & gói hàng', 'shop settings tab', 'laca'),
            'domestic'  => _x('Nội địa', 'shop settings tab', 'laca'),
            'intl'      => _x('Quốc tế', 'shop settings tab', 'laca'),
        ];
    }

    /**
     * Chuẩn hoá mã tab theo whitelist (giá trị lạ/rỗng rơi về `payment`).
     */
    public static function normalizeTab(?string $raw): string
    {
        $key = sanitize_key((string) $raw);

        return in_array($key, self::TABS, true) ? $key : self::DEFAULT_TAB;
    }

    /**
     * Trả mã tab hiện tại từ query `lix_tab` (ưu tiên `$_GET`, fallback `$_POST`).
     */
    public static function currentTab(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Chỉ đọc tên tab theo whitelist; quyền & nonce do WC_Admin_Settings::save() xác thực.
        if (isset($_GET[self::TAB_QUERY_VAR]) && is_string($_GET[self::TAB_QUERY_VAR])) {
            return self::normalizeTab(wp_unslash($_GET[self::TAB_QUERY_VAR]));
        }

        if (isset($_POST[self::TAB_QUERY_VAR]) && is_string($_POST[self::TAB_QUERY_VAR])) {
            return self::normalizeTab(wp_unslash($_POST[self::TAB_QUERY_VAR]));
        }
        // phpcs:enable

        return self::DEFAULT_TAB;
    }

    /**
     * Tạo URL admin tới một tab cụ thể trong section `lix_shop`.
     */
    public static function tabUrl(string $tab): string
    {
        return admin_url(
            'admin.php?page=wc-settings&tab=advanced&section=' . Names::section() . '&' . self::TAB_QUERY_VAR . '=' . self::normalizeTab($tab)
        );
    }

    /**
     * Ánh xạ 1 hạng mục `LixShopHealth` sang mã tab tương ứng (hoặc null nếu không thuộc section `lix_shop`).
     *
     * @param array<string, mixed> $check
     */
    public static function tabForHealthCheck(array $check): ?string
    {
        $id = (string) ($check['id'] ?? '');
        $group = (string) ($check['group'] ?? '');

        if (in_array($id, ['payment_paypal', 'payment_paypal_usd'], true)) {
            return 'payment';
        }
        if (in_array($id, ['payment_bacs', 'payment_sepay', 'auto_sepay_cleanup'], true)) {
            return 'bank';
        }
        if (in_array($id, ['tracking_page', 'payment_unpaid_timeout', 'auto_shipped_email', 'auto_failed_actions'], true)) {
            return 'orders';
        }
        if ($group === 'warehouse') {
            return 'warehouse';
        }
        if ($group === 'domestic') {
            return 'domestic';
        }
        if ($group === 'international' || $id === 'auto_ship_poll') {
            return 'intl';
        }

        return null;
    }

    /**
     * Gom số lượng lỗi/cảnh báo từ `LixShopHealth::checks()` theo từng tab (tính 1 lần/request nhờ wp_cache).
     *
     * @param array<int, array<string, mixed>>|null $checks
     * @return array{tabs: array<string, array{error: int, warn: int}>, by_id: array<string, array<string, mixed>>, total_errors: int, total_warns: int}
     */
    public static function healthOverview(?array $checks = null): array
    {
        $items = is_array($checks)
            ? $checks
            : (class_exists(ShopHealth::class) ? ShopHealth::checks() : []);

        $tab_counts = [];
        foreach (self::TABS as $tab_key) {
            $tab_counts[$tab_key] = ['error' => 0, 'warn' => 0];
        }

        $by_id = [];
        $total_errors = 0;
        $total_warns = 0;

        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id !== '') {
                $by_id[$id] = $item;
            }

            $sev = (string) ($item['severity'] ?? '');
            if ($sev === 'error') {
                $total_errors++;
            } elseif ($sev === 'warn') {
                $total_warns++;
            }

            $mapped_tab = self::tabForHealthCheck($item);
            if ($mapped_tab === null || !isset($tab_counts[$mapped_tab])) {
                continue;
            }

            if ($sev === 'error') {
                $tab_counts[$mapped_tab]['error']++;
            } elseif ($sev === 'warn') {
                $tab_counts[$mapped_tab]['warn']++;
            }
        }

        return [
            'tabs'         => $tab_counts,
            'by_id'        => $by_id,
            'total_errors' => $total_errors,
            'total_warns'  => $total_warns,
        ];
    }

    /**
     * Nạp `dist/admin-child.js` trên trang cài đặt Lix.
     */
    public function enqueueAdminAssets(): void
    {
        if (!current_user_can('manage_woocommerce') || !$this->isOnSettingsPage()) {
            return;
        }

        ShopAssets::enqueueAdminChildScript(self::SCRIPT_HANDLE);
    }

    /**
     * Dựng HTML menu dọc trái (`<nav aria-label>`) của Phương án B.
     *
     * @param array<int, array<string, mixed>>|null $checks
     */
    public static function renderNavHtml(string $active_tab, ?array $checks = null): string
    {
        $active = self::normalizeTab($active_tab);
        $tabs = self::tabs();
        $overview = self::healthOverview($checks);
        $counts = $overview['tabs'];

        ob_start();
        ?>
        <nav class="lix-settings__subnav" aria-label="<?php esc_attr_e('Nhóm cài đặt Lix', 'laca'); ?>">
            <ul class="lix-settings__subnav-list">
                <?php foreach ($tabs as $key => $label) : ?>
                    <?php
                    $err = (int) ($counts[$key]['error'] ?? 0);
                    $warn = (int) ($counts[$key]['warn'] ?? 0);
                    $is_current = $key === $active;
                    ?>
                    <li class="lix-settings__subnav-item">
                        <a
                            class="lix-settings__subnav-link"
                            href="<?php echo esc_url(self::tabUrl($key)); ?>"
                            <?php echo $is_current ? 'aria-current="page"' : ''; ?>
                        >
                            <span><?php echo esc_html($label); ?></span>
                            <?php if ($err > 0) : ?>
                                <span
                                    class="lix-settings__badge lix-settings__badge--error"
                                    title="<?php echo esc_attr(sprintf(
                                        /* translators: %d: số lỗi trong nhóm cài đặt */
                                        __('%d lỗi cần xử lý', 'laca'),
                                        $err
                                    )); ?>"
                                ><?php echo esc_html((string) $err); ?></span>
                            <?php elseif ($warn > 0) : ?>
                                <span
                                    class="lix-settings__badge lix-settings__badge--warn"
                                    title="<?php echo esc_attr(sprintf(
                                        /* translators: %d: số cảnh báo trong nhóm cài đặt */
                                        __('%d cảnh báo', 'laca'),
                                        $warn
                                    )); ?>"
                                ><?php echo esc_html((string) $warn); ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * In phần đầu bố cục Phương án B trước khi WooCommerce render bảng field.
     */
    public function renderLayoutStart(): void
    {
        global $current_section;

        if ($current_section !== Names::section()) {
            return;
        }

        $active_tab = self::currentTab();
        $tabs = self::tabs();
        $overview = self::healthOverview();
        $counts = $overview['tabs'];
        $total_errors = (int) $overview['total_errors'];
        $health_url = class_exists(ShopHealthPage::class)
            ? ShopHealthPage::pageUrl()
            : admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section('health'));
        ?>
        <div class="lix-settings" data-lix-settings="1">
            <div class="lix-settings__header">
                <div>
                    <h2 class="lix-settings__title"><?php esc_html_e('Lix – Tự động hoá đơn hàng', 'laca'); ?></h2>
                    <p class="lix-settings__subtitle">
                        <?php esc_html_e('Chọn nhóm cài đặt cần chỉnh. Các hãng vận chuyển đang tắt tự thu gọn để dễ theo dõi.', 'laca'); ?>
                    </p>
                </div>
                <div class="lix-settings__head-actions">
                    <?php if (class_exists(ShopGuide::class)) : ?>
                        <a
                            class="lix-settings__health-link lix-guide-trigger"
                            href="<?php echo esc_url(ShopGuide::url('start')); ?>"
                            target="_blank"
                            rel="noopener noreferrer"
                            data-lix-guide-open="start"
                        >
                            <span><?php esc_html_e('Hướng dẫn cài đặt', 'laca'); ?></span>
                            <span aria-hidden="true">&#8599;</span>
                        </a>
                    <?php endif; ?>
                    <a class="lix-settings__health-link" href="<?php echo esc_url($health_url); ?>">
                        <span><?php esc_html_e('Kiểm tra trước khi bán', 'laca'); ?></span>
                        <?php if ($total_errors > 0) : ?>
                            <span class="lix-settings__badge lix-settings__badge--error"><?php echo esc_html((string) $total_errors); ?></span>
                        <?php endif; ?>
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                </div>
            </div>

            <div class="lix-settings__mobile-nav">
                <label class="lix-settings__mobile-label" for="lix_settings_mobile_tab">
                    <?php esc_html_e('Nhóm cài đặt', 'laca'); ?>
                </label>
                <select class="lix-settings__mobile-select" id="lix_settings_mobile_tab" data-lix-mobile-nav="1">
                    <?php foreach ($tabs as $key => $label) : ?>
                        <?php
                        $err = (int) ($counts[$key]['error'] ?? 0);
                        $warn = (int) ($counts[$key]['warn'] ?? 0);
                        $opt_label = $label;
                        if ($err > 0) {
                            $opt_label = sprintf(
                                /* translators: 1: tên nhóm cài đặt, 2: số lỗi */
                                __('%1$s (%2$d lỗi)', 'laca'),
                                $label,
                                $err
                            );
                        } elseif ($warn > 0) {
                            $opt_label = sprintf(
                                /* translators: 1: tên nhóm cài đặt, 2: số cảnh báo */
                                __('%1$s (%2$d cảnh báo)', 'laca'),
                                $label,
                                $warn
                            );
                        }
                        ?>
                        <option
                            value="<?php echo esc_attr($key); ?>"
                            data-url="<?php echo esc_url(self::tabUrl($key)); ?>"
                            <?php selected($key, $active_tab); ?>
                        ><?php echo esc_html($opt_label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="lix-settings__layout">
                <?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toàn bộ HTML đã escape 100% trong renderNavHtml().
                echo self::renderNavHtml($active_tab);
                ?>
                <div class="lix-settings__main">
                    <input type="hidden" name="<?php echo esc_attr(self::TAB_QUERY_VAR); ?>" value="<?php echo esc_attr($active_tab); ?>">
        <?php
    }

    /**
     * Đóng bố cục Phương án B sau khi WooCommerce render xong bảng field.
     */
    public function renderLayoutEnd(): void
    {
        global $current_section;

        if ($current_section !== Names::section()) {
            return;
        }
        ?>
                    <p class="lix-settings__save-hint">
                        <?php esc_html_e('Chỉ lưu cài đặt thuộc nhóm đang mở — dữ liệu ở các nhóm khác được giữ nguyên.', 'laca'); ?>
                    </p>
                </div>
            </div>
        </div>
        <?php
        if (class_exists(ShopGuide::class)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toàn bộ HTML đã escape 100% trong LixShopGuide::renderDrawerHtml().
            echo ShopGuide::renderDrawerHtml();
        }
    }

    /**
     * Render phần mở thẻ nhóm / thẻ hãng vận chuyển (`type => lix_card_start`).
     *
     * @param array<string, mixed> $field
     */
    public function renderCardStart(array $field): void
    {
        $title = (string) ($field['title'] ?? '');
        $desc = (string) ($field['desc'] ?? '');
        $toggle_id = (string) ($field['toggle_id'] ?? '');
        $enabled = !empty($field['enabled']);
        $health_id = (string) ($field['health_id'] ?? '');
        $webhook_html = (string) ($field['webhook_html'] ?? '');
        $guide_anchor = (string) ($field['guide'] ?? '');
        $guide_link = ($guide_anchor !== '' && class_exists(ShopGuide::class))
            ? ShopGuide::helpLink($guide_anchor, 'card')
            : '';

        $overview = self::healthOverview();
        $check = ($health_id !== '' && isset($overview['by_id'][$health_id]))
            ? $overview['by_id'][$health_id]
            : null;

        $severity = is_array($check) ? (string) ($check['severity'] ?? '') : '';
        if ($toggle_id !== '' && !$enabled) {
            $severity = 'off';
        }

        $status_label = '';
        $status_line = $desc;
        if (is_array($check)) {
            $check_detail = (string) ($check['detail'] ?? '');
            if ($severity === 'error') {
                $status_label = __('Chưa sẵn sàng', 'laca');
                if ($check_detail !== '') {
                    $status_line = $check_detail;
                }
            } elseif ($severity === 'warn') {
                $status_label = __('Cần kiểm tra', 'laca');
                if ($check_detail !== '') {
                    $status_line = $check_detail;
                }
            } elseif ($severity === 'ok') {
                $status_label = __('Sẵn sàng', 'laca');
                if ($toggle_id !== '' && $check_detail !== '') {
                    $status_line = $check_detail;
                }
            } elseif ($severity === 'off' && $toggle_id !== '') {
                $status_label = __('Đang tắt', 'laca');
            }
        } elseif ($toggle_id !== '') {
            $status_label = $enabled ? __('Đang bật', 'laca') : __('Đang tắt', 'laca');
        }

        $card_classes = ['lix-settings__card'];
        if (in_array($severity, ['error', 'warn', 'off'], true)) {
            $card_classes[] = 'lix-settings__card--' . $severity;
        }

        $body_id = 'lix_card_body_' . sanitize_key((string) ($field['id'] ?? $title));
        $switch_id = $toggle_id !== '' ? 'lix_switch_' . sanitize_key($toggle_id) : '';
        ?>
        <section
            class="<?php echo esc_attr(implode(' ', $card_classes)); ?>"
            data-lix-card="<?php echo esc_attr((string) ($field['id'] ?? '')); ?>"
            <?php echo $toggle_id !== '' ? 'data-lix-toggle-target="' . esc_attr($toggle_id) . '"' : ''; ?>
        >
            <div class="lix-settings__card-head">
                <div class="lix-settings__card-meta">
                    <div class="lix-settings__card-title-row">
                        <h3 class="lix-settings__card-title"><?php echo esc_html($title); ?></h3>
                        <?php if ($status_label !== '' && $severity !== '') : ?>
                            <span class="lix-settings__status lix-settings__status--<?php echo esc_attr($severity); ?>">
                                <?php echo esc_html($status_label); ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if ($status_line !== '') : ?>
                        <p class="lix-settings__card-status-line<?php echo $severity === 'error' ? ' lix-settings__card-status-line--error' : ''; ?>">
                            <?php echo esc_html($status_line); ?>
                        </p>
                    <?php endif; ?>
                </div>
                <?php if ($guide_link !== '' || $toggle_id !== '') : ?>
                    <div class="lix-settings__card-head-actions">
                        <?php
                        if ($guide_link !== '') {
                            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Đã escape 100% trong LixShopGuide::helpLink().
                            echo $guide_link;
                        }
                        ?>
                        <?php if ($toggle_id !== '') : ?>
                            <label class="lix-settings__switch" for="<?php echo esc_attr($switch_id); ?>">
                                <span
                                    class="lix-settings__switch-label"
                                    data-lix-switch-label="1"
                                    data-on-label="<?php esc_attr_e('Đang bật', 'laca'); ?>"
                                    data-off-label="<?php esc_attr_e('Tắt', 'laca'); ?>"
                                >
                                    <?php echo esc_html($enabled ? __('Đang bật', 'laca') : __('Tắt', 'laca')); ?>
                                </span>
                                <span class="lix-settings__switch-control">
                                    <input
                                        class="lix-settings__switch-input screen-reader-text"
                                        id="<?php echo esc_attr($switch_id); ?>"
                                        type="checkbox"
                                        role="switch"
                                        aria-controls="<?php echo esc_attr($body_id); ?>"
                                        aria-expanded="<?php echo $enabled ? 'true' : 'false'; ?>"
                                        data-lix-switch="1"
                                        <?php checked($enabled); ?>
                                    >
                                    <span class="lix-settings__switch-track" aria-hidden="true">
                                        <span class="lix-settings__switch-thumb"></span>
                                    </span>
                                </span>
                            </label>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="lix-settings__card-body" id="<?php echo esc_attr($body_id); ?>">
                <?php if ($webhook_html !== '') : ?>
                    <p class="lix-settings__webhook"><?php echo wp_kses_post($webhook_html); ?></p>
                <?php endif; ?>
                <?php
                if (($field['id'] ?? '') === 'lix_warehouse_sender_card' && class_exists(ShopGuide::class)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toàn bộ HTML đã escape 100% trong renderGhnLookupWidget().
                    echo ShopGuide::renderGhnLookupWidget();
                }
                ?>
                <table class="form-table">
        <?php
    }

    /**
     * Render phần đóng thẻ (`type => lix_card_end`).
     *
     * @param array<string, mixed> $field
     */
    public function renderCardEnd(array $field): void
    {
        unset($field);
        ?>
                </table>
            </div>
        </section>
        <?php
    }

    /**
     * Render khung ghi chú thông tin (`type => lix_note`, vd VNPost nhập tay).
     *
     * @param array<string, mixed> $field
     */
    public function renderNoteField(array $field): void
    {
        $title = (string) ($field['title'] ?? '');
        $desc = (string) ($field['desc'] ?? '');
        $guide_anchor = (string) ($field['guide'] ?? '');
        $guide_link = ($guide_anchor !== '' && class_exists(ShopGuide::class))
            ? ShopGuide::helpLink($guide_anchor, 'card')
            : '';
        ?>
        <div class="lix-settings__note">
            <svg class="lix-settings__note-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <circle cx="12" cy="12" r="10"></circle>
                <path d="M12 16v-4"></path>
                <path d="M12 8h.01"></path>
            </svg>
            <p class="lix-settings__note-text">
                <?php if ($title !== '') : ?>
                    <strong><?php echo esc_html($title); ?>:</strong>
                <?php endif; ?>
                <?php echo esc_html($desc); ?>
            </p>
            <?php
            if ($guide_link !== '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Đã escape 100% trong LixShopGuide::helpLink().
                echo $guide_link;
            }
            ?>
        </div>
        <?php
    }

    /**
     * Nối link hướng dẫn cấp ô vào phần mô tả `desc` của trường cài đặt WooCommerce.
     */
    private static function descWithGuide(string $desc, string $anchor): string
    {
        if (!class_exists(ShopGuide::class)) {
            return $desc;
        }

        return $desc . ShopGuide::helpLink($anchor, 'field');
    }

    /**
     * Dọn cache OAuth token UPS mỗi khi admin lưu trang cài đặt Lix (tránh dùng token của app/tài khoản cũ).
     */
    public function afterSaveSettings(): void
    {
        if (class_exists(UpsClient::class)) {
            UpsClient::clearAllTokenCaches();
        }
    }

    /**
     * Đọc option cài đặt Shop theo key logical (vd `bank_bin`, `ghn_token`, `ship_sender_name`).
     * Tương thích ngược: key cũ bắt đầu bằng `lix_` được tra ngược qua `Names::fromLegacyOption()`.
     *
     * @param string $key     Key logical (hoặc tên option cũ `lix_*`).
     * @param mixed  $default Giá trị mặc định khi chưa lưu trong DB.
     * @return mixed
     */
    public static function get(string $key, $default = '')
    {
        $option_name = Names::resolveOption($key);
        if ($option_name === null) {
            if (function_exists('_doing_it_wrong')) {
                _doing_it_wrong(
                    __METHOD__,
                    esc_html(sprintf('Unknown Shop option "%s".', $key)),
                    '2.0.0'
                );
            }

            return $default;
        }

        $value = get_option($option_name, false);

        return $value === false ? $default : $value;
    }

    /**
     * ID trang tra cứu đơn hàng (chứa shortcode `[woocommerce_order_tracking]`).
     */
    public static function trackingPageId(): int
    {
        return absint(self::get('tracking_page_id', 0));
    }

    /**
     * Lấy URL trang tra cứu đơn hàng theo ngôn ngữ (hỗ trợ Polylang).
     *
     * - Trang chưa chọn, không tồn tại hoặc không ở trạng thái `publish` → trả rỗng.
     * - Khi có Polylang: dùng `pll_get_post($id, $slug)` theo `$lang` (chấp nhận cả slug `en`/`vi`
     *   lẫn locale `en_US`/`vi_VN`), nếu chưa có bản dịch publish thì rơi về trang gốc.
     * - Trang thiếu shortcode `[woocommerce_order_tracking]` vẫn trả URL (health check sẽ cảnh báo riêng).
     */
    public static function trackingPageUrl(?string $lang = null): string
    {
        $id = self::trackingPageId();
        if ($id <= 0) {
            return '';
        }

        if (function_exists('pll_get_post')) {
            $slug = '';
            if ($lang !== null && trim($lang) !== '') {
                $clean = strtolower(trim($lang));
                $slug = strpos($clean, '_') !== false ? explode('_', $clean)[0] : $clean;
                $slug = sanitize_key($slug);
            } elseif (function_exists('pll_current_language')) {
                $cur = pll_current_language('slug');
                if (is_string($cur) && $cur !== '') {
                    $slug = sanitize_key($cur);
                }
            }

            if ($slug !== '') {
                $translated_id = absint(pll_get_post($id, $slug));
                if ($translated_id > 0 && get_post_status($translated_id) === 'publish') {
                    $id = $translated_id;
                }
            }
        }

        $post = get_post($id);
        if (!$post instanceof WP_Post || $post->post_status !== 'publish') {
            return '';
        }

        $url = get_permalink($post);

        return is_string($url) ? $url : '';
    }

    /**
     * Thông tin người gửi quốc tế (tiếng Anh không dấu, quốc gia cố định VN).
     *
     * @return array{
     *     company: string,
     *     contact: string,
     *     phone: string,
     *     email: string,
     *     address_1: string,
     *     address_2: string,
     *     city: string,
     *     postcode: string,
     *     state: string,
     *     country: string,
     *     tax_id: string
     * }
     */
    public static function intlShipper(): array
    {
        return [
            'company'   => trim(sanitize_text_field((string) self::get('ship_intl_company', ''))),
            'contact'   => trim(sanitize_text_field((string) self::get('ship_intl_contact', ''))),
            'phone'     => trim(sanitize_text_field((string) self::get('ship_intl_phone', ''))),
            'email'     => sanitize_email((string) self::get('ship_intl_email', '')),
            'address_1' => trim(sanitize_text_field((string) self::get('ship_intl_address_1', ''))),
            'address_2' => trim(sanitize_text_field((string) self::get('ship_intl_address_2', ''))),
            'city'      => trim(sanitize_text_field((string) self::get('ship_intl_city', ''))),
            'postcode'  => trim(sanitize_text_field((string) self::get('ship_intl_postcode', ''))),
            'state'     => trim(sanitize_text_field((string) self::get('ship_intl_state', ''))),
            'country'   => 'VN',
            'tax_id'    => trim(sanitize_text_field((string) self::get('ship_intl_tax_id', ''))),
        ];
    }

    /**
     * Điều kiện giao hàng Incoterm quốc tế (`DAP` mặc định hoặc `DDP`).
     */
    public static function intlIncoterm(): string
    {
        $val = strtoupper(trim((string) self::get('ship_intl_incoterm', 'DAP')));

        return $val === 'DDP' ? 'DDP' : 'DAP';
    }

    /**
     * Phần trăm phụ phí cước quốc tế (mặc định 10%, giới hạn 0–100%).
     */
    public static function intlSurchargePct(): float
    {
        $raw = self::get('ship_intl_surcharge_pct', 10);
        if ($raw === '' || $raw === null) {
            return 0.0;
        }

        return max(0.0, min(100.0, (float) $raw));
    }

    /**
     * Danh sách mã quốc gia ISO2 bị chặn giao hàng quốc tế (in hoa).
     *
     * @return string[]
     */
    public static function intlBlockedCountries(): array
    {
        $raw = self::get('ship_intl_blocked_countries', []);
        if (is_string($raw)) {
            $raw = $raw !== '' ? explode(',', $raw) : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $codes = [];
        foreach ($raw as $code) {
            $clean = strtoupper(trim((string) $code));
            if (preg_match('/^[A-Z]{2}$/', $clean) === 1) {
                $codes[] = $clean;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Kiểm tra đã bật tích hợp DHL Express chưa.
     */
    public static function isDhlEnabled(): bool
    {
        return self::get('dhl_enabled', 'no') === 'yes';
    }

    /**
     * Kiểm tra DHL Express đang ở chế độ sandbox (mặc định có).
     */
    public static function isDhlSandbox(): bool
    {
        return self::get('dhl_sandbox', 'yes') === 'yes';
    }

    /**
     * Kiểm tra hằng số `LIX_DHL_API_KEY` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasDhlApiKeyConstant(): bool
    {
        return defined('LIX_DHL_API_KEY')
            && is_string(constant('LIX_DHL_API_KEY'))
            && trim((string) constant('LIX_DHL_API_KEY')) !== '';
    }

    /**
     * Lấy DHL Express API Key (ưu tiên hằng số `LIX_DHL_API_KEY`).
     */
    public static function dhlApiKey(): string
    {
        if (self::hasDhlApiKeyConstant()) {
            return trim((string) constant('LIX_DHL_API_KEY'));
        }

        return trim((string) self::get('dhl_api_key', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_DHL_API_SECRET` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasDhlApiSecretConstant(): bool
    {
        return defined('LIX_DHL_API_SECRET')
            && is_string(constant('LIX_DHL_API_SECRET'))
            && trim((string) constant('LIX_DHL_API_SECRET')) !== '';
    }

    /**
     * Lấy DHL Express API Secret (ưu tiên hằng số `LIX_DHL_API_SECRET`).
     */
    public static function dhlApiSecret(): string
    {
        if (self::hasDhlApiSecretConstant()) {
            return trim((string) constant('LIX_DHL_API_SECRET'));
        }

        return trim((string) self::get('dhl_api_secret', ''));
    }

    /**
     * Lấy số tài khoản shipper DHL Express (9 chữ số).
     */
    public static function dhlAccountNumber(): string
    {
        return trim(sanitize_text_field((string) self::get('dhl_account_number', '')));
    }

    /**
     * URL API gốc MyDHL API theo chế độ sandbox/live.
     */
    public static function dhlBaseUrl(): string
    {
        return self::isDhlSandbox()
            ? 'https://express.api.dhl.com/mydhlapi/test/'
            : 'https://express.api.dhl.com/mydhlapi/';
    }

    /**
     * Danh sách mã sản phẩm DHL Express cho phép (VD: `['P']`; rỗng = hiển thị tất cả).
     *
     * @return string[]
     */
    public static function dhlAllowedProducts(): array
    {
        $raw = (string) self::get('dhl_products', '');
        if (trim($raw) === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $raw) as $part) {
            $clean = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($part)));
            if ($clean !== '') {
                $codes[] = $clean;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Có yêu cầu DHL tự sinh hoá đơn thương mại (commercial invoice PDF) khi tạo vận đơn không.
     */
    public static function isDhlInvoiceEnabled(): bool
    {
        return self::get('dhl_invoice', 'yes') === 'yes';
    }

    /**
     * DHL Express sẵn sàng khi đã bật, có API key + secret + số tài khoản, đủ thông tin người gửi quốc tế
     * và có tỷ giá VND/USD > 0 (khi cửa hàng dùng VND).
     */
    public static function isDhlReady(): bool
    {
        if (
            !self::isDhlEnabled()
            || self::dhlApiKey() === ''
            || self::dhlApiSecret() === ''
            || self::dhlAccountNumber() === ''
        ) {
            return false;
        }

        $shipper = self::intlShipper();
        foreach (['company', 'phone', 'address_1', 'city', 'postcode'] as $req_key) {
            if ($shipper[$req_key] === '') {
                return false;
            }
        }

        if (class_exists(Money::class) && Money::storeCurrency() === 'VND' && Money::usdVndRate() <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Giữ nguyên DHL API Secret cũ khi admin lưu trang cài đặt mà để trống ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeDhlApiSecret($value, $option, $raw_value): string
    {
        if (self::hasDhlApiSecretConstant()) {
            return (string) get_option(Names::option('dhl_api_secret'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('dhl_api_secret'), '');
        }

        return $trimmed;
    }

    /**
     * Chuẩn hoá danh sách mã sản phẩm DHL: in hoa, chỉ `[A-Z0-9]`, bỏ trùng.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeDhlProducts($value, $option, $raw_value): string
    {
        $parts = explode(',', (string) $raw_value);
        $clean = [];
        foreach ($parts as $part) {
            $code = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($part)));
            if ($code !== '') {
                $clean[] = $code;
            }
        }

        return implode(',', array_values(array_unique($clean)));
    }

    /**
     * Kiểm tra đã bật tích hợp UPS chưa.
     */
    public static function isUpsEnabled(): bool
    {
        return self::get('ups_enabled', 'no') === 'yes';
    }

    /**
     * Kiểm tra UPS đang ở chế độ sandbox CIE (mặc định có).
     */
    public static function isUpsSandbox(): bool
    {
        return self::get('ups_sandbox', 'yes') === 'yes';
    }

    /**
     * Kiểm tra hằng số `LIX_UPS_CLIENT_ID` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasUpsClientIdConstant(): bool
    {
        return defined('LIX_UPS_CLIENT_ID')
            && is_string(constant('LIX_UPS_CLIENT_ID'))
            && trim((string) constant('LIX_UPS_CLIENT_ID')) !== '';
    }

    /**
     * Lấy UPS OAuth Client ID (ưu tiên hằng số `LIX_UPS_CLIENT_ID`).
     */
    public static function upsClientId(): string
    {
        if (self::hasUpsClientIdConstant()) {
            return trim((string) constant('LIX_UPS_CLIENT_ID'));
        }

        return trim((string) self::get('ups_client_id', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_UPS_CLIENT_SECRET` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasUpsClientSecretConstant(): bool
    {
        return defined('LIX_UPS_CLIENT_SECRET')
            && is_string(constant('LIX_UPS_CLIENT_SECRET'))
            && trim((string) constant('LIX_UPS_CLIENT_SECRET')) !== '';
    }

    /**
     * Lấy UPS OAuth Client Secret (ưu tiên hằng số `LIX_UPS_CLIENT_SECRET`).
     */
    public static function upsClientSecret(): string
    {
        if (self::hasUpsClientSecretConstant()) {
            return trim((string) constant('LIX_UPS_CLIENT_SECRET'));
        }

        return trim((string) self::get('ups_client_secret', ''));
    }

    /**
     * Lấy mã tài khoản shipper UPS (6 ký tự chữ và số in hoa).
     */
    public static function upsShipperNumber(): string
    {
        $raw = strtoupper(trim((string) self::get('ups_shipper_number', '')));

        return substr((string) preg_replace('/[^A-Z0-9]/', '', $raw), 0, 6);
    }

    /**
     * Host gốc UPS API theo chế độ CIE (sandbox) hoặc production.
     */
    public static function upsBaseUrl(): string
    {
        return self::isUpsSandbox()
            ? 'https://wwwcie.ups.com'
            : 'https://onlinetools.ups.com';
    }

    /**
     * Danh sách mã dịch vụ UPS cho phép (VD: `['65', '07']`; rỗng = hiển thị tất cả).
     *
     * @return string[]
     */
    public static function upsAllowedServices(): array
    {
        $raw = (string) self::get('ups_services', '');
        if (trim($raw) === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $raw) as $part) {
            $clean = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($part)));
            if ($clean !== '') {
                $codes[] = $clean;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Có yêu cầu và sử dụng giá thoả thuận (Negotiated Rates) của tài khoản UPS không.
     */
    public static function isUpsNegotiated(): bool
    {
        return self::get('ups_negotiated', 'no') === 'yes';
    }

    /**
     * UPS sẵn sàng khi đã bật, có Client ID + Client Secret + Shipper Number, đủ thông tin người gửi quốc tế
     * (`company`, `phone`, `address_1`, `city`, `country`) và có tỷ giá VND/USD > 0 (khi cửa hàng dùng VND).
     */
    public static function isUpsReady(): bool
    {
        if (
            !self::isUpsEnabled()
            || self::upsClientId() === ''
            || self::upsClientSecret() === ''
            || self::upsShipperNumber() === ''
        ) {
            return false;
        }

        $shipper = self::intlShipper();
        foreach (['company', 'phone', 'address_1', 'city', 'country'] as $req_key) {
            if ($shipper[$req_key] === '') {
                return false;
            }
        }

        if (class_exists(Money::class) && Money::storeCurrency() === 'VND' && Money::usdVndRate() <= 0) {
            return false;
        }

        return true;
    }

    /**
     * Giữ nguyên UPS Client Secret cũ khi admin lưu trang cài đặt mà để trống ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeUpsClientSecret($value, $option, $raw_value): string
    {
        if (class_exists(UpsClient::class)) {
            UpsClient::clearTokenCache();
        }

        if (self::hasUpsClientSecretConstant()) {
            return (string) get_option(Names::option('ups_client_secret'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('ups_client_secret'), '');
        }

        return $trimmed;
    }

    /**
     * Chuẩn hoá Shipper Number UPS: in hoa, chỉ giữ `[A-Z0-9]`, tối đa 6 ký tự.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeUpsShipperNumber($value, $option, $raw_value): string
    {
        if (class_exists(UpsClient::class)) {
            UpsClient::clearTokenCache();
        }

        $clean = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) $raw_value)));

        return substr($clean, 0, 6);
    }

    /**
     * Chuẩn hoá danh sách mã dịch vụ UPS: in hoa, chỉ `[A-Z0-9]`, bỏ trùng.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeUpsServices($value, $option, $raw_value): string
    {
        $parts = explode(',', (string) $raw_value);
        $clean = [];
        foreach ($parts as $part) {
            $code = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($part)));
            if ($code !== '') {
                $clean[] = $code;
            }
        }

        return implode(',', array_values(array_unique($clean)));
    }

    /**
     * Kiểm tra đã bật GHN chưa.
     */
    public static function isGhnEnabled(): bool
    {
        return self::get('ghn_enabled', 'no') === 'yes';
    }

    /**
     * Kiểm tra GHN đang ở chế độ sandbox (mặc định có).
     */
    public static function isGhnSandbox(): bool
    {
        return self::get('ghn_sandbox', 'yes') === 'yes';
    }

    /**
     * Kiểm tra hằng số `LIX_GHN_TOKEN` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasGhnTokenConstant(): bool
    {
        return defined('LIX_GHN_TOKEN')
            && is_string(constant('LIX_GHN_TOKEN'))
            && trim((string) constant('LIX_GHN_TOKEN')) !== '';
    }

    /**
     * Lấy GHN API Token (ưu tiên hằng số `LIX_GHN_TOKEN`).
     */
    public static function ghnToken(): string
    {
        if (self::hasGhnTokenConstant()) {
            return trim((string) constant('LIX_GHN_TOKEN'));
        }

        return trim((string) self::get('ghn_token', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_GHN_SHOP_ID` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasGhnShopIdConstant(): bool
    {
        return defined('LIX_GHN_SHOP_ID')
            && (int) constant('LIX_GHN_SHOP_ID') > 0;
    }

    /**
     * Lấy GHN Shop ID (ưu tiên hằng số `LIX_GHN_SHOP_ID`).
     */
    public static function ghnShopId(): int
    {
        if (self::hasGhnShopIdConstant()) {
            return (int) constant('LIX_GHN_SHOP_ID');
        }

        return absint(self::get('ghn_shop_id', 0));
    }

    /**
     * Dữ liệu địa chỉ hành chính VN ở checkout dùng master-data GHN nên sẵn sàng
     * khi đã có GHN Token + Shop ID (KHÔNG phụ thuộc cờ bật giao GHN).
     */
    public static function isVnAddressReady(): bool
    {
        return self::ghnToken() !== '' && self::ghnShopId() > 0;
    }

    /**
     * GHN chỉ sẵn sàng khi đã bật, có token, shop_id và địa chỉ kho gửi hợp lệ.
     */
    public static function isGhnReady(): bool
    {
        if (!self::isGhnEnabled() || !self::isVnAddressReady()) {
            return false;
        }

        $ward_code = trim((string) self::get('ship_sender_ward_code', ''));
        if ($ward_code === '') {
            return false;
        }

        $is_new_mode = class_exists(GhnAddress::class) && GhnAddress::isNewMode();
        if ($is_new_mode) {
            return absint(self::get('ship_sender_province_id', 0)) > 0;
        }

        return absint(self::get('ship_sender_district_id', 0)) > 0;
    }

    /**
     * URL API gốc của GHN theo chế độ sandbox/live.
     */
    public static function ghnBaseUrl(): string
    {
        return self::isGhnSandbox()
            ? 'https://dev-online-gateway.ghn.vn/shiip/public-api/'
            : 'https://online-gateway.ghn.vn/shiip/public-api/';
    }

    /**
     * URL in nhãn A5 của GHN theo chế độ sandbox/live.
     */
    public static function ghnPrintBaseUrl(): string
    {
        return self::isGhnSandbox()
            ? 'https://dev-online-gateway.ghn.vn/a5/public-api/printA5'
            : 'https://online-gateway.ghn.vn/a5/public-api/printA5';
    }

    /**
     * Secret webhook dùng chung theo mã hãng (`lix_{carrier}_webhook_secret`, tự sinh 32 ký tự lần đầu).
     */
    public static function webhookSecret(string $carrier_id): string
    {
        $slug = sanitize_key($carrier_id);
        if ($slug === '') {
            return '';
        }

        $logical = $slug . '_webhook_secret';
        if (!Names::hasOption($logical)) {
            return '';
        }

        $option_key = Names::option($logical);
        $secret = trim((string) get_option($option_key, ''));
        if ($secret === '') {
            $secret = wp_generate_password(32, false);
            update_option($option_key, $secret, false);
        }

        return $secret;
    }

    /**
     * Secret webhook GHN (giữ tương thích, gọi lại `webhookSecret('ghn')`).
     */
    public static function ghnWebhookSecret(): string
    {
        return self::webhookSecret('ghn');
    }

    /**
     * Giữ nguyên GHN token cũ khi admin lưu trang cài đặt mà để trống ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeGhnToken($value, $option, $raw_value): string
    {
        if (self::hasGhnTokenConstant()) {
            return (string) get_option(Names::option('ghn_token'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('ghn_token'), '');
        }

        return sanitize_text_field($trimmed);
    }

    /**
     * Kiểm tra đã bật tích hợp Viettel Post chưa.
     */
    public static function isVtpEnabled(): bool
    {
        return self::get('vtp_enabled', 'no') === 'yes';
    }

    /**
     * Kiểm tra Viettel Post đang ở chế độ sandbox (mặc định có).
     */
    public static function isVtpSandbox(): bool
    {
        return self::get('vtp_sandbox', 'yes') === 'yes';
    }

    /**
     * URL API gốc của Viettel Post theo chế độ sandbox/live.
     */
    public static function vtpBaseUrl(): string
    {
        return self::isVtpSandbox()
            ? 'https://partnerdev.viettelpost.vn/v2/'
            : 'https://partner.viettelpost.vn/v2/';
    }

    /**
     * Kiểm tra hằng số `LIX_VTP_TOKEN` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasVtpTokenConstant(): bool
    {
        return defined('LIX_VTP_TOKEN')
            && is_string(constant('LIX_VTP_TOKEN'))
            && trim((string) constant('LIX_VTP_TOKEN')) !== '';
    }

    /**
     * Lấy Viettel Post Token dài hạn (ưu tiên hằng số `LIX_VTP_TOKEN`).
     */
    public static function vtpToken(): string
    {
        if (self::hasVtpTokenConstant()) {
            return trim((string) constant('LIX_VTP_TOKEN'));
        }

        return trim((string) self::get('vtp_token', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_VTP_USERNAME` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasVtpUsernameConstant(): bool
    {
        return defined('LIX_VTP_USERNAME')
            && is_string(constant('LIX_VTP_USERNAME'))
            && trim((string) constant('LIX_VTP_USERNAME')) !== '';
    }

    /**
     * Lấy tài khoản đăng nhập Viettel Post (ưu tiên hằng số `LIX_VTP_USERNAME`).
     */
    public static function vtpUsername(): string
    {
        if (self::hasVtpUsernameConstant()) {
            return trim((string) constant('LIX_VTP_USERNAME'));
        }

        return trim((string) self::get('vtp_username', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_VTP_PASSWORD` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasVtpPasswordConstant(): bool
    {
        return defined('LIX_VTP_PASSWORD')
            && is_string(constant('LIX_VTP_PASSWORD'))
            && trim((string) constant('LIX_VTP_PASSWORD')) !== '';
    }

    /**
     * Lấy mật khẩu đăng nhập Viettel Post (ưu tiên hằng số `LIX_VTP_PASSWORD`).
     */
    public static function vtpPassword(): string
    {
        if (self::hasVtpPasswordConstant()) {
            return trim((string) constant('LIX_VTP_PASSWORD'));
        }

        return trim((string) self::get('vtp_password', ''));
    }

    /**
     * Kiểm tra đã cấu hình ít nhất 1 cách xác thực Viettel Post (token dài hạn hoặc user + pass).
     */
    public static function hasVtpAuth(): bool
    {
        return self::vtpToken() !== ''
            || (self::vtpUsername() !== '' && self::vtpPassword() !== '');
    }

    /**
     * Lấy mã kho gửi Viettel Post (`GROUPADDRESS_ID`).
     */
    public static function vtpInventoryId(): int
    {
        return absint(self::get('vtp_inventory_id', 0));
    }

    /**
     * Danh sách mã dịch vụ Viettel Post cho phép (mảng rỗng = hiển thị tất cả).
     *
     * @return string[]
     */
    public static function vtpAllowedServices(): array
    {
        $raw = (string) self::get('vtp_services', '');
        if (trim($raw) === '') {
            return [];
        }

        $codes = [];
        foreach (explode(',', $raw) as $part) {
            $clean = (string) preg_replace('/[^A-Z0-9_]/', '', strtoupper(trim($part)));
            if ($clean !== '') {
                $codes[] = $clean;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Ghi chú giao hàng gửi kèm vận đơn Viettel Post.
     */
    public static function vtpOrderNote(): string
    {
        return sanitize_text_field((string) self::get('vtp_order_note', ''));
    }

    /**
     * Secret webhook Viettel Post (dùng chung `webhookSecret('viettelpost')`).
     */
    public static function vtpWebhookSecret(): string
    {
        return self::webhookSecret('viettelpost');
    }

    /**
     * Viettel Post sẵn sàng khi đã bật, có xác thực, có mã kho và nguồn địa chỉ VN sẵn sàng.
     */
    public static function isVtpReady(): bool
    {
        return self::isVtpEnabled()
            && self::hasVtpAuth()
            && self::vtpInventoryId() > 0
            && self::isVnAddressReady();
    }

    /**
     * Giữ nguyên Viettel Post token cũ khi admin lưu trang cài đặt mà để trống ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeVtpToken($value, $option, $raw_value): string
    {
        if (self::hasVtpTokenConstant()) {
            return (string) get_option(Names::option('vtp_token'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('vtp_token'), '');
        }

        return sanitize_text_field($trimmed);
    }

    /**
     * Giữ nguyên mật khẩu Viettel Post cũ khi admin lưu trang cài đặt mà để trống ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeVtpPassword($value, $option, $raw_value): string
    {
        if (self::hasVtpPasswordConstant()) {
            return (string) get_option(Names::option('vtp_password'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('vtp_password'), '');
        }

        return $trimmed;
    }

    /**
     * Chuẩn hoá danh sách mã dịch vụ Viettel Post: in hoa, chỉ `[A-Z0-9_]`, bỏ trùng.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     */
    public function sanitizeVtpServices($value, $option, $raw_value): string
    {
        $parts = explode(',', (string) $raw_value);
        $clean = [];
        foreach ($parts as $part) {
            $code = (string) preg_replace('/[^A-Z0-9_]/', '', strtoupper(trim($part)));
            if ($code !== '') {
                $clean[] = $code;
            }
        }

        return implode(',', array_values(array_unique($clean)));
    }

    /**
     * Kiểm tra đã bật tự xác nhận chuyển khoản qua SePay chưa.
     */
    public static function isSepayEnabled(): bool
    {
        return self::get('sepay_enabled', 'no') === 'yes';
    }

    /**
     * Lấy SePay API Key (ưu tiên hằng số `LIX_SEPAY_API_KEY` trong wp-config.php).
     */
    public static function sepayApiKey(): string
    {
        if (self::hasSepayKeyConstant()) {
            return trim((string) constant('LIX_SEPAY_API_KEY'));
        }

        return trim((string) self::get('sepay_api_key', ''));
    }

    /**
     * Kiểm tra hằng số `LIX_SEPAY_API_KEY` có được khai báo hợp lệ trong wp-config.php không.
     */
    public static function hasSepayKeyConstant(): bool
    {
        return defined('LIX_SEPAY_API_KEY')
            && is_string(constant('LIX_SEPAY_API_KEY'))
            && trim((string) constant('LIX_SEPAY_API_KEY')) !== '';
    }

    /**
     * Giữ nguyên API key cũ khi admin lưu trang cài đặt mà không nhập lại ô password.
     *
     * @param mixed                $value
     * @param array<string, mixed> $option
     * @param mixed                $raw_value
     * @return string
     */
    public function sanitizeSepayApiKey($value, $option, $raw_value): string
    {
        if (self::hasSepayKeyConstant()) {
            return (string) get_option(Names::option('sepay_api_key'), '');
        }

        $trimmed = trim((string) $raw_value);
        if ($trimmed === '') {
            return (string) get_option(Names::option('sepay_api_key'), '');
        }

        return sanitize_text_field($trimmed);
    }

    /**
     * Đăng ký mục con trong WooCommerce › Settings › Advanced.
     *
     * @param array<string, string> $sections
     * @return array<string, string>
     */
    public function addSection(array $sections): array
    {
        $sections[Names::section()] = __('Lix – Tự động hoá đơn hàng', 'laca');

        return $sections;
    }

    /**
     * Khai báo các trường cài đặt theo tab `lix_tab` hiện tại (dùng cho cả render lẫn save).
     *
     * @param array<int, array<string, mixed>> $settings
     * @param string                           $current_section
     * @return array<int, array<string, mixed>>
     */
    public function addSettings(array $settings, string $current_section): array
    {
        if ($current_section !== Names::section()) {
            return $settings;
        }

        return $this->fieldsForTab(self::currentTab());
    }

    /**
     * Trả mảng field WooCommerce cho một tab cụ thể (đã chuẩn hoá theo whitelist).
     *
     * @return array<int, array<string, mixed>>
     */
    public function fieldsForTab(string $tab): array
    {
        switch (self::normalizeTab($tab)) {
            case 'bank':
                return $this->bankTabSettings();
            case 'orders':
                return $this->ordersTabSettings();
            case 'warehouse':
                return $this->warehouseTabSettings();
            case 'domestic':
                return $this->domesticTabSettings();
            case 'intl':
                return $this->intlTabSettings();
            case 'payment':
            default:
                return $this->paymentTabSettings();
        }
    }

    /**
     * Trả danh sách toàn bộ ID field dữ liệu (không tính thẻ cấu trúc) của tất cả 6 tab.
     *
     * @return string[]
     */
    public function allDataFieldIds(): array
    {
        $structural = ['title', 'sectionend', 'lix_card_start', 'lix_card_end', 'lix_note'];
        $ids = [];
        foreach (self::TABS as $tab) {
            foreach ($this->fieldsForTab($tab) as $field) {
                $type = (string) ($field['type'] ?? '');
                $id = (string) ($field['id'] ?? '');
                if ($id === '' || in_array($type, $structural, true) || (($field['is_option'] ?? true) === false)) {
                    continue;
                }
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Tab 1 — Thanh toán (PayPal & tỷ giá VND/USD).
     *
     * @return array<int, array<string, mixed>>
     */
    private function paymentTabSettings(): array
    {
        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_payment_card',
                'title'     => __('PayPal & quy đổi tỷ giá', 'laca'),
                'desc'      => __('Cấu hình phụ phí PayPal và tỷ giá quy đổi VND/USD dùng chung cho PayPal và báo giá vận chuyển quốc tế.', 'laca'),
                'health_id' => 'payment_paypal_usd',
                'guide'     => 'payment-paypal',
            ],
            [
                'title'             => __('Phí giao dịch PayPal (%)', 'laca'),
                'desc'              => __('Phần trăm phụ phí cộng thêm khi khách chọn thanh toán qua PayPal (nhập 0 để tắt).', 'laca'),
                'id'                => Names::option('paypal_fee_percent'),
                'type'              => 'number',
                'default'           => '5',
                'custom_attributes' => [
                    'min'  => '0',
                    'max'  => '100',
                    'step' => '0.01',
                ],
            ],
            [
                'title'             => __('Tỷ giá VND/USD', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Số VND cho 1 USD dùng để quy đổi khi thu PayPal (nên cộng thêm biên an toàn so với tỷ giá ngân hàng).', 'laca'),
                    'payment-paypal'
                ),
                'id'                => Names::option('usd_vnd_rate'),
                'type'              => 'number',
                'default'           => '',
                'custom_attributes' => [
                    'min'  => '1',
                    'step' => '1',
                ],
            ],
            [
                'title'     => __('Danh sách ID cổng PayPal', 'laca'),
                'desc'      => self::descWithGuide(
                    __('Các payment gateway ID chịu phí PayPal, phân tách bằng dấu phẩy.', 'laca'),
                    'payment-paypal'
                ),
                'id'        => Names::option('paypal_gateway_ids'),
                'type'      => 'text',
                'default'   => self::DEFAULT_PAYPAL_GATEWAY_IDS,
                'row_class' => 'lix-full',
            ],
            [
                'title'     => __('Thu PayPal bằng USD', 'laca'),
                'desc'      => __('Quy đổi tổng đơn VND sang USD khi khách thanh toán qua PayPal (PayPal không nhận VND). Chỉ bật sau khi đã thử trên PayPal Sandbox. Hoàn tiền PayPal phải làm tay.', 'laca'),
                'id'        => Names::option('paypal_usd_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_payment_card_end',
            ],
        ];
    }

    /**
     * Tab 2 — Chuyển khoản (VietQR + SePay).
     *
     * @return array<int, array<string, mixed>>
     */
    private function bankTabSettings(): array
    {
        $sepay_webhook_url = esc_html(rest_url(Names::restNamespace() . '/webhook/sepay'));
        $sepay_webhook_html = sprintf(
            /* translators: %s: URL webhook SePay */
            __('URL webhook để dán vào SePay: %s — chọn kiểu chứng thực "API Key" và nhập cùng khoá ở bên dưới.', 'laca'),
            '<code>' . $sepay_webhook_url . '</code>'
        );

        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_bank_vietqr_card',
                'title'     => __('Chuyển khoản ngân hàng (VietQR)', 'laca'),
                'desc'      => __('Thông tin tài khoản nhận chuyển khoản VND và định dạng ảnh mã QR gửi cho khách.', 'laca'),
                'health_id' => 'payment_bacs',
                'guide'     => 'bank-vietqr',
            ],
            [
                'title'   => __('Mã BIN ngân hàng (VietQR)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('Mã BIN 6 chữ số theo chuẩn Napas/VietQR (ví dụ Vietcombank: 970436, Techcombank: 970407, MB: 970422).', 'laca'),
                    'bank-vietqr'
                ),
                'id'      => Names::option('bank_bin'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'   => __('Số tài khoản ngân hàng (VietQR)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('Số tài khoản nhận chuyển khoản VND.', 'laca'),
                    'bank-vietqr'
                ),
                'id'      => Names::option('bank_account_no'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'   => __('Tiền tố mã nội dung chuyển khoản', 'laca'),
                'desc'    => __('Chỉ dùng chữ in hoa và số (A–Z, 0–9), không dấu. Ví dụ: LIX → LIX10235.', 'laca'),
                'id'      => Names::option('order_code_prefix'),
                'type'    => 'text',
                'default' => Names::defaultOrderPrefix(),
            ],
            [
                'title'   => __('Mẫu hình ảnh VietQR', 'laca'),
                'desc'    => __('Chọn bố cục ảnh mã QR hiển thị trên trang cảm ơn, tài khoản khách và email.', 'laca'),
                'id'      => Names::option('bank_qr_template'),
                'type'    => 'select',
                'default' => 'compact2',
                'options' => [
                    'compact2' => __('Compact 2 (mặc định)', 'laca'),
                    'compact'  => __('Compact', 'laca'),
                    'qr_only'  => __('Chỉ mã QR', 'laca'),
                    'print'    => __('Bản in', 'laca'),
                ],
            ],
            [
                'title'     => __('Tên chủ tài khoản (VietQR)', 'laca'),
                'desc'      => self::descWithGuide(
                    __('Viết IN HOA không dấu, đúng theo tên tài khoản ngân hàng.', 'laca'),
                    'bank-vietqr'
                ),
                'id'        => Names::option('bank_account_name'),
                'type'      => 'text',
                'default'   => '',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_bank_vietqr_card_end',
            ],
            [
                'type'         => 'lix_card_start',
                'is_option'    => false,
                'id'           => 'lix_sepay_card',
                'title'        => __('SePay – Tự xác nhận chuyển khoản', 'laca'),
                'desc'         => __('Bật nhận webhook từ SePay để tự động chuyển đơn chuyển khoản sang Đang xử lý khi nhận đủ tiền.', 'laca'),
                'toggle_id'    => Names::option('sepay_enabled'),
                'enabled'      => self::isSepayEnabled(),
                'health_id'    => 'payment_sepay',
                'webhook_html' => $sepay_webhook_html,
                'guide'        => 'bank-sepay',
            ],
            [
                'title'     => __('Tự xác nhận chuyển khoản qua SePay', 'laca'),
                'desc'      => __('Bật nhận webhook từ SePay để tự động chuyển đơn chuyển khoản sang Đang xử lý khi nhận đủ tiền.', 'laca'),
                'id'        => Names::option('sepay_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-toggle-row',
            ],
            $this->sepayApiKeyField(),
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_sepay_card_end',
            ],
        ];
    }

    /**
     * Tab 3 — Đơn hàng (tự huỷ, trang tra cứu, tự tạo vận đơn khi đóng gói).
     *
     * @return array<int, array<string, mixed>>
     */
    private function ordersTabSettings(): array
    {
        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_orders_card',
                'title'     => __('Quy trình xử lý & tra cứu đơn hàng', 'laca'),
                'desc'      => __('Thời hạn tự huỷ đơn chuyển khoản chưa thanh toán, trang tra cứu cho khách vãng lai và tự động tạo vận đơn.', 'laca'),
                'health_id' => 'tracking_page',
                'guide'     => 'orders-tracking-page',
            ],
            [
                'title'             => __('Thời hạn tự huỷ đơn chuyển khoản (giờ)', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Tự huỷ đơn chuyển khoản ngân hàng ở trạng thái Tạm giữ sau số giờ này (nhập 0 để tắt). Hệ thống gửi 1 email nhắc ở mốc nửa thời hạn.', 'laca'),
                    'orders-timeout'
                ),
                'id'                => Names::option('unpaid_timeout_hours'),
                'type'              => 'number',
                'default'           => '48',
                'custom_attributes' => [
                    'min'  => '0',
                    'step' => '1',
                ],
            ],
            [
                'title'    => __('Trang tra cứu đơn hàng', 'laca'),
                'desc'     => self::descWithGuide(
                    __('Trang có shortcode [woocommerce_order_tracking]. Để trống nếu chưa có.', 'laca'),
                    'orders-tracking-page'
                ),
                'id'       => Names::option('tracking_page_id'),
                'type'     => 'single_select_page',
                'default'  => '',
                'class'    => 'wc-enhanced-select-nostd',
                'desc_tip' => false,
            ],
            [
                'title'     => __('Tự tạo vận đơn khi chuyển sang Đang đóng gói', 'laca'),
                'desc'      => self::descWithGuide(
                    __('Chỉ áp dụng cho đơn đã chọn phương thức vận chuyển API hợp lệ; chạy nền qua Action Scheduler.', 'laca'),
                    'orders-auto-create'
                ),
                'id'        => Names::option('ship_auto_create_on_packing'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_orders_card_end',
            ],
        ];
    }

    /**
     * Tab 4 — Kho & gói hàng.
     *
     * @return array<int, array<string, mixed>>
     */
    private function warehouseTabSettings(): array
    {
        $is_new_mode = class_exists(GhnAddress::class) && GhnAddress::isNewMode();

        $fields = [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_warehouse_sender_card',
                'title'     => __('Thông tin kho gửi hàng (Việt Nam)', 'laca'),
                'desc'      => __('Người gửi và mã địa chỉ kho lấy từ hệ thống GHN dùng để báo giá và lấy hàng nội địa.', 'laca'),
                'health_id' => 'warehouse_sender',
                'guide'     => 'warehouse-ghn-codes',
            ],
            [
                'title'   => __('Tên người gửi / kho', 'laca'),
                'id'      => Names::option('ship_sender_name'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'   => __('Số điện thoại kho gửi', 'laca'),
                'id'      => Names::option('ship_sender_phone'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'     => __('Địa chỉ kho gửi', 'laca'),
                'id'        => Names::option('ship_sender_address'),
                'type'      => 'text',
                'default'   => '',
                'row_class' => 'lix-full',
            ],
            [
                'title'   => __('Mã Tỉnh/Thành kho gửi (GHN)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('Nhập ProvinceID lấy từ trang quản trị hoặc API master-data của GHN.', 'laca'),
                    'warehouse-ghn-codes'
                ),
                'id'      => Names::option('ship_sender_province_id'),
                'type'    => 'text',
                'default' => '',
            ],
        ];

        if (!$is_new_mode) {
            $fields[] = [
                'title'   => __('Mã Quận/Huyện kho gửi (GHN)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('Nhập DistrictID lấy từ trang quản trị hoặc API master-data của GHN.', 'laca'),
                    'warehouse-ghn-codes'
                ),
                'id'      => Names::option('ship_sender_district_id'),
                'type'    => 'text',
                'default' => '',
            ];
        }

        return array_merge($fields, [
            [
                'title'   => __('Mã Phường/Xã kho gửi (GHN)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('Nhập WardCode lấy từ trang quản trị hoặc API master-data của GHN.', 'laca'),
                    'warehouse-ghn-codes'
                ),
                'id'      => Names::option('ship_sender_ward_code'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_warehouse_sender_card_end',
            ],
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_warehouse_pack_card',
                'title'     => __('Quy cách đóng gói, bảo hiểm & lưu ý giao hàng', 'laca'),
                'desc'      => __('Khối lượng bao bì, kích thước hộp mặc định và tuỳ chọn khai giá bảo hiểm.', 'laca'),
                'health_id' => 'warehouse_dimensions',
                'guide'     => 'warehouse-sender',
            ],
            [
                'title'             => __('Khối lượng bao bì (gram)', 'laca'),
                'desc'              => __('Cộng thêm vào tổng cân nặng sản phẩm của mỗi đơn hàng.', 'laca'),
                'id'                => Names::option('ship_packaging_weight_g'),
                'type'              => 'number',
                'default'           => '100',
                'custom_attributes' => [
                    'min'  => '0',
                    'step' => '1',
                ],
            ],
            [
                'title'             => __('Cân nặng mặc định mỗi sản phẩm (gram)', 'laca'),
                'desc'              => __('Dùng khi sản phẩm chưa nhập cân nặng trong WooCommerce.', 'laca'),
                'id'                => Names::option('ship_default_item_weight_g'),
                'type'              => 'number',
                'default'           => '250',
                'custom_attributes' => [
                    'min'  => '1',
                    'step' => '1',
                ],
            ],
            [
                'title'             => __('Chiều dài hộp mặc định (cm)', 'laca'),
                'id'                => Names::option('ship_box_length_cm'),
                'type'              => 'number',
                'default'           => '20',
                'custom_attributes' => [
                    'min'  => '1',
                    'step' => '1',
                ],
            ],
            [
                'title'             => __('Chiều rộng hộp mặc định (cm)', 'laca'),
                'id'                => Names::option('ship_box_width_cm'),
                'type'              => 'number',
                'default'           => '15',
                'custom_attributes' => [
                    'min'  => '1',
                    'step' => '1',
                ],
            ],
            [
                'title'             => __('Chiều cao hộp mặc định (cm)', 'laca'),
                'id'                => Names::option('ship_box_height_cm'),
                'type'              => 'number',
                'default'           => '10',
                'custom_attributes' => [
                    'min'  => '1',
                    'step' => '1',
                ],
            ],
            [
                'title'   => __('Lưu ý giao hàng GHN (required_note)', 'laca'),
                'id'      => Names::option('ship_required_note'),
                'type'    => 'select',
                'default' => 'KHONGCHOXEMHANG',
                'options' => [
                    'CHOTHUHANG'         => __('Cho thử hàng', 'laca'),
                    'CHOXEMHANGKHONGTHU' => __('Cho xem hàng không cho thử', 'laca'),
                    'KHONGCHOXEMHANG'    => __('Không cho xem hàng', 'laca'),
                ],
            ],
            [
                'title'     => __('Khai giá bảo hiểm hàng hoá', 'laca'),
                'desc'      => __('Bật để gửi giá trị khai báo bằng tổng tiền hàng sau giảm giá lên đơn vị vận chuyển.', 'laca'),
                'id'        => Names::option('ship_insurance'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_warehouse_pack_card_end',
            ],
        ]);
    }

    /**
     * Tab 5 — Vận chuyển nội địa (GHN, Viettel Post, ghi chú VNPost).
     *
     * @return array<int, array<string, mixed>>
     */
    private function domesticTabSettings(): array
    {
        return array_merge(
            $this->ghnSettings(),
            $this->vtpSettings(),
            [
                [
                    'type'      => 'lix_note',
                    'is_option' => false,
                    'id'        => 'lix_vnpost_manual_note',
                    'title'     => __('VNPost (nhập tay)', 'laca'),
                    'desc'      => __('Không cần cấu hình API. Chọn hãng VNPost và nhập mã vận đơn thủ công ngay trong trang chi tiết đơn hàng.', 'laca'),
                    'guide'     => 'vnpost',
                ],
            ]
        );
    }

    /**
     * Tab 6 — Vận chuyển quốc tế (người gửi & hải quan, DHL Express, UPS).
     *
     * @return array<int, array<string, mixed>>
     */
    private function intlTabSettings(): array
    {
        return array_merge(
            $this->intlShippingSettings(),
            $this->dhlSettings(),
            $this->upsSettings()
        );
    }

    /**
     * Nhóm cài đặt "GHN".
     *
     * @return array<int, array<string, mixed>>
     */
    private function ghnSettings(): array
    {
        $secret = self::ghnWebhookSecret();
        $webhook_url = esc_html(add_query_arg('token', $secret, rest_url(Names::restNamespace() . '/webhook/ghn')));
        $ghn_webhook_html = sprintf(
            /* translators: %s: URL webhook GHN đầy đủ có kèm token */
            __('URL webhook để dán vào GHN: %s', 'laca'),
            '<code>' . $webhook_url . '</code>'
        );

        return [
            [
                'type'         => 'lix_card_start',
                'is_option'    => false,
                'id'           => 'lix_ghn_card',
                'title'        => __('GHN (Giao Hàng Nhanh)', 'laca'),
                'desc'         => __('Kết nối API Giao Hàng Nhanh để báo giá, chọn địa chỉ hành chính VN và tạo vận đơn.', 'laca'),
                'toggle_id'    => Names::option('ghn_enabled'),
                'enabled'      => self::isGhnEnabled(),
                'health_id'    => 'carrier_ghn',
                'webhook_html' => $ghn_webhook_html,
                'guide'        => 'ghn',
            ],
            [
                'title'     => __('Bật tích hợp GHN', 'laca'),
                'desc'      => __('Kích hoạt báo giá GHN, chọn địa chỉ hành chính VN ở checkout và tạo vận đơn GHN.', 'laca'),
                'id'        => Names::option('ghn_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-toggle-row',
            ],
            $this->ghnTokenField(),
            $this->ghnShopIdField(),
            [
                'title'     => __('Chế độ Sandbox (thử nghiệm)', 'laca'),
                'desc'      => self::descWithGuide(
                    __('Gọi môi trường thử nghiệm dev-online-gateway.ghn.vn thay vì môi trường thật.', 'laca'),
                    'ghn'
                ),
                'id'        => Names::option('ghn_sandbox'),
                'type'      => 'checkbox',
                'default'   => 'yes',
                'row_class' => 'lix-full',
            ],
            [
                'title'     => __('Khoá bí mật webhook GHN', 'laca'),
                'desc'      => self::descWithGuide(
                    __('Tự sinh lần đầu; dùng làm tham số ?token= khi cấu hình webhook trên cổng GHN.', 'laca'),
                    'ghn'
                ),
                'id'        => Names::option('ghn_webhook_secret'),
                'type'      => 'text',
                'default'   => $secret,
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_ghn_card_end',
            ],
        ];
    }

    /**
     * Nhóm cài đặt "Viettel Post".
     *
     * @return array<int, array<string, mixed>>
     */
    private function vtpSettings(): array
    {
        $secret = self::vtpWebhookSecret();
        $webhook_url = esc_html(rest_url(Names::restNamespace() . '/webhook/viettelpost'));
        $vtp_webhook_html = sprintf(
            /* translators: %s: URL webhook Viettel Post */
            __('Cần nhập token + ShopID GHN để có danh sách Tỉnh/Quận/Phường (dù không bật giao GHN). URL webhook: %s — nhập chuỗi bí mật bên dưới vào ô Token webhook.', 'laca'),
            '<code>' . $webhook_url . '</code>'
        );

        return [
            [
                'type'         => 'lix_card_start',
                'is_option'    => false,
                'id'           => 'lix_vtp_card',
                'title'        => __('Viettel Post', 'laca'),
                'desc'         => __('Bật công tắc để mở biểu mẫu cấu hình tài khoản, kho gửi và mã dịch vụ Viettel Post.', 'laca'),
                'toggle_id'    => Names::option('vtp_enabled'),
                'enabled'      => self::isVtpEnabled(),
                'health_id'    => 'carrier_viettelpost',
                'webhook_html' => $vtp_webhook_html,
                'guide'        => 'vtp',
            ],
            [
                'title'     => __('Bật tích hợp Viettel Post', 'laca'),
                'desc'      => __('Kích hoạt báo giá Viettel Post ở checkout và tạo vận đơn Viettel Post.', 'laca'),
                'id'        => Names::option('vtp_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-toggle-row',
            ],
            [
                'title'     => __('Chế độ Sandbox (thử nghiệm)', 'laca'),
                'desc'      => __('Gọi môi trường thử nghiệm partnerdev.viettelpost.vn thay vì partner.viettelpost.vn.', 'laca'),
                'id'        => Names::option('vtp_sandbox'),
                'type'      => 'checkbox',
                'default'   => 'yes',
                'row_class' => 'lix-full',
            ],
            $this->vtpTokenField(),
            $this->vtpUsernameField(),
            $this->vtpPasswordField(),
            $this->vtpInventoryField(),
            [
                'title'       => __('Mã dịch vụ Viettel Post cho phép', 'laca'),
                'desc'        => __('Tuỳ chọn, phân cách bằng dấu phẩy (VD: VCN,VTK). Để trống để hiển thị tất cả dịch vụ Viettel Post trả về.', 'laca'),
                'id'          => Names::option('vtp_services'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'VCN,VTK',
            ],
            [
                'title'   => __('Ghi chú giao hàng Viettel Post', 'laca'),
                'desc'    => __('Tuỳ chọn — gửi kèm trường ORDER_NOTE khi tạo vận đơn Viettel Post.', 'laca'),
                'id'      => Names::option('vtp_order_note'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'             => __('Khoá bí mật webhook Viettel Post', 'laca'),
                'desc'              => __('Khai báo URL ở trên tại trang đối tác Viettel Post và nhập chuỗi bí mật này vào ô Token webhook.', 'laca'),
                'id'                => Names::option('viettelpost_webhook_secret'),
                'type'              => 'text',
                'value'             => $secret,
                'default'           => $secret,
                'custom_attributes' => [
                    'readonly' => 'readonly',
                ],
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_vtp_card_end',
            ],
        ];
    }

    /**
     * Nhóm cài đặt "Vận chuyển quốc tế – người gửi & hải quan".
     *
     * @return array<int, array<string, mixed>>
     */
    private function intlShippingSettings(): array
    {
        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_intl_shipper_card',
                'title'     => __('Người gửi quốc tế & hải quan', 'laca'),
                'desc'      => __('Nhập thông tin người gửi bằng tiếng Anh không dấu để in lên nhãn và hoá đơn thương mại (quốc gia xuất khẩu cố định là VN). Tỷ giá quy đổi dùng chung ô "Tỷ giá VND/USD" ở tab Thanh toán.', 'laca'),
                'health_id' => 'intl_hs_code',
                'guide'     => 'intl-sender',
            ],
            [
                'title'       => __('Tên công ty gửi hàng (EN)', 'laca'),
                'id'          => Names::option('ship_intl_company'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'Lix Coffee Roastery',
            ],
            [
                'title'       => __('Người liên hệ (EN)', 'laca'),
                'id'          => Names::option('ship_intl_contact'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'Nguyen Van A',
            ],
            [
                'title'       => __('Số điện thoại quốc tế', 'laca'),
                'desc'        => __('Gồm mã vùng quốc tế, ví dụ: +84901234567.', 'laca'),
                'id'          => Names::option('ship_intl_phone'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => '+84901234567',
            ],
            [
                'title'   => __('Email người gửi', 'laca'),
                'id'      => Names::option('ship_intl_email'),
                'type'    => 'email',
                'default' => '',
            ],
            [
                'title'       => __('Địa chỉ dòng 1 (EN)', 'laca'),
                'id'          => Names::option('ship_intl_address_1'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => '123 Le Loi Street, District 1',
                'row_class'   => 'lix-full',
            ],
            [
                'title'     => __('Địa chỉ dòng 2 (EN, tuỳ chọn)', 'laca'),
                'id'        => Names::option('ship_intl_address_2'),
                'type'      => 'text',
                'default'   => '',
                'row_class' => 'lix-full',
            ],
            [
                'title'       => __('Thành phố (EN)', 'laca'),
                'id'          => Names::option('ship_intl_city'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'Ho Chi Minh City',
            ],
            [
                'title'       => __('Mã bưu chính (Postcode)', 'laca'),
                'id'          => Names::option('ship_intl_postcode'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => '700000',
            ],
            [
                'title'   => __('Tỉnh/Bang (EN, tuỳ chọn)', 'laca'),
                'desc'    => __('Quốc gia xuất khẩu cố định là Việt Nam (VN).', 'laca'),
                'id'      => Names::option('ship_intl_state'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'   => __('Mã số thuế người xuất khẩu (Tax ID / VAT)', 'laca'),
                'desc'    => __('Tuỳ chọn — in lên hoá đơn thương mại khi khai báo hải quan.', 'laca'),
                'id'      => Names::option('ship_intl_tax_id'),
                'type'    => 'text',
                'default' => '',
            ],
            [
                'title'   => __('Điều kiện giao hàng (Incoterm)', 'laca'),
                'desc'    => self::descWithGuide(
                    __('DAP: người nhận trả thuế nhập khẩu tại nước đến. DDP: người gửi trả thuế nhập khẩu (DHL tính thêm dịch vụ DD).', 'laca'),
                    'intl-sender'
                ),
                'id'      => Names::option('ship_intl_incoterm'),
                'type'    => 'select',
                'default' => 'DAP',
                'options' => [
                    'DAP' => __('DAP – Người nhận chịu thuế nhập khẩu (mặc định)', 'laca'),
                    'DDP' => __('DDP – Người gửi chịu thuế nhập khẩu', 'laca'),
                ],
            ],
            [
                'title'             => __('Phụ phí dự phòng cước quốc tế (%)', 'laca'),
                'desc'              => __('Cộng thêm vào cước hãng quy đổi sang VND để dự phòng biến động tỷ giá/phụ phí nhiên liệu (0–100%).', 'laca'),
                'id'                => Names::option('ship_intl_surcharge_pct'),
                'type'              => 'number',
                'default'           => '10',
                'custom_attributes' => [
                    'min'  => '0',
                    'max'  => '100',
                    'step' => '0.1',
                ],
            ],
            [
                'title'     => __('Quốc gia chặn giao hàng quốc tế', 'laca'),
                'desc'      => __('Không hiển thị phương thức vận chuyển quốc tế cho các quốc gia được chọn.', 'laca'),
                'id'        => Names::option('ship_intl_blocked_countries'),
                'type'      => 'multi_select_countries',
                'default'   => [],
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_intl_shipper_card_end',
            ],
        ];
    }

    /**
     * Nhóm cài đặt "DHL Express".
     *
     * @return array<int, array<string, mixed>>
     */
    private function dhlSettings(): array
    {
        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_dhl_card',
                'title'     => __('DHL Express (MyDHL API)', 'laca'),
                'desc'      => __('Kết nối MyDHL API để báo giá quốc tế, tạo vận đơn kèm nhãn PDF / hoá đơn thương mại và cập nhật hành trình định kỳ mỗi 6 giờ.', 'laca'),
                'toggle_id' => Names::option('dhl_enabled'),
                'enabled'   => self::isDhlEnabled(),
                'health_id' => 'carrier_dhl',
                'guide'     => 'dhl',
            ],
            [
                'title'     => __('Bật tích hợp DHL Express', 'laca'),
                'desc'      => __('Kích hoạt báo giá DHL Express ở checkout quốc tế và tạo vận đơn DHL trong quản trị đơn hàng.', 'laca'),
                'id'        => Names::option('dhl_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-toggle-row',
            ],
            [
                'title'     => __('Chế độ Sandbox (thử nghiệm)', 'laca'),
                'desc'      => __('Gọi môi trường thử nghiệm express.api.dhl.com/mydhlapi/test thay vì môi trường thật.', 'laca'),
                'id'        => Names::option('dhl_sandbox'),
                'type'      => 'checkbox',
                'default'   => 'yes',
                'row_class' => 'lix-full',
            ],
            $this->dhlApiKeyField(),
            $this->dhlApiSecretField(),
            [
                'title'       => __('Số tài khoản DHL Express (Account Number)', 'laca'),
                'desc'        => self::descWithGuide(
                    __('Mã tài khoản shipper 9 chữ số do DHL Express cấp.', 'laca'),
                    'dhl'
                ),
                'id'          => Names::option('dhl_account_number'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => '123456789',
            ],
            [
                'title'       => __('Mã sản phẩm DHL cho phép', 'laca'),
                'desc'        => __('Tuỳ chọn, phân cách bằng dấu phẩy (VD: P = Express Worldwide). Để trống để hiển thị tất cả gói dịch vụ DHL trả về.', 'laca'),
                'id'          => Names::option('dhl_products'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => 'P',
            ],
            [
                'title'     => __('Sinh hoá đơn thương mại (Commercial Invoice)', 'laca'),
                'desc'      => __('Yêu cầu DHL Express tự tạo file PDF hoá đơn thương mại kèm theo nhãn vận đơn.', 'laca'),
                'id'        => Names::option('dhl_invoice'),
                'type'      => 'checkbox',
                'default'   => 'yes',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_dhl_card_end',
            ],
        ];
    }

    /**
     * Nhóm cài đặt "UPS".
     *
     * @return array<int, array<string, mixed>>
     */
    private function upsSettings(): array
    {
        return [
            [
                'type'      => 'lix_card_start',
                'is_option' => false,
                'id'        => 'lix_ups_card',
                'title'     => __('UPS (OAuth2 REST API)', 'laca'),
                'desc'      => __('Kết nối UPS REST API (OAuth2 Client Credentials) để báo giá quốc tế, tạo vận đơn, huỷ trước khi quét và cập nhật hành trình mỗi 6 giờ.', 'laca'),
                'toggle_id' => Names::option('ups_enabled'),
                'enabled'   => self::isUpsEnabled(),
                'health_id' => 'carrier_ups',
                'guide'     => 'ups',
            ],
            [
                'title'     => __('Bật tích hợp UPS', 'laca'),
                'desc'      => __('Kích hoạt báo giá UPS ở checkout quốc tế và tạo vận đơn UPS trong quản trị đơn hàng.', 'laca'),
                'id'        => Names::option('ups_enabled'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-toggle-row',
            ],
            [
                'title'     => __('Chế độ Sandbox (CIE)', 'laca'),
                'desc'      => __('Gọi môi trường thử nghiệm wwwcie.ups.com thay vì onlinetools.ups.com.', 'laca'),
                'id'        => Names::option('ups_sandbox'),
                'type'      => 'checkbox',
                'default'   => 'yes',
                'row_class' => 'lix-full',
            ],
            $this->upsClientIdField(),
            $this->upsClientSecretField(),
            [
                'title'             => __('Mã tài khoản gửi hàng UPS (Shipper Number)', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Mã tài khoản UPS gồm 6 ký tự chữ và số (tự động chuyển in hoa).', 'laca'),
                    'ups'
                ),
                'id'                => Names::option('ups_shipper_number'),
                'type'              => 'text',
                'default'           => '',
                'placeholder'       => 'A12345',
                'custom_attributes' => [
                    'maxlength' => '6',
                ],
            ],
            [
                'title'       => __('Mã dịch vụ UPS cho phép', 'laca'),
                'desc'        => __('Tuỳ chọn, phân cách bằng dấu phẩy (VD: 65,07). Để trống để hiển thị tất cả gói dịch vụ UPS trả về.', 'laca'),
                'id'          => Names::option('ups_services'),
                'type'        => 'text',
                'default'     => '',
                'placeholder' => '65,07',
            ],
            [
                'title'     => __('Dùng giá thoả thuận (Negotiated Rates)', 'laca'),
                'desc'      => __('Yêu cầu và áp dụng mức cước thoả thuận theo hợp đồng nếu tài khoản UPS có hỗ trợ.', 'laca'),
                'id'        => Names::option('ups_negotiated'),
                'type'      => 'checkbox',
                'default'   => 'no',
                'row_class' => 'lix-full',
            ],
            [
                'type'      => 'lix_card_end',
                'is_option' => false,
                'id'        => 'lix_ups_card_end',
            ],
        ];
    }

    /**
     * Trường nhập UPS Client ID (ưu tiên hằng LIX_UPS_CLIENT_ID).
     *
     * @return array<string, mixed>
     */
    private function upsClientIdField(): array
    {
        if (self::hasUpsClientIdConstant()) {
            return [
                'title'             => __('UPS Client ID', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_UPS_CLIENT_ID trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'ups'
                ),
                'id'                => Names::option('ups_client_id'),
                'type'              => 'text',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled' => 'disabled',
                ],
            ];
        }

        return [
            'title'   => __('UPS Client ID', 'laca'),
            'desc'    => self::descWithGuide(
                __('Lấy tại developer.ups.com › Apps (hoặc khai báo hằng số LIX_UPS_CLIENT_ID trong wp-config.php).', 'laca'),
                'ups'
            ),
            'id'      => Names::option('ups_client_id'),
            'type'    => 'text',
            'default' => '',
        ];
    }

    /**
     * Trường nhập UPS Client Secret (KHÔNG BAO GIỜ in giá trị ra HTML; ưu tiên LIX_UPS_CLIENT_SECRET).
     *
     * @return array<string, mixed>
     */
    private function upsClientSecretField(): array
    {
        if (self::hasUpsClientSecretConstant()) {
            return [
                'title'             => __('UPS Client Secret', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_UPS_CLIENT_SECRET trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'ups'
                ),
                'id'                => Names::option('ups_client_secret'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $has_saved = trim((string) get_option(Names::option('ups_client_secret'), '')) !== '';
        $desc = $has_saved
            ? __('Đã lưu Client Secret. Để trống nếu không muốn thay đổi; có thể khai báo hằng số LIX_UPS_CLIENT_SECRET trong wp-config.php.', 'laca')
            : __('Lấy tại developer.ups.com › Apps (hoặc khai báo hằng số LIX_UPS_CLIENT_SECRET trong wp-config.php).', 'laca');

        return [
            'title'             => __('UPS Client Secret', 'laca'),
            'desc'              => self::descWithGuide($desc, 'ups'),
            'id'                => Names::option('ups_client_secret'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $has_saved ? '••••••••' : '',
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }

    /**
     * Trường nhập DHL API Key (ưu tiên hằng LIX_DHL_API_KEY).
     *
     * @return array<string, mixed>
     */
    private function dhlApiKeyField(): array
    {
        if (self::hasDhlApiKeyConstant()) {
            return [
                'title'             => __('DHL API Key', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_DHL_API_KEY trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'dhl'
                ),
                'id'                => Names::option('dhl_api_key'),
                'type'              => 'text',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled' => 'disabled',
                ],
            ];
        }

        return [
            'title'   => __('DHL API Key', 'laca'),
            'desc'    => self::descWithGuide(
                __('API Key cấp trên DHL Developer Portal cho ứng dụng MyDHL API (hoặc khai báo hằng số LIX_DHL_API_KEY trong wp-config.php).', 'laca'),
                'dhl'
            ),
            'id'      => Names::option('dhl_api_key'),
            'type'    => 'text',
            'default' => '',
        ];
    }

    /**
     * Trường nhập DHL API Secret (KHÔNG BAO GIỜ in giá trị ra HTML; ưu tiên LIX_DHL_API_SECRET).
     *
     * @return array<string, mixed>
     */
    private function dhlApiSecretField(): array
    {
        if (self::hasDhlApiSecretConstant()) {
            return [
                'title'             => __('DHL API Secret', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_DHL_API_SECRET trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'dhl'
                ),
                'id'                => Names::option('dhl_api_secret'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $has_saved = trim((string) get_option(Names::option('dhl_api_secret'), '')) !== '';
        $desc = $has_saved
            ? __('Đã lưu API Secret. Để trống nếu không muốn thay đổi; có thể khai báo hằng số LIX_DHL_API_SECRET trong wp-config.php.', 'laca')
            : __('API Secret đi kèm API Key trên DHL Developer Portal (hoặc khai báo hằng số LIX_DHL_API_SECRET trong wp-config.php).', 'laca');

        return [
            'title'             => __('DHL API Secret', 'laca'),
            'desc'              => self::descWithGuide($desc, 'dhl'),
            'id'                => Names::option('dhl_api_secret'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $has_saved ? '••••••••' : '',
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }

    /**
     * Trường nhập Viettel Post Token dài hạn (không in giá trị thật ra HTML; ưu tiên LIX_VTP_TOKEN).
     *
     * @return array<string, mixed>
     */
    private function vtpTokenField(): array
    {
        if (self::hasVtpTokenConstant()) {
            return [
                'title'             => __('Viettel Post Token dài hạn', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_VTP_TOKEN trong wp-config.php (ưu tiên hơn ô này và tài khoản/mật khẩu).', 'laca'),
                    'vtp'
                ),
                'id'                => Names::option('vtp_token'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'row_class'         => 'lix-full',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $saved = trim((string) get_option(Names::option('vtp_token'), ''));
        $masked = $saved !== '' ? '••••' . substr($saved, -4) : '';
        $desc = $masked !== ''
            ? sprintf(
                /* translators: %s: 4 ký tự cuối đã che của Viettel Post token */
                __('Đã lưu token (%s). Để trống nếu không muốn thay đổi; ưu tiên hằng số LIX_VTP_TOKEN trong wp-config.php.', 'laca'),
                $masked
            )
            : __('Tuỳ chọn — nếu đã có token dài hạn từ đối tác Viettel Post (ưu tiên hơn tài khoản/mật khẩu).', 'laca');

        return [
            'title'             => __('Viettel Post Token dài hạn', 'laca'),
            'desc'              => self::descWithGuide($desc, 'vtp'),
            'id'                => Names::option('vtp_token'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $masked,
            'row_class'         => 'lix-full',
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }

    /**
     * Trường nhập tài khoản đăng nhập Viettel Post (ưu tiên LIX_VTP_USERNAME).
     *
     * @return array<string, mixed>
     */
    private function vtpUsernameField(): array
    {
        if (self::hasVtpUsernameConstant()) {
            return [
                'title'             => __('Tài khoản Viettel Post', 'laca'),
                'desc'              => __('Đang dùng hằng số LIX_VTP_USERNAME trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                'id'                => Names::option('vtp_username'),
                'type'              => 'text',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled' => 'disabled',
                ],
            ];
        }

        return [
            'title'   => __('Tài khoản Viettel Post', 'laca'),
            'desc'    => __('Email / số điện thoại đăng nhập cổng đối tác Viettel Post (chỉ dùng khi không cấu hình token dài hạn).', 'laca'),
            'id'      => Names::option('vtp_username'),
            'type'    => 'text',
            'default' => '',
        ];
    }

    /**
     * Trường nhập mật khẩu Viettel Post (KHÔNG BAO GIỜ in giá trị ra HTML; ưu tiên LIX_VTP_PASSWORD).
     *
     * @return array<string, mixed>
     */
    private function vtpPasswordField(): array
    {
        if (self::hasVtpPasswordConstant()) {
            return [
                'title'             => __('Mật khẩu Viettel Post', 'laca'),
                'desc'              => __('Đang dùng hằng số LIX_VTP_PASSWORD trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                'id'                => Names::option('vtp_password'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $has_saved = trim((string) get_option(Names::option('vtp_password'), '')) !== '';
        $desc = $has_saved
            ? __('Đã lưu mật khẩu. Để trống nếu không muốn thay đổi; có thể khai báo hằng số LIX_VTP_PASSWORD trong wp-config.php.', 'laca')
            : __('Mật khẩu tài khoản đối tác Viettel Post (hoặc khai báo hằng số LIX_VTP_PASSWORD trong wp-config.php).', 'laca');

        return [
            'title'             => __('Mật khẩu Viettel Post', 'laca'),
            'desc'              => $desc,
            'id'                => Names::option('vtp_password'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $has_saved ? '••••••••' : '',
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }

    /**
     * Select kho gửi hàng Viettel Post (`GROUPADDRESS_ID`), chỉ gọi API khi đang ở trang cài đặt và đã có xác thực.
     *
     * @return array<string, mixed>
     */
    private function vtpInventoryField(): array
    {
        $saved_id = self::vtpInventoryId();
        $options = ['' => __('— Chọn kho gửi Viettel Post —', 'laca')];
        $desc = __('Danh sách kho lấy từ API Viettel Post (cache 1 ngày). Lưu thông tin xác thực trước rồi tải lại trang để chọn kho.', 'laca');

        if ($this->isOnSettingsPage() && self::currentTab() === 'domestic' && self::hasVtpAuth() && class_exists(VtpClient::class)) {
            try {
                $inventories = VtpClient::listInventories();
                foreach ($inventories as $inv) {
                    $gid = absint($inv['GROUPADDRESS_ID'] ?? 0);
                    if ($gid <= 0) {
                        continue;
                    }
                    $name = sanitize_text_field((string) ($inv['NAME'] ?? ''));
                    $addr = sanitize_text_field((string) ($inv['ADDRESS'] ?? ''));
                    $label = trim($name . ($addr !== '' ? ' – ' . $addr : ''));
                    $options[(string) $gid] = ($label !== '' ? $label : __('Kho Viettel Post', 'laca')) . ' (#' . $gid . ')';
                }
            } catch (Throwable $e) {
                $options = ['' => __('— Không tải được danh sách kho —', 'laca')];
                $desc = sprintf(
                    /* translators: %s: nội dung lỗi khi tải danh sách kho Viettel Post */
                    __('Không tải được danh sách kho Viettel Post: %s', 'laca'),
                    $e->getMessage()
                );
            }
        }

        if ($saved_id > 0 && !isset($options[(string) $saved_id])) {
            $options[(string) $saved_id] = sprintf(
                /* translators: %d: mã kho Viettel Post đã lưu */
                __('Kho đã lưu (#%d)', 'laca'),
                $saved_id
            );
        }

        return [
            'title'   => __('Kho gửi hàng Viettel Post', 'laca'),
            'desc'    => self::descWithGuide($desc, 'vtp'),
            'id'      => Names::option('vtp_inventory_id'),
            'type'    => 'select',
            'default' => '',
            'options' => $options,
        ];
    }

    /**
     * Kiểm tra request hiện tại có đang mở đúng tab cài đặt Lix trong WooCommerce admin không.
     */
    private function isOnSettingsPage(): bool
    {
        if (!is_admin()) {
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chỉ kiểm tra tên màn hình admin để quyết định nạp danh sách kho.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash((string) $_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        return $page === 'wc-settings' && $section === Names::section();
    }

    /**
     * Trường nhập GHN Token (không in secret ra HTML; ưu tiên hằng LIX_GHN_TOKEN).
     *
     * @return array<string, mixed>
     */
    private function ghnTokenField(): array
    {
        if (self::hasGhnTokenConstant()) {
            return [
                'title'             => __('GHN API Token', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_GHN_TOKEN trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'ghn'
                ),
                'id'                => Names::option('ghn_token'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $saved = trim((string) get_option(Names::option('ghn_token'), ''));
        $masked = $saved !== '' ? '••••' . substr($saved, -4) : '';
        $desc = $masked !== ''
            ? sprintf(
                /* translators: %s: 4 ký tự cuối đã che của GHN token */
                __('Đã lưu token (%s). Để trống nếu không muốn thay đổi; có thể khai báo hằng số LIX_GHN_TOKEN trong wp-config.php.', 'laca'),
                $masked
            )
            : __('Nhập API Token lấy từ tài khoản GHN (hoặc khai báo hằng số LIX_GHN_TOKEN trong wp-config.php).', 'laca');

        return [
            'title'             => __('GHN API Token', 'laca'),
            'desc'              => self::descWithGuide($desc, 'ghn'),
            'id'                => Names::option('ghn_token'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $masked,
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }

    /**
     * Trường nhập GHN Shop ID (ưu tiên hằng LIX_GHN_SHOP_ID).
     *
     * @return array<string, mixed>
     */
    private function ghnShopIdField(): array
    {
        if (self::hasGhnShopIdConstant()) {
            return [
                'title'             => __('GHN Shop ID', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_GHN_SHOP_ID trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'ghn'
                ),
                'id'                => Names::option('ghn_shop_id'),
                'type'              => 'text',
                'value'             => '',
                'default'           => '',
                'custom_attributes' => [
                    'disabled' => 'disabled',
                ],
            ];
        }

        return [
            'title'   => __('GHN Shop ID', 'laca'),
            'desc'    => self::descWithGuide(
                __('Mã cửa hàng (số nguyên) trên hệ thống GHN (hoặc khai báo hằng số LIX_GHN_SHOP_ID trong wp-config.php).', 'laca'),
                'ghn'
            ),
            'id'      => Names::option('ghn_shop_id'),
            'type'    => 'text',
            'default' => '',
        ];
    }

    /**
     * Trường nhập SePay API Key (không in secret ra HTML; chỉ hiện •••• + 4 ký tự cuối).
     *
     * @return array<string, mixed>
     */
    private function sepayApiKeyField(): array
    {
        if (self::hasSepayKeyConstant()) {
            return [
                'title'             => __('SePay API Key', 'laca'),
                'desc'              => self::descWithGuide(
                    __('Đang dùng hằng số LIX_SEPAY_API_KEY trong wp-config.php (ưu tiên hơn ô này).', 'laca'),
                    'bank-sepay'
                ),
                'id'                => Names::option('sepay_api_key'),
                'type'              => 'password',
                'value'             => '',
                'default'           => '',
                'row_class'         => 'lix-full',
                'custom_attributes' => [
                    'disabled'     => 'disabled',
                    'autocomplete' => 'off',
                ],
            ];
        }

        $saved = trim((string) get_option(Names::option('sepay_api_key'), ''));
        $masked = $saved !== '' ? '••••' . substr($saved, -4) : '';
        $desc = $masked !== ''
            ? sprintf(
                /* translators: %s: 4 ký tự cuối đã che của API key */
                __('Đã lưu khoá (%s). Để trống nếu không muốn thay đổi; có thể khai báo hằng số LIX_SEPAY_API_KEY trong wp-config.php để ghi đè.', 'laca'),
                $masked
            )
            : __('Nhập API Key đã thiết lập trong cấu hình webhook SePay (hoặc khai báo hằng số LIX_SEPAY_API_KEY trong wp-config.php).', 'laca');

        return [
            'title'             => __('SePay API Key', 'laca'),
            'desc'              => self::descWithGuide($desc, 'bank-sepay'),
            'id'                => Names::option('sepay_api_key'),
            'type'              => 'password',
            'value'             => '',
            'default'           => '',
            'placeholder'       => $masked,
            'row_class'         => 'lix-full',
            'custom_attributes' => [
                'autocomplete' => 'new-password',
            ],
        ];
    }
}
