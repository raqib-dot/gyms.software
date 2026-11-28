<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class Setting extends Model
{
    protected $fillable = ['key', 'value', 'type'];

    /**
     * Get a setting value by key.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        return Cache::remember("setting.{$key}", 3600, function () use ($key, $default) {
            $setting = static::where('key', $key)->first();
            
            if (!$setting) {
                return $default;
            }

            return static::castValue($setting->value, $setting->type);
        });
    }

    /**
     * Set a setting value.
     */
    public static function set(string $key, mixed $value, string $type = 'string'): void
    {
        static::updateOrCreate(
            ['key' => $key],
            [
                'value' => static::prepareValue($value, $type),
                'type' => $type,
            ]
        );

        Cache::forget("setting.{$key}");
    }

    /**
     * Forget a setting.
     */
    public static function forget(string $key): void
    {
        static::where('key', $key)->delete();
        Cache::forget("setting.{$key}");
    }

    /**
     * Clear the cached value of every stored setting.
     *
     * This forgets the settings' own keys rather than flushing the store. The
     * default store also holds login and OTP throttles, pending signup codes
     * and the kiosk PIN lockout counters, and a flush after an admin save
     * wiped them all ("Verification code has expired" four minutes into a
     * ten-minute code).
     */
    public static function clearCache(): void
    {
        foreach (static::query()->pluck('key') as $key) {
            Cache::forget("setting.{$key}");
        }
    }

    /**
     * Cast value to appropriate type.
     */
    protected static function castValue(mixed $value, string $type): mixed
    {
        return match($type) {
            'boolean' => (bool) $value,
            'integer' => (int) $value,
            'float' => (float) $value,
            'json' => json_decode($value, true),
            'encrypted' => static::decryptValue($value),
            default => $value,
        };
    }

    /**
     * Prepare value for storage.
     */
    protected static function prepareValue(mixed $value, string $type): string
    {
        if ($type === 'json') {
            return json_encode($value);
        }

        if ($type === 'boolean') {
            return $value ? '1' : '0';
        }

        if ($type === 'encrypted') {
            if ($value === null) {
                return '';
            }

            return Crypt::encryptString((string) $value);
        }

        return (string) $value;
    }

    protected static function decryptValue(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
