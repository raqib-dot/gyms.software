<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One counter row per gym per local day, behind the short order number the
 * customer is given at the counter.
 *
 * Two things here are deliberate and easy to undo by accident:
 *
 * 1. sequence_date is NOT cast to a date. A date cast writes
 *    'Y-m-d H:i:s' and the 'Y-m-d' lookup would never match it again, so
 *    every sale would try to insert a second row for today and hit the
 *    unique index.
 *
 * 2. There is no BelongsToGym trait. Allocation runs inside a lockForUpdate
 *    query that has to reach one exact row, and a global scope that quietly
 *    widens it to a whole shared-dataset network would lock the wrong one.
 *    Every query here passes gym_id explicitly — see PosOrderNumberService.
 */
class PosDailyOrderSequence extends Model
{
    use HasFactory;

    protected $fillable = [
        'gym_id',
        'sequence_date',
        'last_number',
    ];

    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }
}
