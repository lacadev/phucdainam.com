<?php

/**
 * Trang "Hướng dẫn cài đặt" (`WooCommerce › Cài đặt › Nâng cao › Hướng dẫn cài đặt`),
 * ngăn trượt hướng dẫn nhanh (Phương án B) ngay trên trang cài đặt Lix,
 * và AJAX hỗ trợ tra nhanh mã địa chỉ kho GHN (Tỉnh → Quận → Phường).
 *
 * - Toàn bộ câu chữ hiển thị đi qua gettext domain `laca` (msgid tiếng Việt, đặt trong hàm).
 * - 100% escape output, không inline style, không jQuery, chỉ dùng token `--laca-*`.
 * - Link ngoài chỉ dùng các URL HTTPS đã kiểm tra thực tế, luôn mở tab mới (`rel="noopener noreferrer"`).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use App\Features\Shop\Shipping\Carriers\GhnAddress;

if (!defined('ABSPATH')) {
    exit;
}

class ShopGuide
{
    /** @deprecated Dùng Names::section('guide'). */
    public const SECTION_ID = Names::SECTIONS['guide'];
    public const SCRIPT_HANDLE = 'lix-shop-guide';
    public const GHN_LOOKUP_ACTION = 'lix_ghn_address_lookup';
    public const GHN_LOOKUP_NONCE = 'lix_ghn_address_lookup';

    private static bool $hooksRegistered = false;

    public function __construct()
    {
        if (self::$hooksRegistered) {
            return;
        }
        self::$hooksRegistered = true;

        add_filter('woocommerce_get_sections_advanced', [$this, 'addSection'], 25);
        add_filter('woocommerce_get_settings_advanced', [$this, 'filterSettings'], 25, 2);
        add_action('woocommerce_settings_advanced', [$this, 'renderSection'], 25);
        add_action('admin_enqueue_scripts', [$this, 'enqueueScripts'], 25);
        add_action('wp_ajax_' . self::GHN_LOOKUP_ACTION, [$this, 'ajaxGhnLookup']);
    }

    /**
     * Thêm section "Hướng dẫn cài đặt" ngay sau "Kiểm tra trước khi bán".
     *
     * @param array<string, string> $sections
     * @return array<string, string>
     */
    public function addSection(array $sections): array
    {
        $label = __('Hướng dẫn cài đặt', 'laca');
        $health_section = Names::section('health');
        $guide_section = Names::section('guide');

        if (isset($sections[$health_section])) {
            $ordered = [];
            foreach ($sections as $key => $val) {
                $ordered[$key] = $val;
                if ($key === $health_section) {
                    $ordered[$guide_section] = $label;
                }
            }

            return $ordered;
        }

        $sections[$guide_section] = $label;

        return $sections;
    }

    /**
     * Trả mảng rỗng cho section hướng dẫn để WooCommerce không in form mặc định.
     *
     * @param array<int, array<string, mixed>> $settings
     * @param string                           $current_section
     * @return array<int, array<string, mixed>>
     */
    public function filterSettings(array $settings, string $current_section): array
    {
        if ($current_section === Names::section('guide')) {
            return [];
        }

        return $settings;
    }

    /**
     * Render trang hướng dẫn & ẩn nút Lưu thay đổi.
     */
    public function renderSection(): void
    {
        global $current_section;

        if ($current_section !== Names::section('guide')) {
            return;
        }

        $GLOBALS['hide_save_button'] = true;

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Toàn bộ HTML đã escape 100% trong renderPageHtml().
        echo self::renderPageHtml();
    }

    /**
     * Nạp `dist/admin-child.js` trên trang hướng dẫn (điều hướng mobile `<select>`).
     */
    public function enqueueScripts(): void
    {
        if (!current_user_can('manage_woocommerce') || !self::isGuidePage()) {
            return;
        }

        ShopAssets::enqueueAdminChildScript(self::SCRIPT_HANDLE);
    }

    /**
     * Kiểm tra request hiện tại có đang mở trang hướng dẫn `lix_shop_guide` không.
     */
    public static function isGuidePage(): bool
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Chỉ đọc tên màn hình admin hiện tại.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash((string) $_GET['section'])) : '';
        // phpcs:enable

        return $page === 'wc-settings' && $tab === 'advanced' && $section === Names::section('guide');
    }

    /**
     * Nhóm mục lục hiển thị bên trái trang hướng dẫn.
     *
     * @return array<string, string>
     */
    public static function groupLabels(): array
    {
        return [
            'overview' => __('Tổng quan', 'laca'),
            'payment'  => __('Thanh toán & đơn hàng', 'laca'),
            'shipping' => __('Kho & vận chuyển', 'laca'),
        ];
    }

    /**
     * Toàn bộ nội dung hướng dẫn theo từng chủ đề (đặt trong hàm để tự dịch theo locale hiện tại).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function topics(): array
    {
        $health_url = class_exists(ShopHealthPage::class)
            ? ShopHealthPage::pageUrl()
            : admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section('health'));
        $zones_url = admin_url('admin.php?page=wc-settings&tab=shipping');

        return [
            [
                'anchor'       => 'start',
                'group'        => 'overview',
                'short'        => __('Bắt đầu nhanh', 'laca'),
                'title'        => __('Bắt đầu nhanh — Thứ tự thiết lập chuẩn', 'laca'),
                'action_url'   => $health_url,
                'action_label' => __('Mở Kiểm tra trước khi bán', 'laca'),
                'prepare'      => [
                    __('Tài khoản quản trị có quyền quản lý WooCommerce và website chạy HTTPS khi bán thật.', 'laca'),
                    __('Thông tin tài khoản ngân hàng nhận tiền VND, địa chỉ kho gửi hàng và tài khoản các hãng vận chuyển dự định dùng.', 'laca'),
                ],
                'steps'        => [
                    __('Bật cổng thanh toán: vào WooCommerce › Cài đặt › Thanh toán, bật Chuyển khoản ngân hàng (BACS) và/hoặc PayPal.', 'laca'),
                    __('Chuyển khoản & SePay: mở tab Chuyển khoản để nhập Mã BIN ngân hàng (VietQR), Số tài khoản ngân hàng (VietQR), Tên chủ tài khoản (VietQR) IN HOA không dấu và webhook SePay (nếu dùng).', 'laca'),
                    __('Kho & đóng gói: mở tab Kho & gói hàng khai báo Thông tin kho gửi hàng (Việt Nam), mã Tỉnh/Quận/Phường GHN và kích thước hộp mặc định.', 'laca'),
                    __('Hãng vận chuyển: mở tab Nội địa (GHN / Viettel Post) hoặc Quốc tế (DHL / UPS), nhập API key/token và tắt Chế độ Sandbox (thử nghiệm) khi chạy thật.', 'laca'),
                    __('Vùng giao hàng: vào WooCommerce › Cài đặt › Vận chuyển, thêm phương thức Lix của từng hãng vào vùng Việt Nam và vùng Quốc tế.', 'laca'),
                    __('Trang tra cứu đơn: tạo trang chứa shortcode [woocommerce_order_tracking], xuất bản rồi chọn ở ô Trang tra cứu đơn hàng trong tab Đơn hàng.', 'laca'),
                    __('Kiểm tra trước khi bán: mở trang Kiểm tra trước khi bán, xử lý hết mục lỗi và bấm Thử kết nối cho từng hãng.', 'laca'),
                ],
                'check'        => [
                    __('Trang Kiểm tra trước khi bán báo 0 lỗi bắt buộc và mọi hãng đang bật đều trả cước thành công khi bấm Thử kết nối.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Bật hãng vận chuyển trong cài đặt Lix nhưng quên thêm phương thức Lix vào Vùng giao hàng WooCommerce nên khách không thấy cước ở trang Thanh toán.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'payment-paypal',
                'group'        => 'payment',
                'short'        => __('PayPal & tỷ giá USD', 'laca'),
                'title'        => __('PayPal & quy đổi tỷ giá USD', 'laca'),
                'action_url'   => ShopSettings::tabUrl('payment'),
                'action_label' => __('Mở tab Thanh toán', 'laca'),
                'prepare'      => [
                    __('Plugin thanh toán PayPal (ví dụ WooCommerce PayPal Payments) đã cài và kích hoạt trong WooCommerce › Cài đặt › Thanh toán.', 'laca'),
                    __('Tài khoản PayPal Sandbox để thử quy đổi USD trước khi mở bán thật.', 'laca'),
                ],
                'steps'        => [
                    __('Vào WooCommerce › Cài đặt › Thanh toán, bấm vào từng cổng PayPal đang dùng và xem tham số section=... trên thanh địa chỉ trình duyệt để biết chính xác ID cổng (mặc định đã điền sẵn nhóm ppcp-*).', 'laca'),
                    __('Nhập Phí giao dịch PayPal (%) muốn cộng thêm vào đơn khi khách chọn PayPal (nhập 0 để tắt).', 'laca'),
                    __('Nhập Tỷ giá VND/USD lớn hơn 0 (nên cộng biên an toàn so với tỷ giá ngân hàng); tỷ giá này dùng chung cho cả quy đổi PayPal và báo giá vận chuyển quốc tế.', 'laca'),
                    __('Bật Thu PayPal bằng USD, thử đặt 1 đơn trên PayPal Sandbox để đối chiếu số tiền USD trên màn hình PayPal trước khi chuyển sang tài khoản thật.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ PayPal & quy đổi tỷ giá hiện nhãn Sẵn sàng; chọn PayPal ở trang Thanh toán thấy dòng phụ phí và số tiền quy đổi USD khớp tỷ giá đã nhập.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Bật Thu PayPal bằng USD nhưng để trống Tỷ giá VND/USD khiến thanh toán PayPal không quy đổi được.', 'laca'),
                    __('PayPal không hỗ trợ hoàn tiền tự động từ VND sang USD: khi hoàn đơn cần thao tác trực tiếp trên trang quản trị PayPal.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('PayPal Developer Portal', 'laca'), 'url' => 'https://developer.paypal.com/'],
                    ['label' => __('PayPal Sandbox', 'laca'), 'url' => 'https://sandbox.paypal.com/'],
                ],
            ],
            [
                'anchor'       => 'bank-vietqr',
                'group'        => 'payment',
                'short'        => __('Chuyển khoản (VietQR)', 'laca'),
                'title'        => __('Chuyển khoản ngân hàng (VietQR)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('bank'),
                'action_label' => __('Mở tab Chuyển khoản', 'laca'),
                'prepare'      => [
                    __('Số tài khoản nhận tiền VND và tên chủ tài khoản viết IN HOA không dấu đúng như hiển thị trên ứng dụng ngân hàng.', 'laca'),
                    __('Mã BIN ngân hàng gồm 6 chữ số theo chuẩn Napas/VietQR (ví dụ Vietcombank: 970436, Techcombank: 970407, MB: 970422).', 'laca'),
                ],
                'steps'        => [
                    __('Vào WooCommerce › Cài đặt › Thanh toán và bật cổng Chuyển khoản ngân hàng trực tiếp (BACS).', 'laca'),
                    __('Mở danh sách ngân hàng VietQR (api.vietqr.io/v2/banks), tìm đúng ngân hàng của bạn và sao chép giá trị trường bin (6 chữ số).', 'laca'),
                    __('Mở tab Chuyển khoản trong cài đặt Lix, điền Mã BIN ngân hàng (VietQR), Số tài khoản ngân hàng (VietQR), Tên chủ tài khoản (VietQR) viết IN HOA không dấu, Tiền tố mã nội dung chuyển khoản (mặc định LIX) và Mẫu hình ảnh VietQR (nên chọn Compact 2 (mặc định)), rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ Chuyển khoản ngân hàng (VietQR) hiện nhãn Sẵn sàng.', 'laca'),
                    __('Đặt thử 1 đơn chọn Chuyển khoản ngân hàng và quét mã QR trên trang cảm ơn bằng app ngân hàng để kiểm tra số tiền và nội dung LIX... tự điền đúng.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Nhập tên viết tắt (VCB, TCB) thay vì mã BIN 6 chữ số khiến ảnh QR không tạo được.', 'laca'),
                    __('Tên chủ tài khoản có dấu tiếng Việt hoặc khoảng trắng thừa có thể hiển thị lỗi trên một số ứng dụng ngân hàng.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('Tra mã BIN ngân hàng (VietQR API)', 'laca'), 'url' => 'https://api.vietqr.io/v2/banks'],
                    ['label' => __('Trang chủ VietQR', 'laca'), 'url' => 'https://www.vietqr.io/'],
                ],
            ],
            [
                'anchor'       => 'bank-sepay',
                'group'        => 'payment',
                'short'        => __('SePay tự xác nhận', 'laca'),
                'title'        => __('Tự động xác nhận chuyển khoản (SePay)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('bank'),
                'action_label' => __('Mở tab Chuyển khoản', 'laca'),
                'prepare'      => [
                    __('Tài khoản SePay tại my.sepay.vn đã liên kết tài khoản ngân hàng nhận tiền.', 'laca'),
                    __('Website đang chạy HTTPS công khai để SePay gửi webhook về được.', 'laca'),
                ],
                'steps'        => [
                    __('Đăng nhập my.sepay.vn và liên kết đúng tài khoản ngân hàng đã khai báo ở thẻ VietQR.', 'laca'),
                    __('Bật công tắc SePay trong tab Chuyển khoản của Lix, sao chép URL webhook hiển thị ngay đầu thẻ SePay.', 'laca'),
                    __('Trên my.sepay.vn, tạo Webhook mới: dán URL vừa sao chép, chọn sự kiện tiền vào, chọn kiểu chứng thực là API Key và tạo một chuỗi khoá bí mật đủ mạnh.', 'laca'),
                    __('Dán đúng chuỗi API Key đó vào ô SePay API Key trong Lix (hoặc khai báo hằng số LIX_SEPAY_API_KEY trong wp-config.php) rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ SePay – Tự xác nhận chuyển khoản hiện nhãn Sẵn sàng.', 'laca'),
                    __('Tạo 1 đơn thử số tiền nhỏ và chuyển khoản đúng nội dung LIX...; sau vài giây đơn tự chuyển sang trạng thái Đang xử lý và ghi log giao dịch.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Chọn nhầm kiểu chứng thực trên SePay (không phải API Key) hoặc dán thừa khoảng trắng khiến webhook bị từ chối HTTP 401.', 'laca'),
                    __('Chạy thử trên tên miền local HTTP: máy chủ SePay không thể gọi vào localhost.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('Cổng quản trị SePay', 'laca'), 'url' => 'https://my.sepay.vn/'],
                    ['label' => __('Tài liệu Webhook SePay', 'laca'), 'url' => 'https://docs.sepay.vn/tich-hop-webhooks.html'],
                ],
            ],
            [
                'anchor'       => 'orders-timeout',
                'group'        => 'payment',
                'short'        => __('Tự huỷ đơn quá hạn', 'laca'),
                'title'        => __('Thời hạn tự huỷ đơn chuyển khoản chưa thanh toán', 'laca'),
                'action_url'   => ShopSettings::tabUrl('orders'),
                'action_label' => __('Mở tab Đơn hàng', 'laca'),
                'prepare'      => [
                    __('WP-Cron hoặc cron thật của hosting đang hoạt động ổn định.', 'laca'),
                ],
                'steps'        => [
                    __('Mở tab Đơn hàng trong cài đặt Lix.', 'laca'),
                    __('Nhập số giờ giữ đơn chuyển khoản ở trạng thái Tạm giữ vào ô Thời hạn tự huỷ đơn chuyển khoản (giờ) (khuyến nghị 24–48 giờ; nhập 0 để tắt).', 'laca'),
                    __('Bấm Lưu thay đổi. Hệ thống tự gửi 1 email nhắc thanh toán ở mốc nửa thời hạn và tự huỷ hoàn kho khi hết hạn.', 'laca'),
                ],
                'check'        => [
                    __('Mục Tự huỷ đơn chưa thanh toán trên trang Kiểm tra trước khi bán báo Đạt với đúng số giờ đã chọn.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Đặt 0 giờ làm đơn chưa thanh toán giữ tồn kho vô thời hạn; đặt quá ngắn (1–2 giờ) dễ huỷ nhầm đơn khách chuyển khoản chậm.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'orders-tracking-page',
                'group'        => 'payment',
                'short'        => __('Trang tra cứu đơn', 'laca'),
                'title'        => __('Trang tra cứu đơn hàng cho khách vãng lai', 'laca'),
                'action_url'   => ShopSettings::tabUrl('orders'),
                'action_label' => __('Mở tab Đơn hàng', 'laca'),
                'prepare'      => [
                    __('Quyền tạo và xuất bản Trang (Pages) trong WordPress.', 'laca'),
                ],
                'steps'        => [
                    __('Vào Trang › Thêm trang mới, đặt tiêu đề (ví dụ Tra cứu đơn hàng), chèn shortcode [woocommerce_order_tracking] vào nội dung và bấm Xuất bản.', 'laca'),
                    __('Nếu website bật Polylang tiếng Anh, bấm tạo bản dịch tiếng Anh cho trang đó, chèn cùng shortcode [woocommerce_order_tracking] và Xuất bản.', 'laca'),
                    __('Mở tab Đơn hàng trong cài đặt Lix, chọn trang vừa xuất bản ở ô Trang tra cứu đơn hàng rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Mục Trang tra cứu đơn hàng trên trang Kiểm tra trước khi bán báo Đạt.', 'laca'),
                    __('Mở trang tra cứu ở cửa sổ ẩn danh, nhập mã đơn và email đặt hàng để xem trạng thái cùng hành trình vận đơn.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Để trang ở trạng thái Nháp (Draft), gõ sai chính tả shortcode hoặc quên tạo bản dịch tiếng Anh khi bật Polylang.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'orders-auto-create',
                'group'        => 'payment',
                'short'        => __('Tự tạo vận đơn', 'laca'),
                'title'        => __('Tự động tạo vận đơn khi chuyển Đang đóng gói', 'laca'),
                'action_url'   => ShopSettings::tabUrl('orders'),
                'action_label' => __('Mở tab Đơn hàng', 'laca'),
                'prepare'      => [
                    __('Kho gửi hàng và ít nhất 1 hãng vận chuyển API (GHN, Viettel Post, DHL hoặc UPS) đã ở trạng thái Sẵn sàng.', 'laca'),
                ],
                'steps'        => [
                    __('Kiểm tra trước bằng cách tạo thủ công 1 vận đơn trong trang chi tiết đơn hàng để chắc chắn thông tin kho, cân nặng và nhãn in đúng ý.', 'laca'),
                    __('Mở tab Đơn hàng, bật Tự tạo vận đơn khi chuyển sang Đang đóng gói rồi bấm Lưu thay đổi.', 'laca'),
                    __('Khi admin chuyển đơn sang Đang đóng gói, hệ thống xếp hàng nền qua Action Scheduler để gọi API hãng và lưu mã vận đơn vào đơn.', 'laca'),
                ],
                'check'        => [
                    __('Chuyển thử 1 đơn chọn hãng API sang Đang đóng gói và kiểm tra ghi chú đơn hàng + metabox Vận chuyển sau ít giây.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Bật tự động khi hãng vẫn đang ở Sandbox hoặc thiếu cân nặng sản phẩm khiến tác vụ tạo vận đơn thất bại trong Scheduled Actions.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'warehouse-sender',
                'group'        => 'shipping',
                'short'        => __('Kho gửi & đóng gói', 'laca'),
                'title'        => __('Thông tin kho gửi hàng & quy cách đóng gói', 'laca'),
                'action_url'   => ShopSettings::tabUrl('warehouse'),
                'action_label' => __('Mở tab Kho & gói hàng', 'laca'),
                'prepare'      => [
                    __('Tên cửa hàng/kho, số điện thoại liên hệ tài xế lấy hàng và địa chỉ lấy hàng chi tiết tại Việt Nam.', 'laca'),
                    __('Kích thước (dài × rộng × cao cm) và khối lượng hộp đóng gói tiêu chuẩn của shop.', 'laca'),
                ],
                'steps'        => [
                    __('Mở tab Kho & gói hàng, điền đầy đủ Tên người gửi / kho, Số điện thoại kho gửi và Địa chỉ kho gửi (số nhà, tên đường).', 'laca'),
                    __('Điền 3 mã hành chính GHN (Tỉnh/Thành, Quận/Huyện, Phường/Xã) theo hướng dẫn mục Lấy mã địa chỉ kho GHN.', 'laca'),
                    __('Ở thẻ Quy cách đóng gói, bảo hiểm & lưu ý giao hàng, nhập Khối lượng bao bì (gram), Cân nặng mặc định mỗi sản phẩm (gram) (dùng khi sản phẩm quên nhập cân nặng), kích thước hộp mặc định, Lưu ý giao hàng GHN (required_note) và bật Khai giá bảo hiểm hàng hoá nếu muốn khai đúng giá trị hàng.', 'laca'),
                ],
                'check'        => [
                    __('Cả 2 thẻ Thông tin kho gửi hàng (Việt Nam) và Quy cách đóng gói, bảo hiểm & lưu ý giao hàng đều hiện nhãn Sẵn sàng.', 'laca'),
                    __('Kiểm tra mục Cân nặng sản phẩm trên trang Kiểm tra trước khi bán để bổ sung cân nặng thật cho từng sản phẩm.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Để trống số điện thoại hoặc nhập hộp 0 cm khiến API hãng từ chối báo giá và không tạo được vận đơn.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'warehouse-ghn-codes',
                'group'        => 'shipping',
                'short'        => __('Mã địa chỉ kho GHN', 'laca'),
                'title'        => __('Lấy mã Tỉnh / Quận / Phường kho gửi (GHN)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('warehouse'),
                'action_label' => __('Mở tab Kho & gói hàng', 'laca'),
                'prepare'      => [
                    __('GHN API Token hợp lệ đã nhập ở tab Nội địa (phải khớp chế độ Sandbox/Live đang chọn).', 'laca'),
                ],
                'steps'        => [
                    __('Cách 1 (nhanh nhất) — Nếu đã lưu GHN API Token, ngay trong thẻ Thông tin kho gửi hàng (Việt Nam) (tab Kho & gói hàng) sẽ hiện nút Tra mã từ GHN: bấm mở, chọn lần lượt Tỉnh/Thành (GHN) → Quận/Huyện (GHN) → Phường/Xã (GHN) để tự điền đúng 3 ô mã rồi bấm Lưu thay đổi.', 'laca'),
                    __('Cách 2 — Đăng nhập khachhang.ghn.vn › Quản lý cửa hàng để đối chiếu đúng địa chỉ kho lấy hàng gắn với ShopID của bạn.', 'laca'),
                    __('Cách 3 — Tra trực tiếp bằng API Master Data của GHN từ Terminal bằng lệnh curl bên dưới (dùng read -s để không lộ token trong lịch sử lệnh). Lưu ý: gọi master-data/district không truyền province_id sẽ trả toàn bộ quận/huyện kèm sẵn ProvinceID.', 'laca'),
                ],
                'commands'     => [
                    [
                        'caption' => __('Lệnh tra mã ProvinceID, DistrictID và WardCode từ API GHN (thay 1442 bằng DistrictID của kho):', 'laca'),
                        'code'    => "read -s -p \"GHN Token: \" GHN_TOKEN && echo\n# 1. Danh sach Tinh/Thanh (ProvinceID)\ncurl -s \"https://online-gateway.ghn.vn/shiip/public-api/master-data/province\" -H \"Token: \$GHN_TOKEN\"\n# 2. Danh sach Quan/Huyen (tra du DistrictID + ProvinceID)\ncurl -s -X POST \"https://online-gateway.ghn.vn/shiip/public-api/master-data/district\" \\\n  -H \"Token: \$GHN_TOKEN\" -H \"Content-Type: application/json\" -d '{}'\n# 3. Danh sach Phuong/Xa theo DistrictID\ncurl -s -X POST \"https://online-gateway.ghn.vn/shiip/public-api/master-data/ward\" \\\n  -H \"Token: \$GHN_TOKEN\" -H \"Content-Type: application/json\" -d '{\"district_id\":1442}'",
                    ],
                ],
                'check'        => [
                    __('Sau khi lưu đủ Mã Tỉnh/Thành kho gửi (GHN), Mã Quận/Huyện kho gửi (GHN) và Mã Phường/Xã kho gửi (GHN), thẻ Thông tin kho gửi hàng (Việt Nam) chuyển sang trạng thái Sẵn sàng.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Nhập tên chữ ("Quận 1") thay vì mã số DistrictID hoặc nhập WardCode không thuộc đúng DistrictID đã chọn khiến GHN báo lỗi địa chỉ gửi.', 'laca'),
                    __('Dùng token thật nhưng vẫn bật Chế độ Sandbox (thử nghiệm) ở thẻ GHN (Giao Hàng Nhanh) làm API master-data trả rỗng.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('Cổng khách hàng GHN', 'laca'), 'url' => 'https://khachhang.ghn.vn/'],
                    ['label' => __('Tài liệu GHN: Get Province', 'laca'), 'url' => 'https://developer.ghn.vn/vi/docs/master-data/get-province'],
                    ['label' => __('Tài liệu GHN: Get District', 'laca'), 'url' => 'https://developer.ghn.vn/vi/docs/master-data/get-district'],
                    ['label' => __('Tài liệu GHN: Get Ward', 'laca'), 'url' => 'https://developer.ghn.vn/vi/docs/master-data/get-ward'],
                ],
            ],
            [
                'anchor'       => 'ghn',
                'group'        => 'shipping',
                'short'        => __('GHN & Webhook', 'laca'),
                'title'        => __('Kết nối GHN (Token, Shop ID, Sandbox & Webhook)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('domestic'),
                'action_label' => __('Mở tab Nội địa', 'laca'),
                'prepare'      => [
                    __('Tài khoản cửa hàng GHN tại khachhang.ghn.vn (chạy thật) hoặc tài khoản thử nghiệm riêng của GHN (khi dùng Sandbox).', 'laca'),
                    __('Đã điền xong 3 mã địa chỉ kho gửi GHN ở tab Kho & gói hàng.', 'laca'),
                ],
                'steps'        => [
                    __('Đăng nhập khachhang.ghn.vn (hoặc developer.ghn.vn › Quản lý token), tạo hoặc sao chép API Token và ghi lại Shop ID (số nguyên của cửa hàng — khác với mã Client).', 'laca'),
                    __('Mở tab Nội địa trong cài đặt Lix, bật công tắc GHN, dán GHN API Token và GHN Shop ID (hoặc khai báo hằng LIX_GHN_TOKEN / LIX_GHN_SHOP_ID trong wp-config.php).', 'laca'),
                    __('Nếu dùng token thật từ khachhang.ghn.vn, BẮT BUỘC bỏ chọn Chế độ Sandbox (thử nghiệm) rồi bấm Lưu thay đổi. Chế độ Sandbox (thử nghiệm) chỉ dùng với tài khoản thử nghiệm riêng của GHN.', 'laca'),
                    __('Cấu hình webhook tự cập nhật hành trình: sao chép URL webhook có sẵn ?token=... ngay đầu thẻ GHN (Giao Hàng Nhanh), mở developer.ghn.vn › Cấu hình webhook › mục Order rồi dán URL đó và lưu. Webhook chỉ nhận sự kiện khi thẻ GHN (Giao Hàng Nhanh) ở trạng thái Sẵn sàng.', 'laca'),
                ],
                'commands'     => [
                    [
                        'caption' => __('Kiểm tra nhanh endpoint webhook GHN (có ?token= phải trả {"success":true}, bỏ ?token= phải trả HTTP 401):', 'laca'),
                        'code'    => sprintf(
                            "curl -s -X POST \"https://ten-mien-cua-ban/wp-json/%1\$s/webhook/ghn?token=KHOA_WEBHOOK\" \\\n  -H \"Content-Type: application/json\" -d '{}'\n# Bo tham so ?token= phai tra HTTP 401:\ncurl -i -s -X POST \"https://ten-mien-cua-ban/wp-json/%1\$s/webhook/ghn\" \\\n  -H \"Content-Type: application/json\" -d '{}'",
                            Names::restNamespace()
                        ),
                    ],
                ],
                'check'        => [
                    __('Thẻ GHN (Giao Hàng Nhanh) hiện nhãn Sẵn sàng và nút Thử kết nối ở trang Kiểm tra trước khi bán trả cước thành công.', 'laca'),
                    __('Lệnh curl kiểm tra webhook kèm đúng token trả về {"success":true}.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Bật Chế độ Sandbox (thử nghiệm) nhưng dán token thật từ khachhang.ghn.vn — đây là lỗi phổ biến nhất khiến GHN báo sai token/ShopID.', 'laca'),
                    __('Nhập nhầm mã Client (Client ID) thay vì GHN Shop ID hoặc thử webhook khi thẻ GHN (Giao Hàng Nhanh) chưa Sẵn sàng (hệ thống trả 401).', 'laca'),
                ],
                'links'        => [
                    ['label' => __('Cổng khách hàng GHN', 'laca'), 'url' => 'https://khachhang.ghn.vn/'],
                    ['label' => __('Cổng lập trình GHN', 'laca'), 'url' => 'https://developer.ghn.vn/vi'],
                ],
            ],
            [
                'anchor'       => 'vtp',
                'group'        => 'shipping',
                'short'        => __('Viettel Post', 'laca'),
                'title'        => __('Kết nối Viettel Post (Token, kho gửi & webhook)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('domestic'),
                'action_label' => __('Mở tab Nội địa', 'laca'),
                'prepare'      => [
                    __('Tài khoản đối tác Viettel Post tại partner.viettelpost.vn (token dài hạn hoặc cặp tài khoản/mật khẩu).', 'laca'),
                    __('Đã nhập GHN Token + Shop ID để có danh sách địa chỉ hành chính Việt Nam cho trang Thanh toán (không bắt buộc bật giao GHN).', 'laca'),
                ],
                'steps'        => [
                    __('Mở tab Nội địa, bật công tắc Viettel Post, bỏ chọn Chế độ Sandbox (thử nghiệm) nếu dùng tài khoản thật.', 'laca'),
                    __('Nhập Viettel Post Token dài hạn (ưu tiên) HOẶC nhập Tài khoản Viettel Post và Mật khẩu Viettel Post, sau đó bấm Lưu thay đổi.', 'laca'),
                    __('Tải lại trang cài đặt: ô Kho gửi hàng Viettel Post sẽ tự gọi API lấy danh sách kho gắn với tài khoản — chọn đúng kho gửi và điền Mã dịch vụ Viettel Post cho phép (ví dụ VCN,VTK hoặc để trống) rồi bấm Lưu thay đổi lần nữa.', 'laca'),
                    __('Khai báo URL webhook hiển thị đầu thẻ Viettel Post cùng chuỗi Khoá bí mật webhook Viettel Post trên cổng đối tác Viettel Post để nhận cập nhật hành trình tự động.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ Viettel Post hiện nhãn Sẵn sàng và nút Thử kết nối ở trang Kiểm tra trước khi bán trả cước thành công.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Chưa bấm Lưu xác thực và tải lại trang nên danh sách Kho gửi hàng Viettel Post còn trống.', 'laca'),
                    __('Quên cấu hình GHN Token + Shop ID làm checkout không có danh sách Tỉnh/Quận/Phường để quy đổi địa chỉ sang Viettel Post.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('Cổng đối tác Viettel Post', 'laca'), 'url' => 'https://partner.viettelpost.vn/'],
                ],
            ],
            [
                'anchor'       => 'vnpost',
                'group'        => 'shipping',
                'short'        => __('VNPost (nhập tay)', 'laca'),
                'title'        => __('Bưu điện Việt Nam (VNPost — nhập tay mã vận đơn)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('domestic'),
                'action_label' => __('Mở tab Nội địa', 'laca'),
                'prepare'      => [
                    __('Mã vận đơn VNPost sau khi gửi bưu cục.', 'laca'),
                ],
                'steps'        => [
                    __('VNPost không cần nhập API key hay khoá kết nối trong trang cài đặt Lix.', 'laca'),
                    __('Mở trang chi tiết đơn hàng trong WooCommerce › Đơn hàng, tìm hộp Vận chuyển › khu Nhập mã vận đơn tay, chọn hãng VNPost, dán mã vận đơn rồi bấm Lưu mã vận đơn.', 'laca'),
                    __('Khi chuyển đơn sang trạng thái Đã giao vận chuyển, email thông báo sẽ tự kèm mã vận đơn và link tra cứu cho khách.', 'laca'),
                ],
                'check'        => [
                    __('Mã vận đơn VNPost hiển thị trong bảng vận đơn của trang chi tiết đơn và trang theo dõi đơn của khách.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Gõ thừa khoảng trắng trong mã vận đơn làm link tra cứu trên trang bưu điện không nhận ra mã.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'intl-sender',
                'group'        => 'shipping',
                'short'        => __('Người gửi quốc tế', 'laca'),
                'title'        => __('Người gửi quốc tế, MST, Incoterm & chặn quốc gia', 'laca'),
                'action_url'   => ShopSettings::tabUrl('intl'),
                'action_label' => __('Mở tab Quốc tế', 'laca'),
                'prepare'      => [
                    __('Tên công ty, người liên hệ, địa chỉ kho viết bằng tiếng Anh KHÔNG DẤU, số điện thoại kèm mã vùng +84 và mã bưu chính (Postcode).', 'laca'),
                    __('Tỷ giá VND/USD đã nhập ở tab Thanh toán và mã HS cho từng sản phẩm (nếu xuất khẩu thường xuyên).', 'laca'),
                ],
                'steps'        => [
                    __('Mở tab Quốc tế, điền đầy đủ thông tin trong thẻ Người gửi quốc tế & hải quan bằng tiếng Anh không dấu (quốc gia xuất khẩu cố định là VN).', 'laca'),
                    __('Nhập Mã số thuế người xuất khẩu (Tax ID / VAT) nếu muốn in lên hoá đơn thương mại hải quan.', 'laca'),
                    __('Chọn Điều kiện giao hàng (Incoterm): DAP nghĩa là người nhận tự đóng thuế nhập khẩu tại nước đến (phổ biến cho bán lẻ); DDP nghĩa là cửa hàng chịu thuế nhập khẩu thay khách (hãng tính thêm phí dịch vụ).', 'laca'),
                    __('Đặt Phụ phí dự phòng cước quốc tế (%) để bù biến động tỷ giá/phụ phí nhiên liệu và chọn các quốc gia cần chặn ở ô Quốc gia chặn giao hàng quốc tế (nếu có), rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Mục Người gửi quốc tế & hải quan trên trang Kiểm tra trước khi bán báo Đạt.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Nhập dấu tiếng Việt trong địa chỉ gửi quốc tế khiến DHL/UPS từ chối tạo nhãn PDF hoặc lỗi ký tự trên hoá đơn thương mại.', 'laca'),
                    __('Chưa nhập Tỷ giá VND/USD ở tab Thanh toán khiến hệ thống không thể quy đổi cước quốc tế sang VND.', 'laca'),
                ],
                'links'        => [],
            ],
            [
                'anchor'       => 'dhl',
                'group'        => 'shipping',
                'short'        => __('DHL Express', 'laca'),
                'title'        => __('Kết nối DHL Express (MyDHL API)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('intl'),
                'action_label' => __('Mở tab Quốc tế', 'laca'),
                'prepare'      => [
                    __('Số tài khoản shipper DHL Express gồm 9 chữ số (Account Number) đã ký hợp đồng xuất khẩu tại Việt Nam.', 'laca'),
                    __('Tài khoản trên DHL Developer Portal đã được duyệt quyền truy cập DHL Express – MyDHL API.', 'laca'),
                ],
                'steps'        => [
                    __('Đăng nhập developer.dhl.com, tạo ứng dụng mới và đăng ký dịch vụ DHL Express – MyDHL API để nhận API Key và API Secret (môi trường Test và Production được DHL cấp quyền riêng).', 'laca'),
                    __('Mở tab Quốc tế trong cài đặt Lix, bật công tắc DHL Express (MyDHL API), nhập DHL API Key, DHL API Secret (hoặc hằng LIX_DHL_API_KEY / LIX_DHL_API_SECRET) và Số tài khoản DHL Express (Account Number) 9 chữ số.', 'laca'),
                    __('Chọn Chế độ Sandbox (thử nghiệm) đúng với bộ khoá đang nhập (tắt khi chuyển sang khoá Production).', 'laca'),
                    __('Nhập Mã sản phẩm DHL cho phép (ví dụ P cho Express Worldwide, hoặc để trống để hiện đủ gói) và giữ bật Sinh hoá đơn thương mại (Commercial Invoice) rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ DHL Express hiện Sẵn sàng và nút Thử kết nối ở trang Kiểm tra trước khi bán trả báo giá thành công.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Dùng cặp khoá Test nhưng tắt Sandbox (hoặc ngược lại) làm MyDHL API trả lỗi 401 Unauthorized.', 'laca'),
                    __('Quên điền đủ địa chỉ người gửi quốc tế tiếng Anh không dấu hoặc thiếu Tỷ giá VND/USD.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('DHL Developer Portal', 'laca'), 'url' => 'https://developer.dhl.com/'],
                    ['label' => __('Tài liệu MyDHL API', 'laca'), 'url' => 'https://developer.dhl.com/api-reference/dhl-express-mydhl-api'],
                ],
            ],
            [
                'anchor'       => 'ups',
                'group'        => 'shipping',
                'short'        => __('UPS (OAuth2)', 'laca'),
                'title'        => __('Kết nối UPS (OAuth2 REST API)', 'laca'),
                'action_url'   => ShopSettings::tabUrl('intl'),
                'action_label' => __('Mở tab Quốc tế', 'laca'),
                'prepare'      => [
                    __('Mã tài khoản gửi hàng UPS (Shipper Number) gồm 6 ký tự chữ và số.', 'laca'),
                    __('Tài khoản trên UPS Developer Portal (developer.ups.com) đã gắn đúng Shipper Number.', 'laca'),
                ],
                'steps'        => [
                    __('Đăng nhập developer.ups.com › Apps › Add App, gắn tài khoản shipper và bật các sản phẩm API: Authorization (OAuth), Rating, Shipping và Tracking để nhận Client ID và Client Secret.', 'laca'),
                    __('Mở tab Quốc tế trong cài đặt Lix, bật công tắc UPS (OAuth2 REST API), nhập UPS Client ID, UPS Client Secret (hoặc hằng LIX_UPS_CLIENT_ID / LIX_UPS_CLIENT_SECRET) và Mã tài khoản gửi hàng UPS (Shipper Number) 6 ký tự.', 'laca'),
                    __('Bật Chế độ Sandbox (CIE) khi dùng app thử nghiệm và tắt khi dùng ứng dụng Production.', 'laca'),
                    __('Tuỳ chọn nhập Mã dịch vụ UPS cho phép (ví dụ 65,07) và bật Dùng giá thoả thuận (Negotiated Rates) nếu tài khoản UPS có mức giá hợp đồng, rồi bấm Lưu thay đổi.', 'laca'),
                ],
                'check'        => [
                    __('Thẻ UPS hiện Sẵn sàng và nút Thử kết nối ở trang Kiểm tra trước khi bán lấy được OAuth token cùng báo giá.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Chưa bật đủ 4 sản phẩm API (OAuth, Rating, Shipping, Tracking) trên UPS App khiến gọi báo giá hoặc tạo vận đơn bị lỗi 403.', 'laca'),
                    __('Nhập sai Shipper Number 6 ký tự hoặc bật Negotiated Rates trên tài khoản chưa kích hoạt giá hợp đồng.', 'laca'),
                ],
                'links'        => [
                    ['label' => __('UPS Developer Portal', 'laca'), 'url' => 'https://developer.ups.com/'],
                ],
            ],
            [
                'anchor'       => 'zones',
                'group'        => 'shipping',
                'short'        => __('Vùng giao hàng WC', 'laca'),
                'title'        => __('Gắn hãng vận chuyển Lix vào Vùng giao hàng WooCommerce', 'laca'),
                'action_url'   => $zones_url,
                'action_label' => __('Mở Vùng giao hàng', 'laca'),
                'prepare'      => [
                    __('Ít nhất 1 hãng vận chuyển nội địa hoặc quốc tế đã cấu hình Sẵn sàng trong cài đặt Lix.', 'laca'),
                ],
                'steps'        => [
                    __('Vào WooCommerce › Cài đặt › Vận chuyển › Vùng giao hàng.', 'laca'),
                    __('Tạo vùng Việt Nam (chọn khu vực Vietnam), bấm Thêm phương thức giao hàng và chọn các phương thức Lix tương ứng (GHN, Viettel Post).', 'laca'),
                    __('Tạo vùng Quốc tế (hoặc dùng "Các khu vực không nằm trong vùng nào"), thêm phương thức Lix cho DHL Express và/hoặc UPS.', 'laca'),
                    __('Lưu vùng giao hàng rồi kiểm tra lại ở trang Thanh toán bằng một địa chỉ VN và một địa chỉ nước ngoài.', 'laca'),
                ],
                'check'        => [
                    __('Nhóm Vùng giao hàng trên trang Kiểm tra trước khi bán báo Đạt cho mọi hãng đang bật.', 'laca'),
                ],
                'pitfalls'     => [
                    __('Tạo vùng Việt Nam nhưng quên thêm phương thức Lix, hoặc đặt vùng Quốc tế lên trên vùng Việt Nam làm đơn nội địa bị khớp nhầm vùng.', 'laca'),
                ],
                'links'        => [],
            ],
        ];
    }

    /**
     * Trả bản đồ anchor → topic để tra cứu nhanh O(1).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function topicsByAnchor(): array
    {
        $map = [];
        foreach (self::topics() as $topic) {
            $anchor = (string) ($topic['anchor'] ?? '');
            if ($anchor !== '') {
                $map[$anchor] = $topic;
            }
        }

        return $map;
    }

    /**
     * URL trang hướng dẫn, có gắn `#anchor` nếu hợp lệ theo whitelist `topics()`.
     */
    public static function url(string $anchor = ''): string
    {
        $base = admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section('guide'));
        $clean = sanitize_key($anchor);
        if ($clean === '') {
            return $base;
        }

        $topics = self::topicsByAnchor();
        if (!isset($topics[$clean])) {
            return $base;
        }

        return $base . '#' . $clean;
    }

    /**
     * Trả HTML link mở hướng dẫn cho cấp thẻ (`card`) hoặc cấp ô (`field`), đã escape 100%.
     *
     * Lưu ý: dùng chung class `lix-guide-trigger` và anchor nằm sẵn trong `#hash` của `href`
     * nên ngay cả khi WooCommerce chạy `wp_kses_post()` lên `desc` của ô cài đặt, JS ngăn trượt
     * (Phương án B) vẫn đọc đúng anchor mà không cần thuộc tính `data-*` riêng.
     */
    public static function helpLink(string $anchor, string $variant = 'card'): string
    {
        $clean = sanitize_key($anchor);
        $topics = self::topicsByAnchor();
        if ($clean === '' || !isset($topics[$clean])) {
            return '';
        }

        $topic_title = (string) ($topics[$clean]['title'] ?? '');
        $aria_label = sprintf(
            /* translators: %s: tiêu đề mục hướng dẫn */
            __('Xem hướng dẫn: %s', 'laca'),
            $topic_title
        );
        $href = self::url($clean);

        if ($variant === 'field') {
            return sprintf(
                ' <a class="lix-guide-trigger lix-guide-trigger--field" href="%1$s" target="_blank" rel="noopener noreferrer" aria-label="%2$s" title="%2$s">%3$s</a>',
                esc_url($href),
                esc_attr($aria_label),
                esc_html__('Xem hướng dẫn', 'laca')
            );
        }

        return sprintf(
            '<a class="lix-guide-trigger lix-guide-trigger--card" href="%1$s" target="_blank" rel="noopener noreferrer" aria-label="%2$s" data-lix-guide-open="%3$s"><span class="lix-guide-trigger__icon" aria-hidden="true">?</span><span>%4$s</span></a>',
            esc_url($href),
            esc_attr($aria_label),
            esc_attr($clean),
            esc_html__('Hướng dẫn', 'laca')
        );
    }

    /**
     * Render toàn bộ trang "Hướng dẫn cài đặt" (section `lix_shop_guide`, escape 100%).
     */
    public static function renderPageHtml(): string
    {
        $topics = self::topics();
        $groups = self::groupLabels();
        $settings_url = ShopSettings::tabUrl(ShopSettings::DEFAULT_TAB);
        $health_url = class_exists(ShopHealthPage::class)
            ? ShopHealthPage::pageUrl()
            : admin_url('admin.php?page=wc-settings&tab=advanced&section=' . Names::section('health'));

        $grouped = [];
        foreach (array_keys($groups) as $gkey) {
            $grouped[$gkey] = [];
        }
        foreach ($topics as $topic) {
            $gkey = (string) ($topic['group'] ?? 'overview');
            if (!isset($grouped[$gkey])) {
                $grouped[$gkey] = [];
            }
            $grouped[$gkey][] = $topic;
        }

        ob_start();
        ?>
        <div class="lix-guide" data-lix-guide-page="1">
            <div class="lix-guide__header">
                <div class="lix-guide__header-main">
                    <h2 class="lix-guide__title"><?php esc_html_e('Hướng dẫn cài đặt Lix', 'laca'); ?></h2>
                    <p class="lix-guide__subtitle">
                        <?php esc_html_e('Từng bước cấu hình thanh toán, mã BIN VietQR, địa chỉ kho GHN, webhook hãng vận chuyển và kiểm tra trước khi bán.', 'laca'); ?>
                    </p>
                </div>
                <div class="lix-guide__head-actions">
                    <a class="lix-guide__btn" href="<?php echo esc_url($settings_url); ?>">
                        <?php esc_html_e('Mở cài đặt Lix', 'laca'); ?> &rarr;
                    </a>
                    <a class="lix-guide__btn" href="<?php echo esc_url($health_url); ?>">
                        <?php esc_html_e('Kiểm tra trước khi bán', 'laca'); ?> &rarr;
                    </a>
                </div>
            </div>

            <div class="lix-guide__mobile-toc">
                <label class="lix-guide__mobile-label" for="lix_guide_mobile_toc">
                    <?php esc_html_e('Chuyển nhanh tới mục', 'laca'); ?>
                </label>
                <select class="lix-guide__mobile-select" id="lix_guide_mobile_toc" data-lix-guide-mobile-toc="1">
                    <?php foreach ($topics as $index => $topic) : ?>
                        <?php $anchor = (string) ($topic['anchor'] ?? ''); ?>
                        <option value="<?php echo esc_attr('#' . $anchor); ?>">
                            <?php echo esc_html((string) ($index + 1) . '. ' . (string) ($topic['short'] ?? $topic['title'] ?? '')); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="lix-guide__layout">
                <nav class="lix-guide__toc" aria-label="<?php esc_attr_e('Mục lục hướng dẫn cài đặt', 'laca'); ?>">
                    <?php foreach ($groups as $gkey => $glabel) : ?>
                        <?php if (empty($grouped[$gkey])) : ?>
                            <?php continue; ?>
                        <?php endif; ?>
                        <div class="lix-guide__toc-group"><?php echo esc_html($glabel); ?></div>
                        <ul class="lix-guide__toc-list">
                            <?php foreach ($grouped[$gkey] as $topic) : ?>
                                <?php $anchor = (string) ($topic['anchor'] ?? ''); ?>
                                <li>
                                    <a class="lix-guide__toc-link" href="<?php echo esc_attr('#' . $anchor); ?>" data-lix-toc-link="<?php echo esc_attr($anchor); ?>">
                                        <?php echo esc_html((string) ($topic['short'] ?? $topic['title'] ?? '')); ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endforeach; ?>
                </nav>

                <div class="lix-guide__articles">
                    <?php foreach ($topics as $index => $topic) : ?>
                        <?php
                        $anchor = (string) ($topic['anchor'] ?? '');
                        $title = (string) ($topic['title'] ?? '');
                        $action_url = (string) ($topic['action_url'] ?? '');
                        $action_label = (string) ($topic['action_label'] ?? '');
                        ?>
                        <article class="lix-guide__topic" id="<?php echo esc_attr($anchor); ?>" tabindex="-1">
                            <header class="lix-guide__topic-head">
                                <h3 class="lix-guide__topic-title">
                                    <?php echo esc_html((string) ($index + 1) . '. ' . $title); ?>
                                </h3>
                                <?php if ($action_url !== '' && $action_label !== '') : ?>
                                    <a class="lix-guide__btn lix-guide__btn--sm" href="<?php echo esc_url($action_url); ?>">
                                        <?php echo esc_html($action_label); ?> &rarr;
                                    </a>
                                <?php endif; ?>
                            </header>
                            <div class="lix-guide__topic-body">
                                <?php self::echoTopicContent($topic); ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * Render ngăn trượt hướng dẫn nhanh (Phương án B) ẩn sẵn trên trang cài đặt Lix (không dùng AJAX).
     */
    public static function renderDrawerHtml(): string
    {
        $topics = self::topics();
        $quick_anchors = ['start', 'bank-vietqr', 'warehouse-ghn-codes', 'ghn', 'vtp', 'dhl', 'ups'];
        $by_anchor = self::topicsByAnchor();

        ob_start();
        ?>
        <div class="lix-guide-backdrop" data-lix-guide-backdrop="1" hidden></div>
        <aside
            class="lix-guide-drawer"
            id="lix-guide-drawer"
            role="dialog"
            aria-modal="true"
            aria-labelledby="lix-guide-drawer-title"
            data-lix-guide-drawer="1"
            data-base-url="<?php echo esc_url(self::url()); ?>"
            hidden
        >
            <header class="lix-guide-drawer__head">
                <div class="lix-guide-drawer__head-main">
                    <span class="lix-guide-drawer__eyebrow"><?php esc_html_e('Hướng dẫn nhanh · Không rời trang cài đặt', 'laca'); ?></span>
                    <h2 class="lix-guide-drawer__title" id="lix-guide-drawer-title" data-lix-drawer-title="1">
                        <?php esc_html_e('Hướng dẫn cài đặt Lix', 'laca'); ?>
                    </h2>
                </div>
                <button
                    type="button"
                    class="lix-guide-drawer__close"
                    data-lix-guide-close="1"
                    aria-label="<?php esc_attr_e('Đóng hướng dẫn', 'laca'); ?>"
                >
                    <span aria-hidden="true">&times;</span>
                </button>
            </header>

            <div class="lix-guide-drawer__quick" aria-label="<?php esc_attr_e('Chuyển nhanh mục hướng dẫn', 'laca'); ?>">
                <?php foreach ($quick_anchors as $qanchor) : ?>
                    <?php if (!isset($by_anchor[$qanchor])) : ?>
                        <?php continue; ?>
                    <?php endif; ?>
                    <button
                        type="button"
                        class="lix-guide-drawer__chip"
                        data-lix-drawer-switch="<?php echo esc_attr($qanchor); ?>"
                        aria-pressed="false"
                    >
                        <?php echo esc_html((string) ($by_anchor[$qanchor]['short'] ?? '')); ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <div class="lix-guide-drawer__body" data-lix-drawer-body="1">
                <?php foreach ($topics as $topic) : ?>
                    <?php $anchor = (string) ($topic['anchor'] ?? ''); ?>
                    <section
                        class="lix-guide-drawer__topic"
                        data-lix-drawer-topic="<?php echo esc_attr($anchor); ?>"
                        data-topic-title="<?php echo esc_attr((string) ($topic['title'] ?? '')); ?>"
                        hidden
                    >
                        <?php self::echoTopicContent($topic); ?>
                    </section>
                <?php endforeach; ?>
            </div>

            <footer class="lix-guide-drawer__foot">
                <span class="lix-guide-drawer__hint"><?php esc_html_e('Nhấn Esc để đóng', 'laca'); ?></span>
                <a
                    class="lix-guide-drawer__full-link"
                    href="<?php echo esc_url(self::url()); ?>"
                    target="_blank"
                    rel="noopener noreferrer"
                    data-lix-drawer-full-link="1"
                >
                    <?php esc_html_e('Mở trang hướng dẫn đầy đủ', 'laca'); ?>
                    <span aria-hidden="true">&#8599;</span>
                </a>
            </footer>
        </aside>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * Render khung tra nhanh mã địa chỉ kho GHN (Tỉnh → Quận → Phường), chỉ hiện khi đã có GHN token.
     */
    public static function renderGhnLookupWidget(): string
    {
        if (ShopSettings::ghnToken() === '') {
            return '';
        }

        $nonce = wp_create_nonce(self::GHN_LOOKUP_NONCE);

        ob_start();
        ?>
        <div
            class="lix-ghn-lookup"
            data-lix-ghn-lookup="1"
            data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
            data-action="<?php echo esc_attr(self::GHN_LOOKUP_ACTION); ?>"
            data-nonce="<?php echo esc_attr($nonce); ?>"
            data-loading-text="<?php esc_attr_e('Đang tải danh sách từ GHN…', 'laca'); ?>"
            data-empty-text="<?php esc_attr_e('Không tải được dữ liệu từ GHN. Kiểm tra lại GHN API Token và chế độ Sandbox.', 'laca'); ?>"
            data-applied-text="<?php esc_attr_e('Đã điền mã vào các ô bên dưới — nhớ bấm Lưu thay đổi.', 'laca'); ?>"
            data-select-province="<?php esc_attr_e('— Chọn Tỉnh/Thành —', 'laca'); ?>"
            data-select-district="<?php esc_attr_e('— Chọn Quận/Huyện —', 'laca'); ?>"
            data-select-ward="<?php esc_attr_e('— Chọn Phường/Xã —', 'laca'); ?>"
        >
            <div class="lix-ghn-lookup__bar">
                <button
                    type="button"
                    class="lix-ghn-lookup__toggle"
                    data-lix-ghn-toggle="1"
                    aria-expanded="false"
                    aria-controls="lix-ghn-lookup-panel"
                >
                    <?php esc_html_e('Tra mã từ GHN', 'laca'); ?>
                </button>
                <span class="lix-ghn-lookup__note">
                    <?php esc_html_e('Chọn Tỉnh → Quận → Phường để tự điền 3 mã kho gửi bên dưới.', 'laca'); ?>
                </span>
            </div>
            <div class="lix-ghn-lookup__panel" id="lix-ghn-lookup-panel" data-lix-ghn-panel="1" hidden>
                <div class="lix-ghn-lookup__grid">
                    <div class="lix-ghn-lookup__field">
                        <label for="lix_ghn_lookup_province"><?php esc_html_e('Tỉnh/Thành (GHN)', 'laca'); ?></label>
                        <select id="lix_ghn_lookup_province" data-lix-ghn-select="province">
                            <option value=""><?php esc_html_e('— Chọn Tỉnh/Thành —', 'laca'); ?></option>
                        </select>
                    </div>
                    <div class="lix-ghn-lookup__field">
                        <label for="lix_ghn_lookup_district"><?php esc_html_e('Quận/Huyện (GHN)', 'laca'); ?></label>
                        <select id="lix_ghn_lookup_district" data-lix-ghn-select="district" disabled>
                            <option value=""><?php esc_html_e('— Chọn Quận/Huyện —', 'laca'); ?></option>
                        </select>
                    </div>
                    <div class="lix-ghn-lookup__field">
                        <label for="lix_ghn_lookup_ward"><?php esc_html_e('Phường/Xã (GHN)', 'laca'); ?></label>
                        <select id="lix_ghn_lookup_ward" data-lix-ghn-select="ward" disabled>
                            <option value=""><?php esc_html_e('— Chọn Phường/Xã —', 'laca'); ?></option>
                        </select>
                    </div>
                </div>
                <p class="lix-ghn-lookup__status" data-lix-ghn-status="1" aria-live="polite"></p>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * AJAX tra cứu danh sách Tỉnh/Quận/Phường từ `LixGhnAddress` (chỉ đọc, kiểm tra quyền + nonce).
     */
    public function ajaxGhnLookup(): void
    {
        $result = self::handleGhnLookupRequest();
        if (!empty($result['ok'])) {
            wp_send_json_success(['items' => $result['items']]);
        }

        wp_send_json_error(
            ['message' => (string) ($result['message'] ?? __('Không thể tra cứu dữ liệu GHN.', 'laca'))],
            (int) ($result['status'] ?? 400)
        );
    }

    /**
     * Xử lý lõi cho AJAX tra mã GHN (tách khỏi `wp_send_json_*` để kiểm thử tự động).
     *
     * @param array<string, mixed>|null $input
     * @return array{ok: bool, status: int, items?: array<int, array<string, mixed>>, message?: string}
     */
    public static function handleGhnLookupRequest(?array $input = null): array
    {
        if (!current_user_can('manage_woocommerce')) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => __('Bạn không có quyền thực hiện thao tác này.', 'laca'),
            ];
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Đã xác thực nonce ngay bên dưới bằng wp_verify_nonce.
        $src = is_array($input) ? $input : $_REQUEST;
        $nonce = isset($src['nonce']) ? sanitize_text_field(wp_unslash((string) $src['nonce'])) : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, self::GHN_LOOKUP_NONCE)) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => __('Phiên làm việc đã hết hạn. Vui lòng tải lại trang.', 'laca'),
            ];
        }

        if (ShopSettings::ghnToken() === '') {
            return [
                'ok'      => false,
                'status'  => 400,
                'message' => __('Chưa cấu hình GHN API Token.', 'laca'),
            ];
        }

        $level = isset($src['level']) ? sanitize_key(wp_unslash((string) $src['level'])) : '';
        $parent_id = isset($src['parent_id']) ? absint($src['parent_id']) : 0;

        if ($level === 'provinces') {
            return ['ok' => true, 'status' => 200, 'items' => GhnAddress::provinces()];
        }

        if ($level === 'districts') {
            return ['ok' => true, 'status' => 200, 'items' => GhnAddress::districts($parent_id)];
        }

        if ($level === 'wards') {
            return ['ok' => true, 'status' => 200, 'items' => GhnAddress::wards($parent_id)];
        }

        return [
            'ok'      => false,
            'status'  => 400,
            'message' => __('Cấp địa chỉ cần tra cứu không hợp lệ.', 'laca'),
        ];
    }

    /**
     * In nội dung chi tiết 1 chủ đề hướng dẫn (dùng chung cho trang đầy đủ và ngăn trượt).
     *
     * @param array<string, mixed> $topic
     */
    private static function echoTopicContent(array $topic): void
    {
        $prepare = is_array($topic['prepare'] ?? null) ? $topic['prepare'] : [];
        $steps = is_array($topic['steps'] ?? null) ? $topic['steps'] : [];
        $commands = is_array($topic['commands'] ?? null) ? $topic['commands'] : [];
        $check = is_array($topic['check'] ?? null) ? $topic['check'] : [];
        $pitfalls = is_array($topic['pitfalls'] ?? null) ? $topic['pitfalls'] : [];
        $links = is_array($topic['links'] ?? null) ? $topic['links'] : [];
        ?>
        <?php if (!empty($prepare)) : ?>
            <div class="lix-guide__block">
                <h4 class="lix-guide__block-title"><?php esc_html_e('Cần chuẩn bị', 'laca'); ?></h4>
                <ul class="lix-guide__list">
                    <?php foreach ($prepare as $line) : ?>
                        <li><?php echo esc_html((string) $line); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($steps)) : ?>
            <div class="lix-guide__block">
                <h4 class="lix-guide__block-title"><?php esc_html_e('Các bước thực hiện', 'laca'); ?></h4>
                <ol class="lix-guide__steps">
                    <?php foreach ($steps as $step) : ?>
                        <li><span><?php echo esc_html((string) $step); ?></span></li>
                    <?php endforeach; ?>
                </ol>
            </div>
        <?php endif; ?>

        <?php foreach ($commands as $cmd) : ?>
            <?php
            $caption = (string) ($cmd['caption'] ?? '');
            $code = (string) ($cmd['code'] ?? '');
            if ($code === '') {
                continue;
            }
            ?>
            <div class="lix-guide__block">
                <?php if ($caption !== '') : ?>
                    <p class="lix-guide__cmd-caption"><?php echo esc_html($caption); ?></p>
                <?php endif; ?>
                <pre class="lix-guide__pre"><code><?php echo esc_html($code); ?></code></pre>
            </div>
        <?php endforeach; ?>

        <?php if (!empty($check)) : ?>
            <div class="lix-guide__callout">
                <h4 class="lix-guide__callout-title"><?php esc_html_e('Kiểm tra lại', 'laca'); ?></h4>
                <ul class="lix-guide__callout-list">
                    <?php foreach ($check as $line) : ?>
                        <li><?php echo esc_html((string) $line); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($pitfalls)) : ?>
            <div class="lix-guide__callout lix-guide__callout--warn">
                <h4 class="lix-guide__callout-title"><?php esc_html_e('Lỗi hay gặp', 'laca'); ?></h4>
                <ul class="lix-guide__callout-list">
                    <?php foreach ($pitfalls as $line) : ?>
                        <li><?php echo esc_html((string) $line); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!empty($links)) : ?>
            <div class="lix-guide__ext-links">
                <?php foreach ($links as $lnk) : ?>
                    <?php
                    $l_url = (string) ($lnk['url'] ?? '');
                    $l_label = (string) ($lnk['label'] ?? '');
                    if ($l_url === '' || $l_label === '') {
                        continue;
                    }
                    ?>
                    <a
                        class="lix-guide__ext-link"
                        href="<?php echo esc_url($l_url); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <span><?php echo esc_html($l_label); ?></span>
                        <span aria-hidden="true">&#8599;</span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
    }
}
