<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Symfony\Component\HttpFoundation\IpUtils;

class LoginIpWhitelist extends Model
{
    use HasFactory;

    protected $fillable = [
        'cidr',
        'label',
        'created_by_user_id',
        'is_active',
        'expires_at',
        'context',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'expires_at' => 'datetime',
        'context' => 'array',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeActive($query)
    {
        return $query
            ->where('is_active', true)
            ->where(function ($inner) {
                $inner->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    public static function normalizeRange(string $range): ?string
    {
        $range = trim($range);
        if ($range === '') {
            return null;
        }

        if (filter_var($range, FILTER_VALIDATE_IP)) {
            return $range;
        }

        if (preg_match('/^([^\/]+)\/(\d{1,3})$/', $range, $matches) !== 1) {
            return null;
        }

        $baseIp = trim((string) ($matches[1] ?? ''));
        $prefix = (int) ($matches[2] ?? -1);

        if (!filter_var($baseIp, FILTER_VALIDATE_IP)) {
            return null;
        }

        $maxPrefix = str_contains($baseIp, ':') ? 128 : 32;
        if ($prefix < 0 || $prefix > $maxPrefix) {
            return null;
        }

        return "{$baseIp}/{$prefix}";
    }

    public function matchesIp(string $ipAddress): bool
    {
        try {
            return IpUtils::checkIp($ipAddress, $this->cidr);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function activeMatchForIpAndRole(?string $ipAddress, ?string $role): ?self
    {
        if ($role !== 'software_admin') {
            return null;
        }

        if (!is_string($ipAddress) || !filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return null;
        }

        $candidates = static::query()
            ->active()
            ->orderByRaw('CHAR_LENGTH(cidr) DESC')
            ->get();

        foreach ($candidates as $candidate) {
            if ($candidate->matchesIp($ipAddress)) {
                return $candidate;
            }
        }

        return null;
    }
}
