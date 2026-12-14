<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

final class CacheKeys
{
    public const NAV_CATEGORIES = 'storefront.nav_categories';

    public const SITE_SETTINGS = 'storefront.site_settings';

    public const HOME_PRODUCTS = 'storefront.home_products';

    public const CATALOG_PRODUCTS = 'storefront.catalog_products';

    public const ADMIN_DASHBOARD_SUMMARY = 'admin.dashboard_summary';

    // Waktu kedaluwarsa dalam detik.
    public const TTL_NAV_CATEGORIES = 3600; // 1 jam

    public const TTL_SITE_SETTINGS = 3600; // 1 jam

    public const TTL_PRODUCTS = 600; // 10 menit

    public const TTL_ADMIN_DASHBOARD_SUMMARY = 300; // 5 menit

    public static function forgetCategories(): void
    {
        Cache::forget(self::NAV_CATEGORIES);
        Cache::forget(self::HOME_PRODUCTS);
        Cache::forget(self::CATALOG_PRODUCTS);
    }

    public static function forgetProducts(): void
    {
        Cache::forget(self::HOME_PRODUCTS);
        Cache::forget(self::CATALOG_PRODUCTS);
    }

    public static function forgetSiteSettings(): void
    {
        Cache::forget(self::SITE_SETTINGS);
    }

    public static function forgetDashboardSummary(): void
    {
        Cache::forget(self::ADMIN_DASHBOARD_SUMMARY);
    }
}
