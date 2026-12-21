<?php

/**
 * Trang quản trị "Kiểm tra trước khi bán" (WooCommerce › Cài đặt › Nâng cao › Kiểm tra trước khi bán)
 * và thông báo nhắc gọn trên danh sách đơn hàng / cài đặt Lix khi còn mục lỗi.
 *
 * - Dựng đúng bố cục Phương án C (USER_CHOICE):
 *   Dải tổng hợp → "Việc cần làm trước khi bán (n)" (lỗi trước, cảnh báo sau, đánh số, viền trái)
 *   → "Kết nối hãng vận chuyển" (5 hãng, nút "Thử kết nối" chỉ đọc; VNPost không có nút)
 *   → "Đã đạt" và "Đang tắt" thu gọn bằng `<details>`.
 * - Không thêm menu trái mới, ẩn nút "Lưu" qua `$GLOBALS['hide_save_button'] = true`.
 * - 100% escape output, không inline style, không jQuery, chỉ dùng token `--laca-*` đơn sắc.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use WP_Screen;

if (!defined('ABSPATH')) {
    exit;
}

class ShopHealthPage
{
    /** @deprecated Dùng Names::section('health'). */
    public const SECTION_ID = Names::SECTIONS['health'];

    public const SCRIPT_HANDLE = 'lix-shop-health';
    public const DISMISS_ACTION = 'lix_shop_health_dismiss_notice';
    public const DISMISS_NONCE = 'lix_shop_health_dismiss';

    /** @deprecated Dùng Names::userMeta('health_notice_dismissed_until'). */
    public const DISMISS_META_KEY = Names::USER_META['health_notice_dismissed_until'];

    /**
     * Danh sách ID 5 hãng hiển thị trong khối "Kết nối hãng vận chuyển" theo thứ tự cố định.
     *
     * @var string[]
     */
    private const CARRIER_CHECK_IDS = [
        'carrier_ghn',
        'carrier_viettelpost',
        'carrier_vnpost',
        'carrier_dhl',
        'carrier_ups',
    ];

    public function __construct()
    {
        add_filter('woocommerce_get_sections_advanced', [$this, 'addSection'], 20);
        add_filter('woocommerce_get_settings_advanced', [$this, 'filterSettings'], 20, 2);
        add_action('woocommerce_settings_advanced', [$this, 'renderSection'], 20);
        add_action('admin_enqueue_scripts', [$this, 'enqueueScripts'], 25);
        add_action('admin_init', [$this, 'handleGetDismiss']);
        add_action('admin_notices', [$this, 'renderAdminNotice']);
        add_action('wp_ajax_' . self::DISMISS_ACTION, [$this, 'ajaxDismissNotice']);
    }

    /**
     * Thêm mục con "Kiểm tra trước khi bán" trong WooCommerce › Cài đặt › Nâng cao.
     *
     * @param array<string, string> $sections
     * @return array<string, string>
     */
    public function addSection(array $sections): array
    {
        $sections[Names::section('health')] = __('Kiểm tra trước khi bán', 'laca');

        return $sections;
    }

    /**
     * Trả mảng rỗng cho section này để WooCommerce không in form mặc định.
     *
     * @param array<int, array<string, mixed>> $settings
     * @param string                           $current_section
     * @return array<int, array<string, mixed>>
     */
    public function filterSettings(array $settings, string $current_section): array
    {
        if ($current_section === Names::section('health')) {
            return [];
        }

        return $settings;
    }

    /**
     * Render trang kiểm tra & ẩn nút "Lưu thay đổi".
     */
    public function renderSection(): void
    {
        global $current_section;

        if ($current_section !== Names::section('health')) {
            return;
        }

        $GLOBALS['hide_save_button'] = true;

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toàn bộ HTML đã escape 100% bên trong renderHtml().
        echo self::renderHtml();
    }

    /**
     * Nạp `dist/admin-child.js` chỉ trên trang kiểm tra và các màn hình có notice.
     */
    public function enqueueScripts(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        if (!self::isHealthPage() && !self::isNoticeScreen()) {
            return;
        }

        ShopAssets::enqueueAdminChildScript(self::SCRIPT_HANDLE);
    }

    /**
     * Xử lý nút ẩn notice 24 giờ khi bấm link không có JS (có xác thực nonce & capability).
     */
    public function handleGetDismiss(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Đã xác thực nonce ngay bên dưới bằng wp_verify_nonce.
        if (empty($_GET['lix_health_dismiss']) || empty($_GET['_wpnonce'])) {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $nonce = sanitize_text_field(wp_unslash((string) $_GET['_wpnonce']));
        // phpcs:enable
        if (!wp_verify_nonce($nonce, self::DISMISS_NONCE)) {
            return;
        }

        self::dismissNoticeForUser(get_current_user_id());
        $redirect = remove_query_arg(['lix_health_dismiss', '_wpnonce']);
        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * AJAX ẩn thông báo trong 24 giờ cho user hiện tại.
     */
    public function ajaxDismissNotice(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Bạn không có quyền thực hiện thao tác này.', 'laca')], 403);
        }

        if (!check_ajax_referer(self::DISMISS_NONCE, 'nonce', false)) {
            wp_send_json_error(['message' => __('Phiên làm việc đã hết hạn.', 'laca')], 403);
        }

        $until = self::dismissNoticeForUser(get_current_user_id());

        wp_send_json_success(['dismissed_until' => $until]);
    }

    /**
     * In thông báo gọn trên danh sách đơn WC (HPOS/legacy) và section `lix_shop` khi có lỗi.
     */
    public function renderAdminNotice(): void
    {
        $html = self::noticeHtml();
        if ($html !== '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Đã escape 100% trong noticeHtml().
            echo $html;
        }
    }

    /**
     * Dựng HTML thông báo admin (trả rỗng nếu không thuộc màn mục tiêu, thiếu quyền, đã ẩn 24h hoặc 0 lỗi).
     */
    public static function noticeHtml(?WP_Screen $screen = null): string
    {
        if (!current_user_can('manage_woocommerce')) {
            return '';
        }

        if (!self::isNoticeScreen($screen)) {
            return '';
        }

        $user_id = get_current_user_id();
        if (self::isNoticeDismissed($user_id)) {
            return '';
        }

        $summary = ShopHealth::summary(ShopHealth::checks());
        $errors = (int) ($summary[ShopHealth::SEVERITY_ERROR] ?? 0);
        if ($errors <= 0) {
            return '';
        }

        $health_url = self::pageUrl();
        $nonce = wp_create_nonce(self::DISMISS_NONCE);
        $dismiss_url = add_query_arg(
            [
                'lix_health_dismiss' => '1',
                '_wpnonce'           => $nonce,
            ]
        );

        $msg = sprintf(
            /* translators: %d: số mục lỗi cần sửa trước khi bán */
            _n(
                'Cửa hàng còn %d mục cần sửa trước khi bán.',
                'Cửa hàng còn %d mục cần sửa trước khi bán.',
                $errors,
                'laca'
            ),
            $errors
        );

        ob_start();
        ?>
        <div class="notice lix-health-notice" role="region" aria-label="<?php esc_attr_e('Kiểm tra trước khi bán', 'laca'); ?>">
            <p class="lix-health-notice__body">
                <span class="lix-health-notice__sym" aria-hidden="true">✕</span>
                <span class="lix-health-notice__text"><?php echo esc_html($msg); ?></span>
                <a class="lix-health-notice__link" href="<?php echo esc_url($health_url); ?>">
                    <?php esc_html_e('Xem danh sách kiểm tra →', 'laca'); ?>
                </a>
                <a
                    class="lix-health-notice__dismiss"
                    href="<?php echo esc_url($dismiss_url); ?>"
                    data-lix-health-dismiss
                    data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                    data-action="<?php echo esc_attr(self::DISMISS_ACTION); ?>"
                    data-nonce="<?php echo esc_attr($nonce); ?>"
                >
                    <?php esc_html_e('Ẩn 24 giờ', 'laca'); ?>
                </a>
            </p>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * Kiểm tra màn hình hiện tại có phải trang "Kiểm tra trước khi bán" không.
     */
    public static function isHealthPage(?WP_Screen $screen = null): bool
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chỉ đọc tên tab/section màn hình cài đặt hiện tại.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash((string) $_GET['section'])) : '';
        // phpcs:enable

        $health_section = Names::section('health');
        if ($page === 'wc-settings' && $tab === 'advanced' && $section === $health_section) {
            return true;
        }

        $scr = $screen ?? (function_exists('get_current_screen') ? get_current_screen() : null);

        return $scr instanceof WP_Screen
            && $scr->id === 'woocommerce_page_wc-settings'
            && $tab === 'advanced'
            && $section === $health_section;
    }

    /**
     * Kiểm tra màn hình hiện tại có nằm trong nhóm hiển thị notice không:
     * danh sách đơn WC (HPOS `woocommerce_page_wc-orders`, legacy `edit-shop_order`) hoặc section cài đặt Shop.
     */
    public static function isNoticeScreen(?WP_Screen $screen = null): bool
    {
        $scr = $screen ?? (function_exists('get_current_screen') ? get_current_screen() : null);
        if (!$scr instanceof WP_Screen) {
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chỉ kiểm tra ngữ cảnh màn hình admin hiện tại.
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash((string) $_GET['section'])) : '';
        // phpcs:enable

        if ($scr->id === 'edit-shop_order') {
            return true;
        }

        if ($scr->id === 'woocommerce_page_wc-orders') {
            // Chỉ hiện ở danh sách đơn, không hiện khi đang mở màn sửa/tạo 1 đơn cụ thể.
            return !in_array($action, ['edit', 'new'], true);
        }

        if ($scr->id === 'woocommerce_page_wc-settings') {
            return $tab === 'advanced' && $section === Names::section();
        }

        return false;
    }

    /**
     * Kiểm tra user đã ẩn notice trong vòng 24 giờ gần đây chưa.
     */
    public static function isNoticeDismissed(int $user_id = 0): bool
    {
        $uid = $user_id > 0 ? $user_id : get_current_user_id();
        if ($uid <= 0) {
            return false;
        }

        $until = (int) get_user_meta($uid, Names::userMeta('health_notice_dismissed_until'), true);

        return $until > time();
    }

    /**
     * Lưu mốc ẩn notice 24 giờ cho user.
     */
    public static function dismissNoticeForUser(int $user_id = 0): int
    {
        $uid = $user_id > 0 ? $user_id : get_current_user_id();
        $until = time() + DAY_IN_SECONDS;
        if ($uid > 0) {
            update_user_meta($uid, Names::userMeta('health_notice_dismissed_until'), $until);
        }

        return $until;
    }

    /**
     * URL của trang "Kiểm tra trước khi bán".
     */
    public static function pageUrl(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section('health'));
    }

    /**
     * Dựng toàn bộ HTML trang "Kiểm tra trước khi bán" theo Phương án C (escape 100%).
     */
    public static function renderHtml(?array $checks = null): string
    {
        $items = $checks ?? ShopHealth::checks();
        $summary = ShopHealth::summary($items);
        $groups = ShopHealth::groupLabels();

        $todos = array_values(
            array_filter(
                $items,
                static fn (array $c): bool => in_array((string) ($c['severity'] ?? ''), [ShopHealth::SEVERITY_ERROR, ShopHealth::SEVERITY_WARN], true)
            )
        );
        usort(
            $todos,
            static fn (array $a, array $b): int => self::severityRank((string) ($a['severity'] ?? '')) <=> self::severityRank((string) ($b['severity'] ?? ''))
        );

        $by_id = [];
        foreach ($items as $it) {
            if (!empty($it['id'])) {
                $by_id[(string) $it['id']] = $it;
            }
        }

        $carrier_items = [];
        foreach (self::CARRIER_CHECK_IDS as $cid) {
            if (isset($by_id[$cid])) {
                $carrier_items[] = $by_id[$cid];
            }
        }

        $ok_items = array_values(
            array_filter(
                $items,
                static fn (array $c): bool => ($c['severity'] ?? '') === ShopHealth::SEVERITY_OK
                    && !in_array((string) ($c['id'] ?? ''), self::CARRIER_CHECK_IDS, true)
            )
        );

        $off_items = array_values(
            array_filter(
                $items,
                static fn (array $c): bool => ($c['severity'] ?? '') === ShopHealth::SEVERITY_OFF
                    && !in_array((string) ($c['id'] ?? ''), self::CARRIER_CHECK_IDS, true)
            )
        );

        $error_count = (int) ($summary[ShopHealth::SEVERITY_ERROR] ?? 0);
        $warn_count = (int) ($summary[ShopHealth::SEVERITY_WARN] ?? 0);
        $ok_count = (int) ($summary[ShopHealth::SEVERITY_OK] ?? 0);
        $off_count = (int) ($summary[ShopHealth::SEVERITY_OFF] ?? 0);
        $todo_count = count($todos);

        $ajax_url = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce(ShopHealthAjax::NONCE_ACTION);

        ob_start();
        ?>
        <div
            class="lix-health"
            data-ajax-url="<?php echo esc_url($ajax_url); ?>"
            data-action="<?php echo esc_attr(ShopHealthAjax::AJAX_ACTION); ?>"
            data-nonce="<?php echo esc_attr($nonce); ?>"
            data-testing-text="<?php echo esc_attr__('Đang thử kết nối…', 'laca'); ?>"
            data-error-text="<?php echo esc_attr__('Không thể kết nối máy chủ. Vui lòng thử lại.', 'laca'); ?>"
            data-ms-unit="<?php echo esc_attr__('ms', 'laca'); ?>"
        >
            <div class="lix-health__header">
                <div class="lix-health__header-main">
                    <h2 class="lix-health__title"><?php esc_html_e('Kiểm tra trước khi bán', 'laca'); ?></h2>
                    <p class="lix-health__subtitle">
                        <?php esc_html_e('Rà soát các hạng mục bắt buộc trước khi mở bán và thử kết nối báo giá từng hãng vận chuyển.', 'laca'); ?>
                    </p>
                </div>
                <div class="lix-health__header-actions">
                    <?php if (class_exists(ShopGuide::class)) : ?>
                        <a class="lix-health__btn" href="<?php echo esc_url(ShopGuide::url('start')); ?>">
                            <?php esc_html_e('Hướng dẫn cài đặt', 'laca'); ?> &rarr;
                        </a>
                    <?php endif; ?>
                    <a class="lix-health__btn" href="<?php echo esc_url(ShopSettings::tabUrl(ShopSettings::DEFAULT_TAB)); ?>">
                        <?php esc_html_e('Cài đặt Lix', 'laca'); ?> &rarr;
                    </a>
                </div>
            </div>

            <div class="lix-health__summary" role="status">
                <div class="lix-health__stats">
                    <span class="lix-health__stat lix-health__stat--error">
                        <span aria-hidden="true">✕</span>
                        <strong><?php echo esc_html((string) $error_count); ?></strong>
                        <span><?php esc_html_e('lỗi', 'laca'); ?></span>
                    </span>
                    <span class="lix-health__dot" aria-hidden="true">·</span>
                    <span class="lix-health__stat lix-health__stat--warn">
                        <span aria-hidden="true">!</span>
                        <strong><?php echo esc_html((string) $warn_count); ?></strong>
                        <span><?php esc_html_e('cảnh báo', 'laca'); ?></span>
                    </span>
                    <span class="lix-health__dot" aria-hidden="true">·</span>
                    <span class="lix-health__stat lix-health__stat--ok">
                        <span aria-hidden="true">✓</span>
                        <strong><?php echo esc_html((string) $ok_count); ?></strong>
                        <span><?php esc_html_e('đạt', 'laca'); ?></span>
                    </span>
                    <span class="lix-health__dot" aria-hidden="true">·</span>
                    <span class="lix-health__stat lix-health__stat--off">
                        <span aria-hidden="true">–</span>
                        <strong><?php echo esc_html((string) $off_count); ?></strong>
                        <span><?php esc_html_e('tắt', 'laca'); ?></span>
                    </span>
                </div>
            </div>

            <section class="lix-health__panel" aria-labelledby="lix-health-todo-heading">
                <div class="lix-health__panel-head">
                    <h3 id="lix-health-todo-heading" class="lix-health__panel-title">
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: %d: tổng số mục lỗi và cảnh báo cần làm */
                                __('Việc cần làm trước khi bán (%d)', 'laca'),
                                $todo_count
                            )
                        );
                        ?>
                    </h3>
                    <?php if ($todo_count > 0) : ?>
                        <span class="lix-health__panel-note">
                            <?php esc_html_e('Xếp theo thứ tự: lỗi bắt buộc trước, cảnh báo sau', 'laca'); ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if ($todo_count === 0) : ?>
                    <p class="lix-health__ready">
                        <span class="lix-health__badge lix-health__badge--ok">
                            <span aria-hidden="true">✓</span>
                            <span><?php esc_html_e('Sẵn sàng', 'laca'); ?></span>
                        </span>
                        <span><?php esc_html_e('Cửa hàng đã sẵn sàng bán.', 'laca'); ?></span>
                    </p>
                <?php else : ?>
                    <ol class="lix-health__checklist">
                        <?php foreach ($todos as $index => $item) : ?>
                            <?php
                            $sev = (string) ($item['severity'] ?? ShopHealth::SEVERITY_WARN);
                            $gkey = (string) ($item['group'] ?? '');
                            $glabel = $groups[$gkey] ?? $gkey;
                            ?>
                            <li class="lix-health__todo lix-health__todo--<?php echo esc_attr($sev); ?>">
                                <span class="lix-health__todo-num"><?php echo esc_html((string) ($index + 1)); ?></span>
                                <div class="lix-health__todo-body">
                                    <div class="lix-health__todo-head">
                                        <?php self::echoBadge($sev); ?>
                                        <span class="lix-health__todo-title"><?php echo esc_html((string) ($item['label'] ?? '')); ?></span>
                                        <span class="lix-health__todo-group">· <?php echo esc_html((string) $glabel); ?></span>
                                    </div>
                                    <?php self::echoDetail($item, false); ?>
                                </div>
                                <div class="lix-health__todo-action">
                                    <?php self::echoActions($item, false); ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </section>

            <section class="lix-health__panel" aria-labelledby="lix-health-carriers-heading">
                <div class="lix-health__panel-head">
                    <h3 id="lix-health-carriers-heading" class="lix-health__panel-title">
                        <?php esc_html_e('Kết nối hãng vận chuyển', 'laca'); ?>
                    </h3>
                    <span class="lix-health__panel-note">
                        <?php esc_html_e('Thử báo giá chỉ đọc · không tạo vận đơn', 'laca'); ?>
                    </span>
                </div>

                <div class="lix-health__carriers">
                    <?php foreach ($carrier_items as $item) : ?>
                        <?php
                        $scope_txt = (($item['group'] ?? '') === 'international')
                            ? __('Quốc tế', 'laca')
                            : __('Nội địa', 'laca');
                        ?>
                        <div class="lix-health__carrier-row">
                            <div class="lix-health__carrier-name">
                                <?php echo esc_html((string) ($item['label'] ?? '')); ?>
                                <span class="lix-health__carrier-scope"><?php echo esc_html($scope_txt); ?></span>
                            </div>
                            <div class="lix-health__carrier-status">
                                <?php self::echoBadge((string) ($item['severity'] ?? ShopHealth::SEVERITY_OFF)); ?>
                            </div>
                            <div class="lix-health__carrier-detail">
                                <?php self::echoDetail($item, true); ?>
                            </div>
                            <div class="lix-health__carrier-actions">
                                <?php self::echoActions($item, true); ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <?php if (!empty($ok_items)) : ?>
                <details class="lix-health__collapse">
                    <summary class="lix-health__collapse-summary">
                        <span>
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %d: số mục kiểm tra đã đạt khác */
                                    __('✓ Đã đạt (%d mục khác)', 'laca'),
                                    count($ok_items)
                                )
                            );
                            ?>
                        </span>
                        <span class="lix-health__muted"><?php esc_html_e('Bấm để mở', 'laca'); ?></span>
                    </summary>
                    <ul class="lix-health__collapse-list">
                        <?php foreach ($ok_items as $item) : ?>
                            <li class="lix-health__collapse-item">
                                <div><?php self::echoBadge(ShopHealth::SEVERITY_OK); ?></div>
                                <div class="lix-health__collapse-label"><?php echo esc_html((string) ($item['label'] ?? '')); ?></div>
                                <div><?php self::echoDetail($item); ?></div>
                                <div><?php self::echoActions($item, false); ?></div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>

            <?php if (!empty($off_items)) : ?>
                <details class="lix-health__collapse">
                    <summary class="lix-health__collapse-summary">
                        <span>
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: %d: số tính năng đang tắt khác */
                                    __('– Đang tắt (%d tính năng chưa bật)', 'laca'),
                                    count($off_items)
                                )
                            );
                            ?>
                        </span>
                        <span class="lix-health__muted"><?php esc_html_e('Bấm để mở', 'laca'); ?></span>
                    </summary>
                    <ul class="lix-health__collapse-list">
                        <?php foreach ($off_items as $item) : ?>
                            <li class="lix-health__collapse-item">
                                <div><?php self::echoBadge(ShopHealth::SEVERITY_OFF); ?></div>
                                <div class="lix-health__collapse-label"><?php echo esc_html((string) ($item['label'] ?? '')); ?></div>
                                <div><?php self::echoDetail($item); ?></div>
                                <div><?php self::echoActions($item, false); ?></div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private static function severityRank(string $severity): int
    {
        switch ($severity) {
            case ShopHealth::SEVERITY_ERROR:
                return 0;
            case ShopHealth::SEVERITY_WARN:
                return 1;
            case ShopHealth::SEVERITY_OK:
                return 2;
            default:
                return 3;
        }
    }

    private static function echoBadge(string $severity): void
    {
        switch ($severity) {
            case ShopHealth::SEVERITY_ERROR:
                $sym = '✕';
                $label = __('Lỗi', 'laca');
                $mod = 'error';
                break;
            case ShopHealth::SEVERITY_WARN:
                $sym = '!';
                $label = __('Cảnh báo', 'laca');
                $mod = 'warn';
                break;
            case ShopHealth::SEVERITY_OK:
                $sym = '✓';
                $label = __('Đạt', 'laca');
                $mod = 'ok';
                break;
            default:
                $sym = '–';
                $label = __('Tắt', 'laca');
                $mod = 'off';
                break;
        }
        ?>
        <span class="lix-health__badge lix-health__badge--<?php echo esc_attr($mod); ?>">
            <span class="lix-health__badge-sym" aria-hidden="true"><?php echo esc_html($sym); ?></span>
            <span><?php echo esc_html($label); ?></span>
        </span>
        <?php
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function echoDetail(array $item, bool $with_test_result = false): void
    {
        $detail = (string) ($item['detail'] ?? '');
        ?>
        <p class="lix-health__detail"><?php echo esc_html($detail); ?></p>
        <?php
        if (!empty($item['links']) && is_array($item['links'])) :
            $shown = count($item['links']);
            $total = (int) ($item['missing_count'] ?? $shown);
            ?>
            <details class="lix-health__product-links">
                <summary>
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: 1: số sản phẩm hiển thị, 2: tổng số sản phẩm thiếu cân nặng */
                            __('Xem nhanh %1$d/%2$d sản phẩm cần bổ sung cân nặng', 'laca'),
                            $shown,
                            $total
                        )
                    );
                    ?>
                </summary>
                <ul>
                    <?php foreach ($item['links'] as $link) : ?>
                        <li>
                            <a href="<?php echo esc_url((string) ($link['url'] ?? '')); ?>">
                                <?php echo esc_html((string) ($link['title'] ?? '')); ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php
        endif;

        if ($with_test_result && !empty($item['carrier'])) :
            ?>
            <div
                class="lix-health__test-result"
                data-lix-result-for="<?php echo esc_attr((string) $item['carrier']); ?>"
                aria-live="polite"
            ></div>
            <?php
        endif;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function echoActions(array $item, bool $include_test_button): void
    {
        $fix_url = trim((string) ($item['fix_url'] ?? ''));
        $guide_url = trim((string) ($item['guide_url'] ?? ''));
        $label = (string) ($item['label'] ?? '');
        $carrier = $include_test_button && !empty($item['carrier']) ? sanitize_key((string) $item['carrier']) : '';
        $can_test = !empty($item['can_test']);

        if ($fix_url === '' && $guide_url === '' && $carrier === '') {
            echo '<span class="lix-health__muted">—</span>';
            return;
        }
        ?>
        <div class="lix-health__actions">
            <?php if ($fix_url !== '') : ?>
                <a class="lix-health__link" href="<?php echo esc_url($fix_url); ?>">
                    <?php echo esc_html(self::fixLinkLabel($fix_url)); ?>
                </a>
            <?php endif; ?>

            <?php if ($guide_url !== '') : ?>
                <a
                    class="lix-health__link lix-health__link--guide"
                    href="<?php echo esc_url($guide_url); ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    aria-label="<?php echo esc_attr(sprintf(
                        /* translators: %s: tên hạng mục kiểm tra */
                        __('Xem hướng dẫn: %s', 'laca'),
                        $label
                    )); ?>"
                >
                    <?php esc_html_e('Hướng dẫn', 'laca'); ?> <span aria-hidden="true">&#8599;</span>
                </a>
            <?php endif; ?>

            <?php if ($carrier !== '') : ?>
                <?php if ($can_test) : ?>
                    <button
                        type="button"
                        class="button lix-health__btn"
                        data-lix-test-carrier="<?php echo esc_attr($carrier); ?>"
                    >
                        <?php esc_html_e('Thử kết nối', 'laca'); ?>
                    </button>
                <?php else : ?>
                    <button
                        type="button"
                        class="button lix-health__btn lix-health__btn--disabled"
                        disabled
                        aria-disabled="true"
                        title="<?php echo esc_attr__('Bật hãng này trước khi thử', 'laca'); ?>"
                    >
                        <?php esc_html_e('Thử kết nối', 'laca'); ?>
                    </button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function fixLinkLabel(string $url): string
    {
        if (strpos($url, 'tab=shipping') !== false) {
            return __('Sửa vùng giao hàng →', 'laca');
        }
        if (strpos($url, 'edit.php?post_type=product') !== false || strpos($url, 'action=edit') !== false) {
            return __('Sửa sản phẩm →', 'laca');
        }
        if (strpos($url, 'action-scheduler') !== false) {
            return __('Mở Scheduled Actions →', 'laca');
        }
        if (strpos($url, 'tab=email') !== false) {
            return __('Cài đặt email →', 'laca');
        }
        if (strpos($url, 'tab=checkout') !== false) {
            return __('Cổng thanh toán →', 'laca');
        }
        if (strpos($url, 'options-general.php') !== false) {
            return __('Cài đặt chung →', 'laca');
        }

        return __('Mở cài đặt →', 'laca');
    }
}
