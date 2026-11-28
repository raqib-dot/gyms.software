<?php

namespace App\Models;

use App\Services\PackageAddonConfigService;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Terminal extends Model
{
    use BelongsToGym, HasFactory, SoftDeletes;

    protected $fillable = [
        'gym_id',
        'uuid',
        'name',
        'location',
        'device_type',
        'status',
        'ip_address',
        'mac_address',
        'firmware_version',
        'capabilities',
        'settings',
        'last_seen_at',
        'last_heartbeat_at',
    ];

    protected function casts(): array
    {
        return [
            'capabilities' => 'array',
            'settings' => 'array',
            'last_seen_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($terminal) {
            if (empty($terminal->uuid)) {
                $terminal->uuid = (string) Str::uuid();
            }
        });

        // Enforce package limits for POS terminals (card readers).
        // This guards *all* creation paths (API provisioning, seeds, admin tooling, etc.).
        static::creating(function (Terminal $terminal) {
            if ($terminal->device_type !== 'card_reader') {
                return;
            }

            if (empty($terminal->gym_id)) {
                return;
            }

            $gym = Gym::query()->find((int) $terminal->gym_id);
            if (! $gym) {
                return;
            }

            $limit = static::effectivePosTerminalLimit($gym);
            if ($limit === null) {
                return;
            }

            $gymIds = [$gym->id];
            if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
                $gymIds = $gym->gymNetwork->gyms()->pluck('id')->all();
            }

            $existing = $gym->activePosTerminalUsageCount($gymIds);

            if ($existing >= $limit) {
                throw new \RuntimeException("This package allows up to {$limit} POS terminal(s) (card readers). Upgrade your plan to add more.");
            }
        });
    }

    protected static function effectivePosTerminalLimit(Gym $gym): ?int
    {
        $package = $gym->effectiveGymPackage();
        if (! $package) {
            return null;
        }

        return $gym->kioskLicenseLimit(KioskLink::TYPE_POS);
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function turnstileEvents(): HasMany
    {
        return $this->hasMany(TurnstileEvent::class);
    }

    public function webcamCaptures(): HasMany
    {
        return $this->hasMany(WebcamCapture::class);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    // Scopes
    public function scopeOnline($query)
    {
        return $query->where('status', 'online');
    }

    public function scopeOffline($query)
    {
        return $query->where('status', 'offline');
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('device_type', $type);
    }

    public function scopeKiosks($query)
    {
        return $query->where('device_type', 'kiosk');
    }

    public function scopeTurnstiles($query)
    {
        return $query->where('device_type', 'turnstile_controller');
    }

    // Helper methods
    public function isOnline(): bool
    {
        return $this->status === 'online';
    }

    public function hasCapability(string $capability): bool
    {
        return in_array($capability, $this->capabilities ?? []);
    }

    public function updateHeartbeat(): void
    {
        $this->update([
            'last_heartbeat_at' => now(),
            'last_seen_at' => now(),
            'status' => 'online',
        ]);
    }

    public function markOffline(): void
    {
        $this->update(['status' => 'offline']);
    }

    public function markError(?string $reason = null): void
    {
        $this->update([
            'status' => 'error',
            'settings' => array_merge($this->settings ?? [], ['last_error' => $reason]),
        ]);
    }

    public function getSetting(string $key, $default = null)
    {
        return $this->settings[$key] ?? $default;
    }

    public function setSetting(string $key, $value): void
    {
        $settings = $this->settings ?? [];
        $settings[$key] = $value;
        $this->update(['settings' => $settings]);
    }
}
