<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class AppSetting extends Model
{
    private const CACHE_KEY = 'radiusops:app_settings:all';

    /** @var array<string, string|null>|null */
    private static ?array $memoryCache = null;

    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * Load all settings once per request/cache TTL to avoid repeated per-key queries.
     *
     * @return array<string, string|null>
     */
    public static function allCached(): array
    {
        if (self::$memoryCache !== null) {
            return self::$memoryCache;
        }

        self::$memoryCache = Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(10),
            static fn (): array => static::query()->pluck('value', 'key')->all()
        );

        return self::$memoryCache;
    }

    public static function forgetCache(): void
    {
        self::$memoryCache = null;
        Cache::forget(self::CACHE_KEY);
    }

    public static function flushCache(): void
    {
        self::forgetCache();
    }

    public static function getValue(string $key, ?string $default = null): ?string
    {
        $all = self::allCached();

        return array_key_exists($key, $all) ? ($all[$key] !== null ? (string) $all[$key] : null) : $default;
    }

    public static function setValue(string $key, ?string $value): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => $value]
        );

        self::forgetCache();
    }

    /**
     * Upsert multiple settings in a single query.
     *
     * @param  array<string, string|null>  $pairs
     */
    public static function setMany(array $pairs): void
    {
        if (empty($pairs)) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($pairs as $key => $value) {
            $rows[] = [
                'key' => (string) $key,
                'value' => $value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        static::upsert($rows, ['key'], ['value', 'updated_at']);
        self::forgetCache();
    }

    /**
     * @return array{hotspot_name: string, dns_name: string, currency: string, wifi_ssid: string}
     */
    public static function branding(): array
    {
        $rows = self::allCached();

        return [
            'hotspot_name' => (string) ($rows['hotspot_name'] ?? 'HANS NETWORK'),
            'dns_name' => (string) ($rows['dns_name'] ?? 'hotspot.local'),
            'currency' => (string) ($rows['currency'] ?? 'Rp'),
            'wifi_ssid' => (string) ($rows['wifi_ssid'] ?? 'HANS NETWORK'),
        ];
    }
}
