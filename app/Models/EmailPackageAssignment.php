<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The current email-package assignment for a gym (one row per gym; the
 * gym_id column is unique). Re-assignment updates the row in place and the
 * change history is recorded in the audit log.
 */
class EmailPackageAssignment extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_TRIAL = 'trial';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'gym_id',
        'email_package_id',
        'status',
        'trial_ends_at',
        'assigned_at',
        'cancelled_at',
        'assigned_by_user_id',
    ];

    protected $casts = [
        'trial_ends_at' => 'datetime',
        'assigned_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function emailPackage(): BelongsTo
    {
        return $this->belongsTo(EmailPackage::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    /**
     * Assignments that currently grant an allowance: active, or a trial
     * that has not ended yet.
     */
    public function scopeCurrent(Builder $query): Builder
    {
        // Columns are table-qualified because this scope is used in joins
        // against email_packages, which also has a status column.
        $table = $query->getModel()->getTable();

        return $query->where(function (Builder $inner) use ($table) {
            $inner->where("{$table}.status", self::STATUS_ACTIVE)
                ->orWhere(function (Builder $trial) use ($table) {
                    $trial->where("{$table}.status", self::STATUS_TRIAL)
                        ->where("{$table}.trial_ends_at", '>', now());
                });
        });
    }

    public function isCurrent(): bool
    {
        if ($this->status === self::STATUS_ACTIVE) {
            return true;
        }

        return $this->status === self::STATUS_TRIAL
            && $this->trial_ends_at !== null
            && $this->trial_ends_at->isFuture();
    }
}
