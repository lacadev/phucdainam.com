<?php

/**
 * HTTP client cho MyDHL API (DHL Express, OAS3 v2.9.x).
 *
 * - Xác thực HTTP Basic (`base64(apiKey:apiSecret)`), đính kèm header khuyến nghị
 *   `Message-Reference` (UUID v4) và `Message-Reference-Date` (RFC 7231).
 * - Cầu dao `lix_dhl_down_{sb|lv}` (5 phút) bật khi lỗi kết nối/timeout (HTTP 0) hoặc HTTP ≥ 500;
 *   lỗi nghiệp vụ (HTTP 4xx) KHÔNG bật cầu dao. `quote()` tôn trọng cầu dao, thao tác admin không bị chặn.
 * - Tuyệt đối KHÔNG ghi API key, API secret, header Authorization hoặc body chứa PII khách vào log `lix-shop`.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

class DhlClient
{
    public const GROUP = 'lix-shop';

    private const CIRCUIT_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Key transient cầu dao theo môi trường sandbox/live.
     */
    public static function downTransientKey(): string
    {
        return Names::optionPrefix('dhl_down_') . (ShopSettings::isDhlSandbox() ? 'sb' : 'lv');
    }

    /**
     * Kiểm tra cầu dao báo giá DHL Express có đang mở hay không.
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
     * Xoá cờ cầu dao DHL Express.
     */
    public static function resetCircuit(): void
    {
        delete_transient(self::downTransientKey());
    }

    /**
     * Gọi endpoint MyDHL API và trả mảng JSON kết quả khi HTTP 2xx.
     *
     * @param string                    $method  GET|POST
     * @param string                    $path    Đường dẫn tương đối sau `/mydhlapi/` (hoặc `/mydhlapi/test/`)
     * @param array<string, mixed>|null $body    Body JSON (POST) hoặc null (GET)
     * @param int                       $timeout Thời gian chờ (giây; báo giá 6s, admin 10–15s)
     * @return array<string, mixed>
     * @throws RuntimeException
     */
    public static function request(string $method, string $path, ?array $body = null, int $timeout = 10): array
    {
        $api_key = ShopSettings::dhlApiKey();
        $api_secret = ShopSettings::dhlApiSecret();
        if ($api_key === '' || $api_secret === '') {
            throw new RuntimeException(__('Chưa cấu hình thông tin xác thực DHL Express.', 'laca'));
        }

        $http_method = strtoupper($method);
        $clean_path = ltrim($path, '/');
        $url = ShopSettings::dhlBaseUrl() . $clean_path;

        $headers = [
            'Authorization'          => 'Basic ' . base64_encode($api_key . ':' . $api_secret),
            'Message-Reference'      => wp_generate_uuid4(),
            'Message-Reference-Date' => gmdate(DATE_RFC7231),
            'Accept'                 => 'application/json',
        ];

        $res = Http::request($http_method, $url, $headers, $body, $timeout);
        $http_code = (int) $res['code'];

        // Lỗi kết nối/timeout (0) hoặc lỗi máy chủ (≥ 500) → bật cầu dao 5 phút; 4xx nghiệp vụ KHÔNG bật cầu dao.
        if ($http_code === 0 || $http_code >= 500) {
            self::tripCircuit();
        }

        if ($res['ok'] && is_array($res['body'])) {
            return $res['body'];
        }

        $err = self::extractErrorMessage($res);
        self::logError(sprintf('DHL API error on %s %s (HTTP %d): %s', $http_method, $clean_path, $http_code, $err));

        throw new RuntimeException($err);
    }

    /**
     * Rút trích thông điệp lỗi đã làm sạch từ phản hồi MyDHL (`detail`, `title`, `additionalDetails`).
     *
     * @param array{ok: bool, code: int, body: array<string, mixed>|null, error: string} $res
     */
    private static function extractErrorMessage(array $res): string
    {
        $body = $res['body'];
        if (is_array($body)) {
            $detail = isset($body['detail']) && is_string($body['detail']) ? sanitize_text_field($body['detail']) : '';
            $title = isset($body['title']) && is_string($body['title']) ? sanitize_text_field($body['title']) : '';

            if ($detail !== '') {
                return $detail;
            }
            if ($title !== '') {
                return $title;
            }
            if (!empty($body['message']) && is_string($body['message'])) {
                return sanitize_text_field($body['message']);
            }
        }

        if ($res['error'] !== '') {
            return sanitize_text_field($res['error']);
        }

        return sprintf(
            /* translators: %d: mã trạng thái HTTP từ DHL Express */
            __('Lỗi kết nối DHL Express (HTTP %d).', 'laca'),
            (int) $res['code']
        );
    }

    private static function logError(string $message): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => self::GROUP]);
        }
    }
}
