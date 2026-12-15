<?php

namespace App\Models;

use App\Support\CacheKeys;
use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = [
        'key',
        'value',
        'group',
    ];

    protected static function booted(): void
    {
        static::saved(static fn () => CacheKeys::forgetSiteSettings());
        static::deleted(static fn () => CacheKeys::forgetSiteSettings());
    }

    public static function getValue(string $key, ?string $default = null): ?string
    {
        $settings = StorefrontCache::siteSettingsArray();
        $value = $settings[$key] ?? null;

        return $value !== null && $value !== '' ? (string) $value : $default;
    }
}
