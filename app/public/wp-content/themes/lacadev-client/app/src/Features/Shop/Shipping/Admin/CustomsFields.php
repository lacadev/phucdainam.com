<?php

/**
 * Khai báo 3 trường hải quan (quốc tế) cho sản phẩm WooCommerce qua Carbon Fields.
 *
 * - Dùng chung cho vận chuyển quốc tế (DHL Express / UPS) ở mọi site dùng parent theme.
 * - Tên trường lấy động qua `Names::productMeta('hs_code' | 'origin_country' | 'customs_desc_en')`:
 *   ở chế độ `legacy` giữ nguyên `lix_hs_code` / `lix_origin_country` / `lix_customs_desc_en`
 *   nên đọc nguyên vẹn dữ liệu sản phẩm đã nhập; ở chế độ `laca` dùng `laca_shop_*`.
 * - Có thể tắt qua filter `laca_shop/customs_fields_enabled` (mặc định `true`).
 *
 * @package LacaDev
 */

namespace App\Features\Shop\Shipping\Admin;

use App\Features\Shop\Support\Names;
use Carbon_Fields\Container;
use Carbon_Fields\Field;

if (!defined('ABSPATH')) {
    exit;
}

class CustomsFields
{
    public function __construct()
    {
        add_action('carbon_fields_register_fields', [$this, 'registerFields']);
    }

    /**
     * Đăng ký metabox Carbon Fields "Hải quan (vận chuyển quốc tế)" cho post type `product`.
     */
    public function registerFields(): void
    {
        if (!apply_filters('laca_shop/customs_fields_enabled', true)) {
            return;
        }

        if (!class_exists(Container::class) || !class_exists(Field::class)) {
            return;
        }

        Container::make('post_meta', __('Hải quan (vận chuyển quốc tế)', 'laca'))
            ->where('post_type', '=', 'product')
            ->add_fields([
                Field::make('text', Names::productMeta('hs_code'), __('Mã HS (HS Code)', 'laca'))
                    ->set_width(50)
                    ->set_default_value('090121')
                    ->set_attribute('placeholder', '090121')
                    ->set_help_text(__('Chỉ gồm 6–10 chữ số (090121: cà phê rang chưa khử caffeine; 090122: đã khử caffeine).', 'laca')),

                Field::make('text', Names::productMeta('origin_country'), __('Quốc gia xuất xứ (ISO 2 ký tự)', 'laca'))
                    ->set_width(50)
                    ->set_default_value('VN')
                    ->set_attribute('placeholder', 'VN')
                    ->set_attribute('maxLength', '2'),

                Field::make('text', Names::productMeta('customs_desc_en'), __('Mô tả hải quan (tiếng Anh)', 'laca'))
                    ->set_attribute('placeholder', 'Roasted coffee beans, 250g bag')
                    ->set_help_text(__('Bắt buộc bằng tiếng Anh không dấu khi tạo vận đơn quốc tế (in trên hoá đơn thương mại).', 'laca')),
            ]);
    }
}
