<?php

/**
 * Helper nạp asset admin dùng chung của module Shop.
 *
 * Trong GĐ2A vẫn nạp `admin-child.js` từ child theme (có guard `defined('CHILD_DIST_DIR')`
 * và `file_exists`) để giữ nguyên 100% hành vi hiện có; GĐ3 sẽ chuyển sang asset của parent.
 *
 * @package LacaDev
 */

namespace App\Features\Shop\Support;

if (!defined('ABSPATH')) {
    exit;
}

class ShopAssets
{
    /**
     * Nạp `dist/admin-child.js` từ child theme nếu tồn tại, giữ nguyên handle, deps và `filemtime`.
     *
     * @param string   $handle
     * @param string[] $deps
     * @return bool `true` nếu script đã được enqueue, `false` nếu thiếu file/hằng child.
     */
    public static function enqueueAdminChildScript(string $handle, array $deps = []): bool
    {
        if (!defined('CHILD_DIST_DIR')) {
            return false;
        }

        $js_file = trailingslashit((string) constant('CHILD_DIST_DIR')) . 'admin-child.js';
        if (!file_exists($js_file)) {
            return false;
        }

        $child_dir_uri = dirname(get_stylesheet_directory_uri());
        wp_enqueue_script(
            $handle,
            $child_dir_uri . '/dist/admin-child.js',
            $deps,
            filemtime($js_file),
            true
        );

        return true;
    }
}
