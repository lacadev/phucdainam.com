<?php

/**
 * Tra cứu master-data địa chỉ hành chính từ GHN với cache transient 7 ngày.
 *
 * Quyết định chế độ địa chỉ (Bước 0.3): đặt duy nhất 1 hằng `MODE = 'old'`
 * (3 cấp Tỉnh > Quận/Huyện > Phường/Xã — tài liệu chính thức GHN cho API 2 cấp
 * mới hiện chưa đồng nhất endpoint/trường giữa các trang tài liệu khi chưa có
 * token sandbox sống để kiểm chứng; GHN vẫn duy trì song song hệ 3 cấp ổn định).
 *
 * Không cache khi lỗi API hoặc kết quả rỗng.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\Carriers;

use App\Features\Shop\Shipping\Http;
use App\Features\Shop\Support\Names;
use App\Features\Shop\Support\ShopSettings;

if (!defined('ABSPATH')) {
    exit;
}

class GhnAddress
{
    /**
     * Chế độ địa chỉ GHN: 'old' (3 cấp Tỉnh > Quận/Huyện > Phường/Xã) hoặc 'new' (2 cấp Tỉnh > Phường/Xã).
     */
    public const MODE = 'old';

    private const CACHE_TTL = 7 * DAY_IN_SECONDS;

    public static function isNewMode(): bool
    {
        return self::MODE === 'new';
    }

    /**
     * Danh sách Tỉnh/Thành chuẩn hoá `[['id' => int, 'name' => string], ...]`.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function provinces(int $timeout = 8): array
    {
        $token = ShopSettings::ghnToken();
        if ($token === '') {
            return [];
        }

        $cache_key = self::cacheKey('provinces');
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $url = ShopSettings::ghnBaseUrl() . 'master-data/province';
        $res = Http::request('GET', $url, ['Token' => $token], null, $timeout);
        if (!$res['ok'] || !is_array($res['body']) || (int) ($res['body']['code'] ?? 0) !== 200 || empty($res['body']['data']) || !is_array($res['body']['data'])) {
            return [];
        }

        $list = [];
        foreach ($res['body']['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = absint($row['ProvinceID'] ?? 0);
            $name = sanitize_text_field((string) ($row['ProvinceName'] ?? ''));
            if ($id > 0 && $name !== '') {
                $list[] = ['id' => $id, 'name' => $name];
            }
        }

        if (!empty($list)) {
            usort($list, static fn ($a, $b) => strcmp($a['name'], $b['name']));
            set_transient($cache_key, $list, self::CACHE_TTL);
        }

        return $list;
    }

    /**
     * Danh sách Quận/Huyện theo ProvinceID (chỉ dùng ở chế độ 3 cấp 'old').
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function districts(int $province_id, int $timeout = 8): array
    {
        if (self::isNewMode() || $province_id <= 0) {
            return [];
        }

        $token = ShopSettings::ghnToken();
        if ($token === '') {
            return [];
        }

        $cache_key = self::cacheKey('districts_' . $province_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $url = ShopSettings::ghnBaseUrl() . 'master-data/district';
        $res = Http::request('POST', $url, ['Token' => $token], ['province_id' => $province_id], $timeout);
        if (!$res['ok'] || !is_array($res['body']) || (int) ($res['body']['code'] ?? 0) !== 200 || empty($res['body']['data']) || !is_array($res['body']['data'])) {
            return [];
        }

        $list = [];
        foreach ($res['body']['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = absint($row['DistrictID'] ?? 0);
            $name = sanitize_text_field((string) ($row['DistrictName'] ?? ''));
            if ($id > 0 && $name !== '') {
                $list[] = ['id' => $id, 'name' => $name];
            }
        }

        if (!empty($list)) {
            usort($list, static fn ($a, $b) => strcmp($a['name'], $b['name']));
            set_transient($cache_key, $list, self::CACHE_TTL);
        }

        return $list;
    }

    /**
     * Danh sách Phường/Xã theo parent_id (DistrictID ở chế độ 'old', ProvinceID ở chế độ 'new').
     *
     * @return array<int, array{id: string, name: string}>
     */
    public static function wards(int $parent_id, int $timeout = 8): array
    {
        if ($parent_id <= 0) {
            return [];
        }

        $token = ShopSettings::ghnToken();
        if ($token === '') {
            return [];
        }

        $cache_key = self::cacheKey('wards_' . $parent_id);
        $cached = get_transient($cache_key);
        if (is_array($cached) && !empty($cached)) {
            return $cached;
        }

        $url = ShopSettings::ghnBaseUrl() . 'master-data/ward';
        $payload = self::isNewMode()
            ? ['province_id' => $parent_id]
            : ['district_id' => $parent_id];

        $res = Http::request('POST', $url, ['Token' => $token], $payload, $timeout);
        if (!$res['ok'] || !is_array($res['body']) || (int) ($res['body']['code'] ?? 0) !== 200 || empty($res['body']['data']) || !is_array($res['body']['data'])) {
            return [];
        }

        $list = [];
        foreach ($res['body']['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = sanitize_text_field((string) ($row['WardCode'] ?? ''));
            $name = sanitize_text_field((string) ($row['WardName'] ?? ''));
            if ($code !== '' && $name !== '') {
                $list[] = ['id' => $code, 'name' => $name];
            }
        }

        if (!empty($list)) {
            usort($list, static fn ($a, $b) => strcmp($a['name'], $b['name']));
            set_transient($cache_key, $list, self::CACHE_TTL);
        }

        return $list;
    }

    /**
     * Tìm tên Tỉnh/Thành theo ID.
     */
    public static function provinceName(int $province_id, int $timeout = 8): string
    {
        foreach (self::provinces($timeout) as $p) {
            if ($p['id'] === $province_id) {
                return $p['name'];
            }
        }

        return '';
    }

    /**
     * Tìm tên Quận/Huyện theo ProvinceID + DistrictID (dùng cache sẵn của GHN).
     */
    public static function districtName(int $province_id, int $district_id, int $timeout = 8): string
    {
        if ($province_id <= 0 || $district_id <= 0) {
            return '';
        }

        foreach (self::districts($province_id, $timeout) as $d) {
            if ($d['id'] === $district_id) {
                return $d['name'];
            }
        }

        return '';
    }

    /**
     * Tìm tên Phường/Xã theo parent_id (DistrictID ở chế độ 'old') + WardCode.
     */
    public static function wardName(int $parent_id, string $ward_code, int $timeout = 8): string
    {
        if ($parent_id <= 0 || $ward_code === '') {
            return '';
        }

        foreach (self::wards($parent_id, $timeout) as $w) {
            if ((string) $w['id'] === $ward_code) {
                return $w['name'];
            }
        }

        return '';
    }

    /**
     * Kiểm tra ward_code có thuộc danh sách Phường/Xã của parent_id hay không.
     */
    public static function isValidWard(int $parent_id, string $ward_code): bool
    {
        if ($parent_id <= 0 || $ward_code === '') {
            return false;
        }

        foreach (self::wards($parent_id) as $w) {
            if ((string) $w['id'] === $ward_code) {
                return true;
            }
        }

        return false;
    }

    private static function cacheKey(string $suffix): string
    {
        $env = ShopSettings::isGhnSandbox() ? 'sb' : 'lv';

        return Names::optionPrefix('ghn_md_') . self::MODE . '_' . $env . '_' . $suffix;
    }
}
