<?php

/**
 * DTO gói hàng chuẩn hoá dùng cho báo giá và tạo vận đơn (nội địa VN & quốc tế).
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\DTO;

if (!defined('ABSPATH')) {
    exit;
}

final class Package
{
    public int $weight_g;
    public int $length_cm;
    public int $width_cm;
    public int $height_cm;
    public int $declared_value;
    public string $to_name;
    public string $to_phone;
    public string $to_address;
    public int $to_province_id;
    public ?int $to_district_id;
    public string $to_ward_code;
    /**
     * @var array<int, array<string, mixed>>
     */
    public array $items;

    // Các trường mở rộng cho vận chuyển quốc tế (mặc định giữ tương thích 100% với nội địa VN).
    public string $to_country;
    public string $to_postcode;
    public string $to_city;
    public string $to_state;
    public string $to_address_2;
    public string $to_company;
    public string $to_email;
    public string $currency;

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed>             $intl  Optional keys: to_country, to_postcode, to_city, to_state, to_address_2, to_company, to_email, currency.
     */
    public function __construct(
        int $weight_g,
        int $length_cm,
        int $width_cm,
        int $height_cm,
        int $declared_value,
        string $to_name,
        string $to_phone,
        string $to_address,
        int $to_province_id,
        ?int $to_district_id,
        string $to_ward_code,
        array $items = [],
        array $intl = []
    ) {
        $this->weight_g = max(1, $weight_g);
        $this->length_cm = max(1, $length_cm);
        $this->width_cm = max(1, $width_cm);
        $this->height_cm = max(1, $height_cm);
        $this->declared_value = max(0, $declared_value);
        $this->to_name = $to_name;
        $this->to_phone = $to_phone;
        $this->to_address = $to_address;
        $this->to_province_id = max(0, $to_province_id);
        $this->to_district_id = $to_district_id !== null && $to_district_id > 0 ? $to_district_id : null;
        $this->to_ward_code = $to_ward_code;
        $this->items = $items;

        $country = strtoupper(sanitize_text_field((string) ($intl['to_country'] ?? 'VN')));
        $this->to_country = $country !== '' ? $country : 'VN';
        $this->to_postcode = sanitize_text_field((string) ($intl['to_postcode'] ?? ''));
        $this->to_city = sanitize_text_field((string) ($intl['to_city'] ?? ''));
        $this->to_state = sanitize_text_field((string) ($intl['to_state'] ?? ''));
        $this->to_address_2 = sanitize_text_field((string) ($intl['to_address_2'] ?? ''));
        $this->to_company = sanitize_text_field((string) ($intl['to_company'] ?? ''));
        $this->to_email = sanitize_email((string) ($intl['to_email'] ?? ''));

        $default_cur = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'VND';
        $cur = strtoupper(sanitize_text_field((string) ($intl['currency'] ?? $default_cur)));
        $this->currency = $cur !== '' ? $cur : 'VND';
    }

    /**
     * Gói hàng giao quốc tế khi mã quốc gia người nhận khác `VN`.
     */
    public function is_international(): bool
    {
        return $this->to_country !== 'VN';
    }
}
