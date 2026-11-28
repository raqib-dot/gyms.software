<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A platform email package: a priced monthly outbound-email allowance that a
 * gym can be assigned. When a gym has a current assignment, the package's
 * monthly_email_limit replaces the gym's SaaS-package baseline limit inside
 * GymEmailLimitService (null = unlimited).
 */
class EmailPackage extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_TRIAL = 'trial';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_LEGACY = 'legacy';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_ACTIVE,
        self::STATUS_TRIAL,
        self::STATUS_INACTIVE,
        self::STATUS_LEGACY,
        self::STATUS_ARCHIVED,
    ];

    /**
     * Statuses whose limits keep being honoured for gyms already assigned.
     * Legacy packages stop being assignable but keep serving existing gyms.
     */
    public const ENFORCEABLE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_TRIAL,
        self::STATUS_LEGACY,
    ];

    /** Statuses a gym may be newly assigned to. */
    public const ASSIGNABLE_STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_TRIAL,
    ];

    protected $fillable = [
        'slug',
        'name',
        'description',
        'monthly_email_limit',
        'price',
        'currency',
        'billing_period',
        'stripe_price_id',
        'status',
        'is_default',
        'trial_days',
        'display_order',
        'created_by_user_id',
    ];

    protected $casts = [
        'monthly_email_limit' => 'integer',
        'price' => 'decimal:2',
        'is_default' => 'boolean',
        'trial_days' => 'integer',
        'display_order' => 'integer',
    ];

    public function assignments(): HasMany
    {
        return $this->hasMany(EmailPackageAssignment::class);
    }

    public function currentAssignments(): HasMany
    {
        return $this->assignments()->current();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isUnlimited(): bool
    {
        return $this->monthly_email_limit === null;
    }

    public function isEnforceable(): bool
    {
        return in_array($this->status, self::ENFORCEABLE_STATUSES, true);
    }

    public function isAssignable(): bool
    {
        return in_array($this->status, self::ASSIGNABLE_STATUSES, true);
    }

    /**
     * Estimated monthly recurring price in major units (yearly prices are
     * spread across twelve months). Used for the Monthly Package Revenue
     * metric — an estimate from assignments, not settled billing data.
     */
    public function monthlyEquivalentPrice(): float
    {
        $price = (float) $this->price;

        return $this->billing_period === 'yearly' ? $price / 12 : $price;
    }
}
