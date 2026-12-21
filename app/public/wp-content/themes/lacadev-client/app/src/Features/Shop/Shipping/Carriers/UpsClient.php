<?php

/**
 * HTTP client & quản lý OAuth2 Client Credentials cho UPS REST API (`v2409`, đổi qua filter `lix_ups_api_version`).
 *
 * - Token OAuth2: `POST /security/v1/oauth/token` (Basic Auth + `x-merchant-id` + form `grant_type=client_credentials`),
 *   cache transient `lix_ups_token_{sb|lv}_{hash12}` gắn với Client ID/Secret/Shipper Number, TTL = `max(60, expires_in - 120)`.
 * - Mọi request API gắn `Authorization: Bearer <token>`, `transId` (duy nhất ≤ 32 ký tự), `transactionSrc: lixroastery`.
 * - Luồng checkout (`$fast = true`): giới hạn tổng ngân sách ≤ 6s (token ≤ 3s, rating phần còn lại) và KHÔNG retry 401 (chỉ xoá cache token).
 * - Luồng admin (`$fast = false`): HTTP 401 lần đầu → xoá cache token, lấy token mới và thử lại ĐÚNG 1 lần.
 * - Cầu dao `lix_ups_down_{sb|lv}` (5 phút) bật khi HTTP 0 hoặc ≥ 500 (cả endpoint token); 4xx nghiệp vụ KHÔNG bật cầu dao.
 * - Tuyệt đối KHÔNG ghi client_id, client_secret, access_token hay header Authorization vào log `lix-shop`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;
use wpdb;

if (!defined('ABSPATH')) {
    exit;
}

class UpsClient
{
    public const GROUP = 'lix-shop';
    public const DEFAULT_API_VERSION = 'v2409';

    private const CIRCUIT_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Hậu tố môi trường (`sb` cho CIE sandbox, `lv` cho production).
     */
    private static function envSuffix(): string
    {
        return ShopSettings::isUpsSandbox() ? 'sb' : 'lv';
    }

    /**
     * Key transient cầu dao theo môi trường sandbox/live.
     */
    public static function downTransientKey(): string
    {
        return Names::optionPrefix('ups_down_') . self::envSuffix();
    }

    /**
     * Key transient lưu OAuth2 access token gắn với môi trường + dấu vân tay thông tin xác thực
     * (Client ID, Shipper Number, hash Client Secret — không đưa secret thô vào key).
     */
    public static function tokenTransientKey(): string
    {
        $fingerprint = substr(
            md5(
                ShopSettings::upsClientId()
                . '|' . ShopSettings::upsShipperNumber()
                . '|' . md5(ShopSettings::upsClientSecret())
            ),
            0,
            12
        );

        return Names::optionPrefix('ups_token_') . self::envSuffix() . '_' . $fingerprint;
    }

    /**
     * Kiểm tra cầu dao báo giá UPS có đang mở hay không.
     */
    public static function isCircuitOpen(): bool
    {
        return (bool) get_transient(self::downTransientKey());
    }

    /**
     * Bật cầu dao 5 phút khi gặp lỗi kết nối, timeout hoặc HTTP ≥ 500.
     */
    public static function tripCircuit(): void
    {
        set_transient(self::downTransientKey(), 1, self::CIRCUIT_TTL);
    }

    /**
     * Xoá cờ cầu dao UPS.
     */
    public static function resetCircuit(): void
    {
        delete_transient(self::downTransientKey());
    }

    /**
     * Xoá cache OAuth2 token hiện tại của UPS.
     */
    public static function clearTokenCache(): void
    {
        delete_transient(self::tokenTransientKey());
    }

    /**
     * Xoá toàn bộ transient token UPS (`lix_ups_token_*`) khi admin lưu/đổi cấu hình xác thực UPS.
     */
    public static function clearAllTokenCaches(): void
    {
        self::clearTokenCache();

        global $wpdb;
        if (!isset($wpdb) || !($wpdb instanceof wpdb)) {
            return;
        }

        $prefix = '_transient_';
        $like = $wpdb->esc_like($prefix . Names::optionPrefix('ups_token_')) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Dọn toàn bộ transient token UPS cũ khi đổi thông tin xác thực.
        $option_names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            )
        );

        if (is_array($option_names)) {
            foreach ($option_names as $option_name) {
                if (is_string($option_name) && strpos($option_name, $prefix) === 0) {
                    delete_transient(substr($option_name, strlen($prefix)));
                }
            }
        }
    }

    /**
     * Phiên bản đường dẫn UPS Rating/Shipping/Void API (mặc định `v2409`, cho phép đổi qua filter `lix_ups_api_version`).
     * Chỉ chấp nhận định dạng `^v[0-9a-z]+$`; giá trị không hợp lệ rơi về mặc định.
     */
    public static function apiVersion(): string
    {
        $filtered = apply_filters('lix_ups_api_version', self::DEFAULT_API_VERSION);
        if (is_string($filtered) && preg_match('/^v[0-9a-z]+$/', $filtered) === 1) {
            return $filtered;
        }

        return self::DEFAULT_API_VERSION;
    }

    /**
     * Chuẩn hoá dữ liệu UPS có thể là object đơn (mảng kết hợp) hoặc danh sách (mảng tuần tự).
     *
     * @param mixed $value
     * @return array<int, mixed>
     */
    public static function asList($value): array
    {
        if (!is_array($value) || empty($value)) {
            return [];
        }

        if (array_keys($value) === range(0, count($value) - 1)) {
            return $value;
        }

        return [$value];
    }

    /**
     * Lấy OAuth2 access token của UPS (ưu tiên cache transient theo `expires_in`).
     *
     * @throws RuntimeException Khi thiếu thông tin xác thực hoặc gọi `/security/v1/oauth/token` thất bại.
     */
    public static function token(bool $force_refresh = false, int $timeout = 8): string
    {
        $cache_key = self::tokenTransientKey();
        if (!$force_refresh) {
            $cached = get_transient($cache_key);
            if (is_string($cached) && trim($cached) !== '') {
                return trim($cached);
            }
        }

        $client_id = ShopSettings::upsClientId();
        $client_secret = ShopSettings::upsClientSecret();
        if ($client_id === '' || $client_secret === '') {
            throw new RuntimeException(__('Chưa cấu hình thông tin xác thực UPS.', 'laca'));
        }

        $url = rtrim(ShopSettings::upsBaseUrl(), '/') . '/security/v1/oauth/token';
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret),
            'Content-Type'  => 'application/x-www-form-urlencoded',
            'Accept'        => 'application/json',
        ];

        $shipper_no = ShopSettings::upsShipperNumber();
        if ($shipper_no !== '') {
            $headers['x-merchant-id'] = $shipper_no;
        }

        $response = wp_remote_request($url, [
            'method'  => 'POST',
            'headers' => $headers,
            'body'    => 'grant_type=client_credentials',
            'timeout' => max(1, $timeout),
        ]);

        if (is_wp_error($response)) {
            self::tripCircuit();
            $err = sanitize_text_field($response->get_error_message());
            self::logError(sprintf('UPS OAuth token failed (HTTP 0): %s', $err));
            throw new RuntimeException(sprintf(
                /* translators: %s: nội dung lỗi xác thực OAuth UPS */
                __('Xác thực UPS thất bại: %s', 'laca'),
                $err
            ));
        }

        $http_code = (int) wp_remote_retrieve_response_code($response);
        if ($http_code === 0 || $http_code >= 500) {
            self::tripCircuit();
        }

        $raw_body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($raw_body, true);
        $access_token = is_array($decoded) && isset($decoded['access_token'])
            ? trim((string) $decoded['access_token'])
            : '';

        if ($http_code >= 200 && $http_code < 300 && $access_token !== '') {
            $expires_in = is_array($decoded) && isset($decoded['expires_in'])
                ? (int) $decoded['expires_in']
                : 3600;
            $ttl = max(60, $expires_in - 120);
            set_transient($cache_key, $access_token, $ttl);

            return $access_token;
        }

        $err = self::extractErrorMessage(
            is_array($decoded) ? $decoded : null,
            $http_code,
            ''
        );
        self::logError(sprintf('UPS OAuth token failed (HTTP %d): %s', $http_code, $err));

        throw new RuntimeException(sprintf(
            /* translators: %s: nội dung lỗi xác thực OAuth UPS */
            __('Xác thực UPS thất bại: %s', 'laca'),
            $err
        ));
    }

    /**
     * Gọi endpoint UPS REST API kèm Bearer token + `transId` + `transactionSrc`.
     *
     * - Khi `$fast = true` (báo giá checkout): tổng ngân sách thời gian ≤ 6s (token ≤ 3s, API phần còn lại
     *   đo bằng `microtime(true)`), gặp HTTP 401 chỉ xoá cache token rồi ném lỗi (KHÔNG retry trong checkout).
     * - Khi `$fast = false` (admin create/void/track/poll): HTTP 401 lần đầu tự xoá cache, lấy token mới và retry ĐÚNG 1 lần.
     *
     * @param string                    $method  GET|POST|DELETE
     * @param string                    $path    Đường dẫn tương đối sau host UPS (VD `api/rating/v2409/Shop`)
     * @param array<string, mixed>|null $body    Body JSON hoặc null
     * @param int                       $timeout Thời gian chờ (giây)
     * @param bool                      $retried Cờ nội bộ tránh lặp vô hạn khi 401
     * @param bool                      $fast    Chế độ giới hạn ngân sách nhanh cho báo giá checkout
     * @return array<string, mixed>
     * @throws RuntimeException
     */
    public static function request(
        string $method,
        string $path,
        ?array $body = null,
        int $timeout = 10,
        bool $retried = false,
        bool $fast = false
    ): array {
        $effective_timeout = $fast ? min(6, max(1, $timeout)) : max(1, $timeout);

        if ($fast) {
            $started_at = microtime(true);
            $cached_token = get_transient(self::tokenTransientKey());
            $token_was_cold = !(is_string($cached_token) && trim($cached_token) !== '');
            $token_timeout = min(3, $effective_timeout);
            $token = self::token(false, $token_timeout);

            $elapsed = microtime(true) - $started_at;
            $wall_left = $effective_timeout - $elapsed;
            if ($wall_left < 1.0) {
                throw new RuntimeException(__('Quá thời gian chờ báo giá UPS.', 'laca'));
            }

            $max_api_timeout = $token_was_cold
                ? max(1, $effective_timeout - $token_timeout)
                : $effective_timeout;
            $api_timeout = min($max_api_timeout, (int) floor($wall_left));
            if ($api_timeout < 1) {
                throw new RuntimeException(__('Quá thời gian chờ báo giá UPS.', 'laca'));
            }
        } else {
            $token = self::token(false, min($effective_timeout, 8));
            $api_timeout = $effective_timeout;
        }

        $http_method = strtoupper($method);
        $clean_path = ltrim($path, '/');
        $url = rtrim(ShopSettings::upsBaseUrl(), '/') . '/' . $clean_path;
        $trans_id = substr(str_replace('-', '', wp_generate_uuid4()), 0, 32);

        $headers = [
            'Authorization'  => 'Bearer ' . $token,
            'transId'        => $trans_id,
            'transactionSrc' => 'lixroastery',
            'Accept'         => 'application/json',
        ];

        $res = Http::request($http_method, $url, $headers, $body, $api_timeout);
        $http_code = (int) $res['code'];

        // HTTP 401: luồng checkout ($fast) chỉ xoá cache token và thoát nhanh; luồng admin retry đúng 1 lần.
        if ($http_code === 401) {
            if ($fast) {
                self::clearTokenCache();
                $err = self::extractErrorMessage($res['body'], $http_code, (string) $res['error']);
                self::logError(sprintf('UPS API error on %s %s (HTTP 401): %s', $http_method, $clean_path, $err));
                throw new RuntimeException($err);
            }

            if (!$retried) {
                self::clearTokenCache();
                self::token(true, min($effective_timeout, 8));

                return self::request($method, $path, $body, $timeout, true, false);
            }
        }

        if ($http_code === 0 || $http_code >= 500) {
            self::tripCircuit();
        }

        if ($res['ok'] && is_array($res['body'])) {
            return $res['body'];
        }

        $err = self::extractErrorMessage($res['body'], $http_code, (string) $res['error']);
        self::logError(sprintf('UPS API error on %s %s (HTTP %d): %s', $http_method, $clean_path, $http_code, $err));

        throw new RuntimeException($err);
    }

    /**
     * Rút trích thông điệp lỗi đã làm sạch từ phản hồi UPS (`response.errors[0].message`).
     *
     * @param array<string, mixed>|null $body
     */
    private static function extractErrorMessage(?array $body, int $http_code, string $fallback_error): string
    {
        if (is_array($body)) {
            $errors = self::asList($body['response']['errors'] ?? []);
            if (!empty($errors) && is_array($errors[0]) && !empty($errors[0]['message'])) {
                return sanitize_text_field((string) $errors[0]['message']);
            }
            if (!empty($body['error_description']) && is_string($body['error_description'])) {
                return sanitize_text_field($body['error_description']);
            }
            if (!empty($body['message']) && is_string($body['message'])) {
                return sanitize_text_field($body['message']);
            }
        }

        if ($fallback_error !== '') {
            return sanitize_text_field($fallback_error);
        }

        return sprintf(
            /* translators: %d: mã trạng thái HTTP từ UPS */
            __('Lỗi kết nối UPS (HTTP %d).', 'laca'),
            $http_code
        );
    }

    private static function logError(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => self::GROUP]);
        }
    }
}
