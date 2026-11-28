<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class GymNetwork extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'gym_package_id',
        'name',
        'share_dataset',
        'tenant_database',
    ];

    protected function casts(): array
    {
        return [
            'share_dataset' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (GymNetwork $network) {
            if (empty($network->uuid)) {
                $network->uuid = (string) Str::uuid();
            }

            if ($network->share_dataset && empty($network->tenant_database)) {
                $network->tenant_database = 'net_' . str_replace('-', '', (string) $network->uuid);
            }
        });
    }

    public function gyms(): HasMany
    {
        return $this->hasMany(Gym::class);
    }

    public function gymPackage(): BelongsTo
    {
        return $this->belongsTo(GymPackage::class);
    }
}
