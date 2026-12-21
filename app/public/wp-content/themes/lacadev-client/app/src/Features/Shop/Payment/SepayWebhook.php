<?php

/**
 * Webhook SePay tự động đối soát & xác nhận chuyển khoản ngân hàng (BACS).
 *
 * Đối chiếu tài liệu chính thức docs.sepay.vn:
 * - Endpoint: `POST /wp-json/lix/v1/webhook/sepay`
 * - Chứng thực: header `Authorization: Apikey <API_KEY>` (so bằng `hash_equals`).
 * - Payload JSON: `id, gateway, transactionDate, accountNumber, subAccount, code,
 *   content, transferType ("in"|"out"), description, transferAmount, accumulated, referenceCode`.
 * - Phản hồi thành công: HTTP 200 + `{"success": true}` trong < 30 giây.
 * - Idempotent + chống race condition qua `add_option('lix_sepay_txn_' . md5($id), time(), '', false)`
 *   kèm Action Scheduler recurring dọn rác > 60 ngày (giới hạn 500 dòng/lần).
 * - HPOS-safe: chỉ dùng `wc_get_order()`, `$order->get_meta()/update_meta_data()/save()`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Payment;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;
use Throwable;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

class SepayWebhook
{
    /** @deprecated Dùng Names::restNamespace(). */
    public const REST_NAMESPACE = Names::REST_NS_LEGACY;
    public const REST_ROUTE = '/webhook/sepay';

    /** @deprecated Dùng Names::asHook('sepay_cleanup'). */
    public const ACTION_CLEANUP = Names::AS_HOOKS['sepay_cleanup'];

    /** @deprecated Dùng Names::asGroup(). */
    public const GROUP = Names::AS_GROUP_LEGACY;

    /** @deprecated Dùng Names::orderMeta('bank_txns'). */
    public const META_TXNS = Names::ORDER_META['bank_txns'];

    /** @deprecated Dùng Names::orderMeta('paid_amount'). */
    public const META_PAID_AMOUNT = Names::ORDER_META['paid_amount'];

    /** @deprecated Dùng Names::optionPrefix('sepay_txn_'). */
    public const CLAIM_PREFIX = Names::OPTION_PREFIXES['sepay_txn_'];

    /** @deprecated Dùng Names::optionPrefix('sepay_lock_'). */
    public const LOCK_PREFIX = Names::OPTION_PREFIXES['sepay_lock_'];

    private const LOG_SOURCE = 'lix-shop';
    private const LOCK_TTL = 30;
    private const LOCK_MAX_RETRIES = 10;
    private const LOCK_RETRY_US = 300000;

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'registerRoute']);
        add_filter('laca_rest_public_routes', [$this, 'allowPublicRoute']);
        add_action('admin_init', [$this, 'scheduleCleanup'], 20);
        add_action(Names::asHook('sepay_cleanup'), [$this, 'handleCleanup']);
    }

    /**
     * Cho phép route webhook SePay đi qua cổng chặn REST khách của parent theme
     * (vẫn bắt buộc xác thực `Authorization: Apikey <key>` ở `authorize()`).
     *
     * @param string[] $routes
     * @return string[]
     */
    public function allowPublicRoute(array $routes): array
    {
        if (ShopSettings::isSepayEnabled()) {
            foreach (Names::restNamespaces() as $ns) {
                $routes[] = '/' . $ns . self::REST_ROUTE;
            }
        }

        return $routes;
    }

    /**
     * Đăng ký REST endpoint khi đã bật SePay trong cài đặt.
     */
    public function registerRoute(): void
    {
        if (!ShopSettings::isSepayEnabled()) {
            return;
        }

        foreach (Names::restNamespaces() as $ns) {
            register_rest_route(
                $ns,
                self::REST_ROUTE,
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'handleWebhook'],
                    'permission_callback' => [$this, 'authorize'],
                ]
            );
        }
    }

    /**
     * Lên lịch Action Scheduler dọn option claim giao dịch > 60 ngày (chỉ chạy ở admin_init khi SePay bật).
     */
    public function scheduleCleanup(): void
    {
        if (!function_exists('as_next_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
            return;
        }

        $cleanup_hook = Names::asHook('sepay_cleanup');
        $as_group = Names::asGroup();

        if (!ShopSettings::isSepayEnabled()) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions($cleanup_hook, [], $as_group);
            }
            return;
        }

        if (!as_next_scheduled_action($cleanup_hook, [], $as_group)) {
            as_schedule_recurring_action(time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $cleanup_hook, [], $as_group);
        }
    }

    /**
     * Xoá các option claim cũ hơn 60 ngày (tối đa 500 dòng/lần).
     */
    public function handleCleanup(): void
    {
        global $wpdb;

        $cutoff = time() - (60 * DAY_IN_SECONDS);
        $like = $wpdb->esc_like(Names::optionPrefix('sepay_txn_')) . '%';

        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 500",
                $like,
                $cutoff
            )
        );

        if (is_int($deleted) && $deleted > 0) {
            $this->logInfo(sprintf('SePay cleanup removed %d expired transaction claims.', $deleted));
        }
    }

    /**
     * Xác thực header `Authorization: Apikey <API_KEY>` bằng `hash_equals`.
     *
     * @param WP_REST_Request $request
     * @return bool|WP_Error
     */
    public function authorize(WP_REST_Request $request)
    {
        $expected = ShopSettings::sepayApiKey();
        if ($expected === '') {
            $this->logWarning('SePay webhook rejected: API key is not configured.');
            return new WP_Error(
                'lix_sepay_unauthorized',
                __('Chưa cấu hình SePay API Key.', 'laca'),
                ['status' => 401]
            );
        }

        $header = $this->extractAuthHeader($request);
        if (!preg_match('/^Apikey\s+(.+)$/', $header, $matches)) {
            $this->logWarning('SePay webhook rejected: missing or malformed Authorization header.');
            return new WP_Error(
                'lix_sepay_unauthorized',
                __('Xác thực webhook SePay không hợp lệ.', 'laca'),
                ['status' => 401]
            );
        }

        $given = trim($matches[1]);
        if ($given === '' || !hash_equals($expected, $given)) {
            $this->logWarning('SePay webhook rejected: invalid API key.');
            return new WP_Error(
                'lix_sepay_unauthorized',
                __('Xác thực webhook SePay không hợp lệ.', 'laca'),
                ['status' => 401]
            );
        }

        return true;
    }

    /**
     * Xử lý payload webhook từ SePay.
     */
    public function handleWebhook(WP_REST_Request $request): WP_REST_Response
    {
        $raw = $request->get_json_params();
        if (!is_array($raw)) {
            return new WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('Dữ liệu webhook không hợp lệ.', 'laca'),
                ],
                400
            );
        }

        $txn_id = '';
        if (isset($raw['id']) && (is_int($raw['id']) || is_float($raw['id']) || is_string($raw['id']))) {
            $txn_id = sanitize_text_field((string) $raw['id']);
        }
        if ($txn_id === '') {
            return new WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('Thiếu mã giao dịch SePay.', 'laca'),
                ],
                400
            );
        }

        $transfer_type = strtolower(sanitize_text_field((string) ($raw['transferType'] ?? '')));
        $transfer_amount = absint($raw['transferAmount'] ?? 0);
        $account_number = sanitize_text_field((string) ($raw['accountNumber'] ?? ''));
        $code = sanitize_text_field((string) ($raw['code'] ?? ''));
        $content = sanitize_text_field((string) ($raw['content'] ?? ''));
        $description = sanitize_text_field((string) ($raw['description'] ?? ''));
        $reference_code = sanitize_text_field((string) ($raw['referenceCode'] ?? ''));
        $gateway = sanitize_text_field((string) ($raw['gateway'] ?? ''));
        $transaction_date = sanitize_text_field((string) ($raw['transactionDate'] ?? ''));

        // Bỏ qua giao dịch tiền ra hoặc số tiền không dương.
        if ($transfer_type !== 'in' || $transfer_amount <= 0) {
            $this->logInfo(sprintf(
                'SePay webhook ignored txn=%s (transferType=%s, amount=%d).',
                $txn_id,
                $transfer_type,
                $transfer_amount
            ));
            return new WP_REST_Response(['success' => true], 200);
        }

        // Lọc theo số tài khoản đã cấu hình (so bằng chữ số thuần; nếu chưa cấu hình thì bỏ qua bước lọc).
        $configured_acc = (string) preg_replace('/[^0-9]/', '', (string) ShopSettings::get('bank_account_no', ''));
        $incoming_acc = (string) preg_replace('/[^0-9]/', '', $account_number);
        if ($configured_acc !== '' && $incoming_acc !== $configured_acc) {
            $this->logInfo(sprintf(
                'SePay webhook ignored txn=%s: account mismatch (incoming=%s, expected=%s).',
                $txn_id,
                self::maskAccount($incoming_acc),
                self::maskAccount($configured_acc)
            ));
            return new WP_REST_Response(['success' => true], 200);
        }

        // Idempotent + chống xử lý song song bằng atomic INSERT vào wp_options.
        $claim_key = self::claimOptionName($txn_id);
        if (!add_option($claim_key, time(), '', false)) {
            $this->logInfo(sprintf('SePay webhook duplicate txn=%s ignored.', $txn_id));
            return new WP_REST_Response(['success' => true], 200);
        }

        try {
            $prefix = self::normalizedPrefix();
            $order = $this->findMatchingOrder([$code, $content, $description], $prefix);

            if (!$order instanceof WC_Order) {
                $this->logWarning(sprintf(
                    'SePay webhook unmatched txn=%s amount=%d ref=%s gateway=%s.',
                    $txn_id,
                    $transfer_amount,
                    $reference_code,
                    $gateway
                ));

                $this->notifyAdminUnmatched($txn_id, $transfer_amount, $content !== '' ? $content : $description, $reference_code, $gateway, $transaction_date);
                return new WP_REST_Response(['success' => true], 200);
            }

            $order_id = $order->get_id();
            if (!$this->acquireOrderLock($order_id)) {
                delete_option($claim_key);
                $this->logWarning(sprintf(
                    'SePay webhook could not acquire order lock for order #%d (txn=%s); returning 503 for retry.',
                    $order_id,
                    $txn_id
                ));
                return new WP_REST_Response(['success' => false], 503);
            }

            try {
                // Xoá cache đơn (nếu có) và đọc lại đơn mới nhất SAU khi đã giữ lock (HPOS-safe).
                $this->clearOrderCache($order_id);
                $fresh_order = wc_get_order($order_id);
                if (!$fresh_order instanceof WC_Order) {
                    return new WP_REST_Response(['success' => true], 200);
                }

                $this->processMatchedOrder($fresh_order, [
                    'id'      => $txn_id,
                    'amount'  => $transfer_amount,
                    'ref'     => $reference_code,
                    'gateway' => $gateway,
                    'date'    => $transaction_date,
                ]);
            } finally {
                delete_option(self::lockOptionName($order_id));
            }
        } catch (Throwable $e) {
            // Nhả claim khi lỗi xử lý để SePay retry không bị nuốt thành trùng lặp.
            delete_option($claim_key);
            $this->logError(sprintf('SePay webhook error on txn=%s: %s', $txn_id, $e->getMessage()));
            return new WP_REST_Response(['success' => false], 500);
        }

        return new WP_REST_Response(['success' => true], 200);
    }

    /**
     * Trích xuất tất cả dãy chữ số ứng viên khớp mẫu tiền tố đơn hàng trong chuỗi.
     *
     * Ví dụ tiền tố `LIX`: khớp `"lix 123"`, `"LIX-123"`, `"abc LIX123xyz"` → `['123']`;
     * không khớp `"XLIX123"`; lấy đủ toàn bộ dãy số (`LIX123` không khớp sang `12`).
     *
     * @return string[]
     */
    public static function extractOrderCandidates(string $text, string $prefix = ''): array
    {
        if ($text === '') {
            return [];
        }

        $norm_prefix = $prefix !== '' ? self::sanitizePrefix($prefix) : self::normalizedPrefix();
        $pattern = '/(?<![A-Z0-9])' . preg_quote($norm_prefix, '/') . '\s*-?\s*(\d+)/i';

        if (!preg_match_all($pattern, $text, $matches) || empty($matches[1])) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * Tên option claim dùng cho idempotency theo mã giao dịch SePay.
     */
    public static function claimOptionName(string $txn_id): string
    {
        return Names::optionPrefix('sepay_txn_') . md5($txn_id);
    }

    /**
     * Tên option khoá xử lý tuần tự theo từng đơn hàng.
     */
    public static function lockOptionName(int $order_id): string
    {
        return Names::optionPrefix('sepay_lock_') . $order_id;
    }

    /**
     * Khoá theo đơn trước khi đọc/ghi `_lix_paid_amount` để tránh race condition
     * khi 2 giao dịch khác nhau của cùng 1 đơn đến song song.
     */
    private function acquireOrderLock(int $order_id): bool
    {
        $lock_key = self::lockOptionName($order_id);

        for ($attempt = 0; $attempt <= self::LOCK_MAX_RETRIES; $attempt++) {
            if (add_option($lock_key, time(), '', false)) {
                return true;
            }

            wp_cache_delete($lock_key, 'options');
            $locked_at = (int) get_option($lock_key, 0);
            if ($locked_at > 0 && (time() - $locked_at) > self::LOCK_TTL) {
                delete_option($lock_key);
                if (add_option($lock_key, time(), '', false)) {
                    return true;
                }
            }

            if ($attempt < self::LOCK_MAX_RETRIES) {
                usleep(self::LOCK_RETRY_US);
            }
        }

        return false;
    }

    /**
     * Xoá cache đơn hàng trong HPOS OrderCache (nếu khả dụng) trước khi đọc lại từ DB.
     */
    private function clearOrderCache(int $order_id): void
    {
        if (function_exists('wc_get_container') && class_exists(\Automattic\WooCommerce\Caches\OrderCache::class)) {
            try {
                wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
            } catch (Throwable $e) {
                // Không chặn xử lý nếu container cache không khả dụng.
            }
        }
    }

    /**
     * Tìm đơn hàng BACS hợp lệ khớp chính xác mã tham chiếu `LixBankTransfer::reference()`.
     *
     * @param string[] $fields
     */
    private function findMatchingOrder(array $fields, string $prefix): ?WC_Order
    {
        $checked = [];

        foreach ($fields as $field) {
            foreach (self::extractOrderCandidates($field, $prefix) as $digits) {
                $candidate_id = (int) $digits;
                if ($candidate_id <= 0 || isset($checked[$digits])) {
                    continue;
                }
                $checked[$digits] = true;

                $order = wc_get_order($candidate_id);
                if (!$order instanceof WC_Order) {
                    continue;
                }

                if ($order->get_payment_method() !== 'bacs') {
                    continue;
                }

                $expected_ref = strtoupper($prefix . $digits);
                if (BankTransfer::reference($order) === $expected_ref) {
                    return $order;
                }
            }
        }

        return null;
    }

    /**
     * Ghi nhận giao dịch vào meta đơn hàng và xử lý theo trạng thái hiện tại.
     *
     * @param WC_Order                                                              $order
     * @param array{id: string, amount: int, ref: string, gateway: string, date: string} $txn
     */
    private function processMatchedOrder(WC_Order $order, array $txn): void
    {
        $txns_key = Names::orderMeta('bank_txns');
        $paid_key = Names::orderMeta('paid_amount');

        $prev_txns = $order->get_meta($txns_key);
        if (!is_array($prev_txns)) {
            $prev_txns = [];
        }
        $prev_paid = (int) $order->get_meta($paid_key);

        $txns = $prev_txns;
        $txns[] = $txn;

        $paid_amount = $prev_paid + $txn['amount'];
        $order->update_meta_data($txns_key, $txns);
        $order->update_meta_data($paid_key, $paid_amount);
        $order->save();

        $order_id = $order->get_id();
        $order_number = $order->get_order_number();
        $order_total = (int) round((float) $order->get_total());
        $currency = (string) $order->get_currency();
        $status = $order->get_status();

        $fmt_received = self::formatAmount($txn['amount'], $currency);
        $fmt_paid = self::formatAmount($paid_amount, $currency);
        $fmt_total = self::formatAmount($order_total, $currency);
        $gateway_label = $txn['gateway'] !== '' ? $txn['gateway'] : 'SePay';
        $txn_ref = $txn['ref'] !== '' ? $txn['ref'] : $txn['id'];

        // Trạng thái chờ thanh toán: pending / on-hold / failed.
        if (in_array($status, ['pending', 'on-hold', 'failed'], true)) {
            if ($paid_amount >= $order_total) {
                $completed = $order->payment_complete($txn_ref);
                if (!$completed) {
                    // WC_Order::payment_complete() tự bắt Exception và trả false — hoàn lại meta trước khi ném lỗi để nhả claim.
                    $order->update_meta_data($txns_key, $prev_txns);
                    $order->update_meta_data($paid_key, $prev_paid);
                    $order->save();
                    throw new RuntimeException(sprintf('payment_complete() failed for order #%d.', $order_id));
                }
                $order->add_order_note(sprintf(
                    /* translators: 1: số tiền nhận, 2: tên ngân hàng, 3: mã giao dịch */
                    __('Đã nhận chuyển khoản %1$s qua SePay (%2$s, mã GD %3$s).', 'laca'),
                    $fmt_received,
                    $gateway_label,
                    $txn_ref
                ));

                $this->logInfo(sprintf(
                    'SePay payment complete for order #%d (paid=%d, total=%d, txn=%s).',
                    $order_id,
                    $paid_amount,
                    $order_total,
                    $txn['id']
                ));

                if ($paid_amount > $order_total) {
                    $excess = $paid_amount - $order_total;
                    $fmt_excess = self::formatAmount($excess, $currency);
                    $order->add_order_note(sprintf(
                        /* translators: %s: số tiền khách chuyển dư */
                        __('Khách chuyển dư %s.', 'laca'),
                        $fmt_excess
                    ));

                    $this->notifyAdminInSiteLocale(
                        static function () use ($order_number): string {
                            return sprintf(
                                /* translators: %s: số đơn hàng */
                                __('Đơn #%s: khách chuyển dư qua SePay', 'laca'),
                                $order_number
                            );
                        },
                        static function () use ($order_number, $fmt_paid, $fmt_total, $fmt_excess, $gateway_label, $txn_ref): string {
                            return sprintf(
                                /* translators: 1: số đơn, 2: tổng đã nhận, 3: tổng đơn, 4: số tiền dư, 5: ngân hàng, 6: mã giao dịch */
                                __('Đơn #%1$s đã nhận tổng %2$s / %3$s (khách chuyển dư %4$s) qua %5$s, mã GD %6$s.', 'laca'),
                                $order_number,
                                $fmt_paid,
                                $fmt_total,
                                $fmt_excess,
                                $gateway_label,
                                $txn_ref
                            );
                        },
                        $order
                    );
                }

                return;
            }

            // Thanh toán thiếu — giữ nguyên trạng thái on-hold.
            $missing = $order_total - $paid_amount;
            $fmt_missing = self::formatAmount($missing, $currency);
            $order->add_order_note(sprintf(
                /* translators: 1: số tiền đã nhận, 2: tổng đơn, 3: số tiền còn thiếu */
                __('Đã nhận %1$s / %2$s — còn thiếu %3$s.', 'laca'),
                $fmt_paid,
                $fmt_total,
                $fmt_missing
            ));

            $this->logWarning(sprintf(
                'SePay underpayment for order #%d (paid=%d, total=%d, missing=%d, txn=%s).',
                $order_id,
                $paid_amount,
                $order_total,
                $missing,
                $txn['id']
            ));

            $this->notifyAdminInSiteLocale(
                static function () use ($order_number): string {
                    return sprintf(
                        /* translators: %s: số đơn hàng */
                        __('Đơn #%s: thanh toán thiếu qua SePay', 'laca'),
                        $order_number
                    );
                },
                static function () use ($order_number, $fmt_paid, $fmt_total, $fmt_missing, $gateway_label, $txn_ref): string {
                    return sprintf(
                        /* translators: 1: số đơn, 2: tổng đã nhận, 3: tổng đơn, 4: còn thiếu, 5: ngân hàng, 6: mã GD */
                        __('Đơn #%1$s mới nhận %2$s / %3$s (còn thiếu %4$s) qua %5$s, mã GD %6$s. Đơn đang giữ trạng thái Tạm giữ.', 'laca'),
                        $order_number,
                        $fmt_paid,
                        $fmt_total,
                        $fmt_missing,
                        $gateway_label,
                        $txn_ref
                    );
                },
                $order
            );

            return;
        }

        // Đơn đã huỷ hoặc đã hoàn tiền: KHÔNG tự mở lại.
        if (in_array($status, ['cancelled', 'refunded'], true)) {
            $note = __('Đơn đã huỷ nhưng vừa nhận tiền — kiểm tra tồn kho rồi chuyển đơn sang Đang xử lý hoặc hoàn tiền cho khách.', 'laca');
            $order->add_order_note($note . ' (' . $fmt_received . ', ' . $gateway_label . ', ' . $txn_ref . ')');

            $this->logWarning(sprintf(
                'SePay received %d for %s order #%d (txn=%s); not reopened.',
                $txn['amount'],
                $status,
                $order_id,
                $txn['id']
            ));

            $this->notifyAdminInSiteLocale(
                static function () use ($order_number): string {
                    return sprintf(
                        /* translators: %s: số đơn hàng */
                        __('Đơn #%s đã huỷ nhưng vừa nhận chuyển khoản', 'laca'),
                        $order_number
                    );
                },
                static function () use ($order_number, $fmt_received, $gateway_label, $txn_ref): string {
                    return sprintf(
                        /* translators: 1: số đơn, 2: số tiền, 3: ngân hàng, 4: mã GD */
                        __('Đơn #%1$s đã huỷ nhưng vừa nhận %2$s qua %3$s (mã GD %4$s) — kiểm tra tồn kho rồi chuyển đơn sang Đang xử lý hoặc hoàn tiền cho khách.', 'laca'),
                        $order_number,
                        $fmt_received,
                        $gateway_label,
                        $txn_ref
                    );
                },
                $order
            );

            return;
        }

        // Đơn đã thanh toán (processing / lix-packing / lix-shipped / completed / is_paid).
        $note = __('Nhận thêm tiền cho đơn đã thanh toán (có thể chuyển trùng).', 'laca');
        $order->add_order_note($note . ' (' . $fmt_received . ', ' . $gateway_label . ', ' . $txn_ref . ')');

        $this->logWarning(sprintf(
            'SePay received extra %d for already-paid order #%d (status=%s, txn=%s).',
            $txn['amount'],
            $order_id,
            $status,
            $txn['id']
        ));

        $this->notifyAdminInSiteLocale(
            static function () use ($order_number): string {
                return sprintf(
                    /* translators: %s: số đơn hàng */
                    __('Đơn #%s đã thanh toán nhưng nhận thêm chuyển khoản', 'laca'),
                    $order_number
                );
            },
            static function () use ($order_number, $fmt_received, $gateway_label, $txn_ref): string {
                return sprintf(
                    /* translators: 1: số đơn, 2: số tiền, 3: ngân hàng, 4: mã GD */
                    __('Đơn #%1$s đã thanh toán nhưng vừa nhận thêm %2$s qua %3$s (mã GD %4$s) — có thể khách chuyển trùng.', 'laca'),
                    $order_number,
                    $fmt_received,
                    $gateway_label,
                    $txn_ref
                );
            },
            $order
        );
    }

    /**
     * Thông báo admin khi giao dịch SePay không khớp đơn hàng nào.
     */
    private function notifyAdminUnmatched(
        string $txn_id,
        int $amount,
        string $content,
        string $ref,
        string $gateway,
        string $date
    ): void {
        $fmt_amount = self::formatAmount($amount, get_woocommerce_currency());
        $gateway_label = $gateway !== '' ? $gateway : 'SePay';
        $txn_ref = $ref !== '' ? $ref : $txn_id;

        $this->notifyAdminInSiteLocale(
            static function (): string {
                return __('Giao dịch chưa khớp đơn hàng (SePay)', 'laca');
            },
            static function () use ($fmt_amount, $content, $txn_ref, $gateway_label, $date): string {
                return sprintf(
                    /* translators: 1: số tiền, 2: nội dung CK, 3: mã tham chiếu, 4: ngân hàng, 5: ngày GD */
                    __("Nhận được giao dịch SePay chưa khớp đơn hàng nào:\n- Số tiền: %1\$s\n- Nội dung: %2\$s\n- Mã tham chiếu: %3\$s\n- Ngân hàng: %4\$s\n- Thời gian: %5\$s", 'laca'),
                    $fmt_amount,
                    $content,
                    $txn_ref,
                    $gateway_label,
                    $date
                );
            },
            null
        );
    }

    /**
     * Chuyển sang locale site để dịch tiêu đề/nội dung rồi gửi email thông báo admin.
     *
     * @param callable(): string $subject_fn
     * @param callable(): string $body_fn
     */
    private function notifyAdminInSiteLocale(callable $subject_fn, callable $body_fn, ?WC_Order $order): void
    {
        $site_locale = get_locale();
        $switched = $site_locale !== '' && $site_locale !== determine_locale() && switch_to_locale($site_locale);

        try {
            $subject = $subject_fn();
            $body = $body_fn();
            $this->notifyAdmin($subject, $body, $order);
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * Gửi email thông báo cho người nhận "New order" của WooCommerce (fallback admin_email).
     */
    public function notifyAdmin(string $subject, string $body, ?WC_Order $order = null): void
    {
        $recipient = '';
        $mailer = function_exists('WC') ? WC()->mailer() : null;
        if ($mailer && isset($mailer->emails['WC_Email_New_Order']) && method_exists($mailer->emails['WC_Email_New_Order'], 'get_recipient')) {
            $recipient = trim((string) $mailer->emails['WC_Email_New_Order']->get_recipient());
        }

        if ($recipient === '') {
            $recipient = (string) get_option('admin_email');
        }

        if ($recipient === '') {
            return;
        }

        if ($order instanceof WC_Order) {
            $body .= "\n\n" . sprintf(
                /* translators: %s: liên kết quản trị đơn hàng */
                __('Xem đơn hàng: %s', 'laca'),
                esc_url_raw($order->get_edit_order_url())
            );
        }

        wp_mail($recipient, $subject, $body);
    }

    /**
     * Đọc header Authorization từ WP_REST_Request hoặc biến $_SERVER dự phòng.
     */
    private function extractAuthHeader(WP_REST_Request $request): string
    {
        $header = trim((string) $request->get_header('authorization'));
        if ($header !== '') {
            return $header;
        }

        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            return trim(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_AUTHORIZATION'])));
        }

        if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            return trim(sanitize_text_field(wp_unslash((string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'])));
        }

        return '';
    }

    /**
     * Tiền tố mã nội dung chuyển khoản chuẩn hoá `[A-Z0-9]`.
     */
    private static function normalizedPrefix(): string
    {
        return self::sanitizePrefix((string) ShopSettings::get('order_code_prefix', Names::defaultOrderPrefix()));
    }

    private static function sanitizePrefix(string $raw_prefix): string
    {
        $prefix = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($raw_prefix));

        return $prefix !== '' ? $prefix : Names::defaultOrderPrefix();
    }

    /**
     * Định dạng số tiền thuần văn bản cho ghi chú đơn hàng và email.
     */
    private static function formatAmount(int $amount, string $currency): string
    {
        return html_entity_decode(
            wp_strip_all_tags(wc_price($amount, ['currency' => $currency])),
            ENT_QUOTES,
            'UTF-8'
        );
    }

    /**
     * Che số tài khoản trong log, chỉ giữ 4 chữ số cuối.
     */
    private static function maskAccount(string $account_digits): string
    {
        if ($account_digits === '') {
            return '';
        }

        return '••••' . substr($account_digits, -4);
    }

    private function logInfo(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info($message, ['source' => self::LOG_SOURCE]);
        }
    }

    private function logWarning(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning($message, ['source' => self::LOG_SOURCE]);
        }
    }

    private function logError(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => self::LOG_SOURCE]);
        }
    }
}
