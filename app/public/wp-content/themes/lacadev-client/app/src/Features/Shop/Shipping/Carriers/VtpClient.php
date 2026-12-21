<?php

/**
 * HTTP client & quản lý phiên đăng nhập Viettel Post Partner API v2.
 *
 * - Ưu tiên token dài hạn (`LIX_VTP_TOKEN` / `lix_vtp_token`).
 * - Khi dùng username/password: gọi `POST user/Login` lấy token và cache transient 12 giờ
 *   (key `lix_vtp_token_` + md5(baseUrl + username)).
 * - Tự động xoá cache, đăng nhập lại và thử lại ĐÚNG 1 lần khi response báo token hết hạn/không hợp lệ
 *   (chỉ áp dụng khi đăng nhập bằng username/password).
 * - Tuyệt đối KHÔNG ghi token hay mật khẩu vào log `lix-shop`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;
use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

class VtpClient
{
    public const GROUP = 'lix-shop';

    private const TOKEN_TTL = 12 * HOUR_IN_SECONDS;
    private const INVENTORY_TTL = DAY_IN_SECONDS;
    private const CIRCUIT_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Key transient cầu dao theo môi trường sandbox/live.
     */
    public static function downTransientKey(): string
    {
        return Names::optionPrefix('vtp_down_') . (ShopSettings::isVtpSandbox() ? 'sb' : 'lv');
    }

    /**
     * Kiểm tra cầu dao báo giá Viettel Post có đang mở (API vừa lỗi mạng/timeout/HTTP ≥ 500) không.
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
     * Xoá cờ cầu dao Viettel Post.
     */
    public static function resetCircuit(): void
    {
        delete_transient(self::downTransientKey());
    }

    /**
     * Lấy token xác thực Viettel Post (token cố định hoặc token từ `user/Login` có cache).
     *
     * @throws RuntimeException Khi chưa cấu hình xác thực hoặc đăng nhập thất bại.
     */
    public static function token(bool $force_refresh = false, int $timeout = 8): string
    {
        $static_token = ShopSettings::vtpToken();
        if ($static_token !== '') {
            return $static_token;
        }

        $username = ShopSettings::vtpUsername();
        $password = ShopSettings::vtpPassword();
        if ($username === '' || $password === '') {
            throw new RuntimeException(__('Chưa cấu hình thông tin xác thực Viettel Post.', 'laca'));
        }

        $cache_key = self::tokenCacheKey($username);
        if (!$force_refresh) {
            $cached = get_transient($cache_key);
            if (is_string($cached) && trim($cached) !== '') {
                return trim($cached);
            }
        }

        $url = ShopSettings::vtpBaseUrl() . 'user/Login';
        $res = Http::request(
            'POST',
            $url,
            [],
            [
                'USERNAME' => $username,
                'PASSWORD' => $password,
            ],
            $timeout
        );

        $http_code = (int) $res['code'];
        if ($http_code === 0 || $http_code >= 500) {
            self::tripCircuit();
        }

        $body = $res['body'];
        $token = is_array($body) && isset($body['data']['token'])
            ? trim((string) $body['data']['token'])
            : '';

        $ok = $res['ok']
            && is_array($body)
            && (int) ($body['status'] ?? 0) === 200
            && empty($body['error'])
            && $token !== '';

        if (!$ok) {
            $msg = is_array($body) && !empty($body['message'])
                ? sanitize_text_field((string) $body['message'])
                : ($res['error'] !== '' ? $res['error'] : __('Đăng nhập Viettel Post thất bại.', 'laca'));

            self::logError(sprintf('Viettel Post login failed (HTTP %d): %s', (int) $res['code'], $msg));
            throw new RuntimeException(sprintf(
                /* translators: %s: nội dung lỗi đăng nhập Viettel Post */
                __('Đăng nhập Viettel Post thất bại: %s', 'laca'),
                $msg
            ));
        }

        set_transient($cache_key, $token, self::TOKEN_TTL);

        return $token;
    }

    /**
     * Xoá cache token đăng nhập hiện tại của Viettel Post.
     */
    public static function clearTokenCache(): void
    {
        $username = ShopSettings::vtpUsername();
        if ($username !== '') {
            delete_transient(self::tokenCacheKey($username));
        }
    }

    /**
     * Key transient lưu token đăng nhập (dùng cho test/dọn cache).
     */
    public static function tokenCacheKey(string $username): string
    {
        return Names::optionPrefix('vtp_token_') . md5(ShopSettings::vtpBaseUrl() . '|' . $username);
    }

    /**
     * Gọi API Viettel Post kèm header `Token`; tự động refresh token và retry ĐÚNG 1 lần khi dùng user/pass.
     *
     * @param string                    $method  GET|POST
     * @param string                    $path    Đường dẫn tương đối sau `/v2/`
     * @param array<string, mixed>|null $body    Body JSON (POST) hoặc null (GET)
     * @param int                       $timeout Thời gian chờ (giây)
     * @return array<string, mixed>              Mảng body đã chuẩn hoá `{status, error, message, data}`
     * @throws RuntimeException
     */
    public static function request(
        string $method,
        string $path,
        ?array $body = null,
        int $timeout = 8,
        ?int $auth_timeout = null
    ): array {
        $can_retry_login = ShopSettings::vtpToken() === '';
        $login_timeout = $auth_timeout ?? $timeout;
        $token = self::token(false, $login_timeout);

        $attempt = self::executeOnce($method, $path, $body, $timeout, $token);
        if ($attempt['ok']) {
            return $attempt['parsed'];
        }

        if ($attempt['token_invalid'] && $can_retry_login) {
            self::clearTokenCache();
            $fresh_token = self::token(true, $login_timeout);
            $attempt = self::executeOnce($method, $path, $body, $timeout, $fresh_token);
            if ($attempt['ok']) {
                return $attempt['parsed'];
            }
        }

        $err = $attempt['error'] !== '' ? $attempt['error'] : __('Lỗi kết nối Viettel Post.', 'laca');
        self::logError(sprintf('Viettel Post API error on %s %s: %s', strtoupper($method), $path, $err));
        throw new RuntimeException($err);
    }

    /**
     * Lấy danh sách kho gửi Viettel Post từ `GET user/listInventory` (cache transient 1 ngày).
     *
     * @return array<int, array<string, mixed>>
     * @throws RuntimeException
     */
    public static function listInventories(int $timeout = 8): array
    {
        $cache_key = self::inventoryCacheKey();
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $res = self::request('GET', 'user/listInventory', null, $timeout);
        $raw_list = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];

        $normalized = [];
        foreach ($raw_list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $gid = absint($row['GROUPADDRESS_ID'] ?? ($row['groupaddressId'] ?? 0));
            if ($gid <= 0) {
                continue;
            }
            $normalized[] = [
                'GROUPADDRESS_ID' => $gid,
                'CUS_ID'          => absint($row['CUS_ID'] ?? ($row['cusId'] ?? 0)),
                'NAME'            => sanitize_text_field((string) ($row['NAME'] ?? ($row['name'] ?? ''))),
                'PHONE'           => sanitize_text_field((string) ($row['PHONE'] ?? ($row['phone'] ?? ''))),
                'ADDRESS'         => sanitize_text_field((string) ($row['ADDRESS'] ?? ($row['address'] ?? ''))),
                'PROVINCE_ID'     => absint($row['PROVINCE_ID'] ?? ($row['provinceId'] ?? 0)),
                'DISTRICT_ID'     => absint($row['DISTRICT_ID'] ?? ($row['districtId'] ?? 0)),
                'WARDS_ID'        => absint($row['WARDS_ID'] ?? ($row['wardsId'] ?? 0)),
            ];
        }

        if (!empty($normalized)) {
            set_transient($cache_key, $normalized, self::INVENTORY_TTL);
        }

        return $normalized;
    }

    /**
     * Lấy thông tin kho gửi khớp `LixShopSettings::vtpInventoryId()`.
     *
     * @return array<string, mixed>|null
     */
    public static function inventory(int $timeout = 8): ?array
    {
        $target_id = ShopSettings::vtpInventoryId();
        if ($target_id <= 0) {
            return null;
        }

        try {
            foreach (self::listInventories($timeout) as $inv) {
                if ((int) ($inv['GROUPADDRESS_ID'] ?? 0) === $target_id) {
                    return $inv;
                }
            }
        } catch (Throwable $e) {
            self::logError('Viettel Post inventory lookup failed: ' . $e->getMessage());
        }

        return null;
    }

    public static function inventoryCacheKey(): string
    {
        $auth_id = ShopSettings::vtpToken() !== ''
            ? 'tok_' . md5(ShopSettings::vtpToken())
            : 'usr_' . md5(ShopSettings::vtpUsername());

        return Names::optionPrefix('vtp_inv_') . md5(ShopSettings::vtpBaseUrl() . '|' . $auth_id);
    }

    /**
     * Thực thi 1 lần gọi HTTP tới Viettel Post và phân loại lỗi token hết hạn.
     *
     * @param array<string, mixed>|null $body
     * @return array{ok: bool, token_invalid: bool, parsed: array<string, mixed>, error: string}
     */
    private static function executeOnce(string $method, string $path, ?array $body, int $timeout, string $token): array
    {
        $url = ShopSettings::vtpBaseUrl() . ltrim($path, '/');
        $res = Http::request(
            strtoupper($method),
            $url,
            ['Token' => $token],
            $body,
            $timeout
        );

        $raw_body = $res['body'];
        $http_code = (int) $res['code'];

        // Lỗi mạng/timeout (code 0) hoặc lỗi máy chủ (HTTP ≥ 500) → bật cầu dao 5 phút.
        // Lỗi nghiệp vụ (HTTP 200 kèm error=true, 4xx…) KHÔNG bật cầu dao.
        if ($http_code === 0 || $http_code >= 500) {
            self::tripCircuit();
        }

        // Một số endpoint VTP (vd getPriceAll) trả thẳng mảng JSON gốc.
        if ($res['ok'] && is_array($raw_body) && (empty($raw_body) || array_keys($raw_body) === range(0, count($raw_body) - 1))) {
            return [
                'ok'            => true,
                'token_invalid' => false,
                'parsed'        => [
                    'status'  => 200,
                    'error'   => false,
                    'message' => '',
                    'data'    => $raw_body,
                ],
                'error'         => '',
            ];
        }

        $body_status = is_array($raw_body) ? (int) ($raw_body['status'] ?? 0) : 0;
        $body_error = is_array($raw_body) ? !empty($raw_body['error']) : true;
        $body_message = is_array($raw_body) && isset($raw_body['message']) && is_string($raw_body['message'])
            ? sanitize_text_field($raw_body['message'])
            : '';

        $token_invalid = $http_code === 401
            || $body_status === 401
            || $body_status === 202
            || ($body_error && $body_message !== '' && preg_match('/token|expired|unauthoriz|hết hạn/i', $body_message) === 1);

        if ($res['ok'] && is_array($raw_body) && $body_status === 200 && !$body_error) {
            return [
                'ok'            => true,
                'token_invalid' => false,
                'parsed'        => [
                    'status'  => 200,
                    'error'   => false,
                    'message' => $body_message,
                    'data'    => $raw_body['data'] ?? null,
                ],
                'error'         => '',
            ];
        }

        $err = $body_message !== ''
            ? $body_message
            : ($res['error'] !== '' ? $res['error'] : __('Phản hồi Viettel Post không hợp lệ.', 'laca'));

        return [
            'ok'            => false,
            'token_invalid' => $token_invalid,
            'parsed'        => [],
            'error'         => $err,
        ];
    }

    private static function logError(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => self::GROUP]);
        }
    }
}
