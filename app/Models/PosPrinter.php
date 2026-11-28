<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A receipt printer a gym has set up.
 */
class PosPrinter extends Model
{
    use BelongsToGym, HasFactory;

    public const PURPOSE_RECEIPT = 'receipt';

    public const CONNECTION_TYPES = ['network', 'bluetooth', 'usb', 'browser', 'android_system'];

    protected $fillable = [
        'gym_id',
        'name',
        'purpose',
        'connection_type',
        'address',
        'paper_size',
        'is_default',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /** @return HasMany<PosPrintJob> */
    public function jobs(): HasMany
    {
        return $this->hasMany(PosPrintJob::class, 'pos_printer_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * 58mm paper takes narrower lines than 80mm. Anything that does not say
     * 58 is treated as 80, which is the common roll.
     */
    public function isNarrowPaper(): bool
    {
        return str_contains((string) $this->paper_size, '58');
    }
}
