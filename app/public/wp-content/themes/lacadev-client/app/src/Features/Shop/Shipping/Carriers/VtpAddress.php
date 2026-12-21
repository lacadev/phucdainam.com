<?php

/**
 * Tra cứu danh mục địa chỉ Viettel Post (cache 7 ngày) và ánh xạ từ mã GHN sang mã VTP (cache 30 ngày).
 *
 * - Checkout tiếp tục dùng master-data GHN (`LixGhnAddress::MODE = 'old'`, 3 cấp).
 * - Khi báo giá / tạo đơn Viettel Post: lấy tên Tỉnh/Quận/Phường từ cache GHN, chuẩn hoá tên
 *   qua `normalize()`, đối chiếu từng cấp với danh mục Viettel Post.
 * - Không cache lỗi hoặc kết quả rỗng.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;
use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

class VtpAddress
{
    private const MASTER_TTL = 7 * DAY_IN_SECONDS;
    private const MAP_TTL = 30 * DAY_IN_SECONDS;

    /**
     * Chuẩn hoá tên địa danh VN để so khớp giữa GHN và Viettel Post.
     *
     * Ví dụ:
     * - "Thành phố Hồ Chí Minh" → "ho chi minh"
     * - "Quận 01"               → "1"
     * - "Thị trấn Củ Chi"       → "cu chi"
     * - "Phường Bến Nghé"       → "ben nghe"
     */
    public static function normalize(string $name): string
    {
        $clean = remove_accents(trim($name));
        $clean = strtolower($clean);
        // Thay dấu chấm, gạch ngang, dấu phẩy thành khoảng trắng.
        $clean = (string) preg_replace('/[.,\-_\/()]+/', ' ', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        // Bỏ các tiền tố hành chính phổ biến ở đầu chuỗi.
        $clean = (string) preg_replace(
            '/^(?:thanh pho|tinh|tp|quan|huyen|thi xa|tx|phuong|xa|thi tran|tt)\s+/',
            '',
            $clean
        );

        // Bỏ số 0 ở đầu các số đơn vị (vd "01" → "1").
        $clean = (string) preg_replace('/\b0+(\d+)\b/', '$1', $clean);
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        return $clean;
    }

    /**
     * Danh sách Tỉnh/Thành Viettel Post `[['id' => int, 'name' => string], ...]` (cache 7 ngày).
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function provinces(int $timeout = 8): array
    {
        $cache_key = self::masterCacheKey('provinces');
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        try {
            $res = VtpClient::request('GET', 'categories/listProvince', null, $timeout);
        } catch (Throwable $e) {
            return [];
        }

        $rows = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = absint($row['PROVINCE_ID'] ?? ($row['provinceId'] ?? 0));
            $name = sanitize_text_field((string) ($row['PROVINCE_NAME'] ?? ($row['provinceName'] ?? '')));
            if ($id > 0 && $name !== '') {
                $list[] = ['id' => $id, 'name' => $name];
            }
        }

        if (!empty($list)) {
            set_transient($cache_key, $list, self::MASTER_TTL);
        }

        return $list;
    }

    /**
     * Danh sách Quận/Huyện Viettel Post theo `province_id` (cache 7 ngày).
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function districts(int $province_id, int $timeout = 8): array
    {
        if ($province_id <= 0) {
            return [];
        }

        $cache_key = self::masterCacheKey('districts_' . $province_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        try {
            $res = VtpClient::request('GET', 'categories/listDistrict?provinceId=' . $province_id, null, $timeout);
        } catch (Throwable $e) {
            return [];
        }

        $rows = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = absint($row['DISTRICT_ID'] ?? ($row['districtId'] ?? 0));
            $name = sanitize_text_field((string) ($row['DISTRICT_NAME'] ?? ($row['districtName'] ?? '')));
            if ($id > 0 && $name !== '') {
                $list[] = ['id' => $id, 'name' => $name];
            }
        }

        if (!empty($list)) {
            set_transient($cache_key, $list, self::MASTER_TTL);
        }

        return $list;
    }

    /**
     * Danh sách Phường/Xã Viettel Post theo `district_id` (cache 7 ngày).
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function wards(int $district_id, int $timeout = 8): array
    {
        if ($district_id <= 0) {
            return [];
        }

        $cache_key = self::masterCacheKey('wards_' . $district_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        try {
            $res = VtpClient::request('GET', 'categories/listWards?districtId=' . $district_id, null, $timeout);
        } catch (Throwable $e) {
            return [];
        }

        $rows = isset($res['data']) && is_array($res['data']) ? $res['data'] : [];
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = absint($row['WARDS_ID'] ?? ($row['wardsId'] ?? 0));
            $name = sanitize_text_field((string) ($row['WARDS_NAME'] ?? ($row['wardsName'] ?? '')));
            if ($id > 0 && $name !== '') {
                $list[] = ['id' => $id, 'name' => $name];
            }
        }

        if (!empty($list)) {
            set_transient($cache_key, $list, self::MASTER_TTL);
        }

        return $list;
    }

    /**
     * Ánh xạ bộ mã địa chỉ GHN (Tỉnh/Quận/Phường) sang bộ mã ID Viettel Post (cache 30 ngày).
     * Trả về null nếu không khớp được bất kỳ cấp nào.
     *
     * @return array{province: int, district: int, ward: int}|null
     */
    public static function mapFromGhn(int $ghn_province_id, int $ghn_district_id, string $ghn_ward_code, int $timeout = 8): ?array
    {
        if ($ghn_province_id <= 0 || $ghn_district_id <= 0 || trim($ghn_ward_code) === '') {
            return null;
        }

        $cache_key = self::mapCacheKey($ghn_province_id, $ghn_district_id, $ghn_ward_code);
        $cached = get_transient($cache_key);
        if (
            is_array($cached)
            && !empty($cached['province'])
            && !empty($cached['district'])
            && !empty($cached['ward'])
        ) {
            return [
                'province' => (int) $cached['province'],
                'district' => (int) $cached['district'],
                'ward'     => (int) $cached['ward'],
            ];
        }

        $ghn_province_name = GhnAddress::provinceName($ghn_province_id, $timeout);
        $ghn_district_name = GhnAddress::districtName($ghn_province_id, $ghn_district_id, $timeout);
        $ghn_ward_name = GhnAddress::wardName($ghn_district_id, $ghn_ward_code, $timeout);

        if ($ghn_province_name === '' || $ghn_district_name === '' || $ghn_ward_name === '') {
            return null;
        }

        $vtp_province_id = self::findMatchId(self::provinces($timeout), $ghn_province_name);
        if ($vtp_province_id <= 0) {
            return null;
        }

        $vtp_district_id = self::findMatchId(self::districts($vtp_province_id, $timeout), $ghn_district_name);
        if ($vtp_district_id <= 0) {
            return null;
        }

        $vtp_ward_id = self::findMatchId(self::wards($vtp_district_id, $timeout), $ghn_ward_name);
        if ($vtp_ward_id <= 0) {
            return null;
        }

        $mapped = [
            'province' => $vtp_province_id,
            'district' => $vtp_district_id,
            'ward'     => $vtp_ward_id,
        ];

        set_transient($cache_key, $mapped, self::MAP_TTL);

        return $mapped;
    }

    public static function mapCacheKey(int $ghn_province_id, int $ghn_district_id, string $ghn_ward_code): string
    {
        return Names::optionPrefix('vtp_map_') . md5(ShopSettings::vtpBaseUrl() . '|' . $ghn_province_id . '|' . $ghn_district_id . '|' . trim($ghn_ward_code));
    }

    public static function masterCacheKey(string $suffix): string
    {
        $env = ShopSettings::isVtpSandbox() ? 'sb' : 'lv';

        return Names::optionPrefix('vtp_md_') . $env . '_' . $suffix;
    }

    /**
     * @param array<int, array{id: int, name: string}> $items
     */
    private static function findMatchId(array $items, string $target_name): int
    {
        $needle = self::normalize($target_name);
        if ($needle === '') {
            return 0;
        }

        foreach ($items as $item) {
            if (self::normalize($item['name']) === $needle) {
                return (int) $item['id'];
            }
        }

        return 0;
    }
}
