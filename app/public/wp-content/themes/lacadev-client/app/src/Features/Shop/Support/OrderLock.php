<?php

/**
 * Helper khoá xử lý tuần tự theo từng đơn hàng (dùng chung cho vận chuyển & webhook).
 *
 * Dùng atomic `add_option` để tránh race condition khi nhiều request/job cập nhật
 * cùng 1 đơn hàng đồng thời. Lock quá hạn TTL tự giải phóng để tránh kẹt vĩnh viễn.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Support;

use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

class OrderLock
{
    /** @deprecated Dùng Names::optionPrefix('order_lock_'). */
    public const DEFAULT_PREFIX = Names::OPTION_PREFIXES['order_lock_'];

    public static function optionName(int $order_id, string $prefix = ''): string
    {
        $resolved = $prefix !== '' ? $prefix : Names::optionPrefix('order_lock_');

        return $resolved . $order_id;
    }

    /**
     * Lấy khoá cho đơn hàng (thử lại tối đa `$max_retries` lần, mỗi lần chờ `$retry_us` micro-giây).
     */
    public static function acquire(
        int $order_id,
        string $prefix = '',
        int $ttl = 30,
        int $max_retries = 10,
        int $retry_us = 300000
    ): bool {
        $lock_key = self::optionName($order_id, $prefix);

        for ($attempt = 0; $attempt <= $max_retries; $attempt++) {
            if (add_option($lock_key, time(), '', false)) {
                return true;
            }

            wp_cache_delete($lock_key, 'options');
            $locked_at = (int) get_option($lock_key, 0);
            if ($locked_at > 0 && (time() - $locked_at) > $ttl) {
                delete_option($lock_key);
                if (add_option($lock_key, time(), '', false)) {
                    return true;
                }
            }

            if ($attempt < $max_retries) {
                usleep($retry_us);
            }
        }

        return false;
    }

    /**
     * Nhả khoá đơn hàng.
     */
    public static function release(int $order_id, string $prefix = ''): void
    {
        delete_option(self::optionName($order_id, $prefix));
    }

    /**
     * Xoá cache đơn trong HPOS OrderCache (nếu có) trước khi đọc lại bản mới nhất.
     */
    public static function clearOrderCache(int $order_id): void
    {
        if (function_exists('wc_get_container') && class_exists(\Automattic\WooCommerce\Caches\OrderCache::class)) {
            try {
                wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($order_id);
            } catch (Throwable $e) {
                // Không chặn luồng chính nếu container cache không khả dụng.
            }
        }
    }
}
