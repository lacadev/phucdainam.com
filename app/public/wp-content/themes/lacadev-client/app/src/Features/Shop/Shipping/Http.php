<?php

/**
 * Wrapper HTTP dùng chung cho các cuộc gọi API bên ngoài (GHN, VTP, DHL, UPS…).
 *
 * Dùng `wp_remote_request` (tương thích filter `pre_http_request` để test offline).
 * Tuyệt đối không ghi log header / token / secret.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping;

if (!defined('ABSPATH')) {
    exit;
}

class Http
{
    /**
     * Gửi HTTP request JSON và trả kết quả chuẩn hoá.
     *
     * @param string                    $method  HTTP method (GET, POST, PUT, DELETE).
     * @param string                    $url     URL đích.
     * @param array<string, string>     $headers Header bổ sung (không log ra file).
     * @param array<string, mixed>|null $json    Payload JSON (nếu có).
     * @param int                       $timeout Thời gian chờ tính bằng giây (mặc định 8s, báo giá checkout 5s).
     * @return array{ok: bool, code: int, body: array<string, mixed>|null, error: string}
     */
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        ?array $json = null,
        int $timeout = 8
    ): array {
        $req_headers = array_merge(
            ['Content-Type' => 'application/json'],
            $headers
        );

        $args = [
            'method'  => strtoupper($method),
            'headers' => $req_headers,
            'timeout' => max(1, $timeout),
        ];

        if ($json !== null) {
            $encoded = wp_json_encode($json);
            if ($encoded === false) {
                return [
                    'ok'    => false,
                    'code'  => 0,
                    'body'  => null,
                    'error' => __('Không thể mã hoá dữ liệu JSON gửi đi.', 'laca'),
                ];
            }
            $args['body'] = $encoded;
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return [
                'ok'    => false,
                'code'  => 0,
                'body'  => null,
                'error' => $response->get_error_message(),
            ];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $raw_body = (string) wp_remote_retrieve_body($response);

        $decoded = null;
        if ($raw_body !== '') {
            $parsed = json_decode($raw_body, true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            } else {
                return [
                    'ok'    => false,
                    'code'  => $code,
                    'body'  => null,
                    'error' => __('Phản hồi từ đối tác vận chuyển không đúng định dạng JSON.', 'laca'),
                ];
            }
        }

        $ok = $code >= 200 && $code < 300;
        $error = '';
        if (!$ok) {
            $msg = is_array($decoded) && !empty($decoded['message'])
                ? sanitize_text_field((string) $decoded['message'])
                : sprintf('HTTP %d', $code);
            $error = $msg;
        }

        return [
            'ok'    => $ok,
            'code'  => $code,
            'body'  => $decoded,
            'error' => $error,
        ];
    }
}
