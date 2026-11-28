<?php

namespace App\Models;

use App\Support\Billing\MembershipPlanCurrencySync;
use App\Traits\BelongsToGym;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class MembershipPlan extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    public const COMMITMENT_ROLLING = 'rolling';
    public const COMMITMENT_CONTRACT = 'contract';
    public const COMMITMENT_ONE_OFF = 'one_off';

    /** What happens to a contract membership once its minimum term is up. */
    public const CONTRACT_END_END = 'end';
    public const CONTRACT_END_ROLL_MONTHLY = 'roll_monthly';

    /** How a rolling plan is paid each period. */
    public const RENEWAL_COLLECTION_MEMBER_CHOICE = 'member_choice';
    public const RENEWAL_COLLECTION_AUTOMATIC = 'automatic';
    public const RENEWAL_COLLECTION_AT_GYM = 'at_gym';

    /**
     * Who a plan is for. A gym that charges women and men differently sells a
     * plan for each; every other gym leaves its plans on "anyone" and nothing
     * about them changes.
     */
    public const AUDIENCE_ANYONE = 'anyone';
    public const AUDIENCE_WOMEN = 'women';
    public const AUDIENCE_MEN = 'men';

    /**
     * Normalize incoming billing period values to canonical DB values.
     */
    public static function normalizeBillingPeriod(?string $billingPeriod): ?string
    {
        if ($billingPeriod === null) {
            return null;
        }

        $normalized = strtolower(trim($billingPeriod));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        return match ($normalized) {
            'annual' => 'yearly',
            'biannual',
            'bi_annual',
            'semiannual',
            'semi_annual',
            'six_month',
            'six_monthly',
            'six_months',
            '6_month',
            '6_months' => 'bi_annual',
            'session' => 'per_session',
            default => $normalized,
        };
    }

    /**
     * Normalize plan commitment types to canonical DB values.
     */
    public static function normalizeCommitmentType(?string $commitmentType): string
    {
        $normalized = strtolower(trim((string) $commitmentType));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        return match ($normalized) {
            self::COMMITMENT_CONTRACT => self::COMMITMENT_CONTRACT,
            self::COMMITMENT_ONE_OFF, 'session', 'per_session' => self::COMMITMENT_ONE_OFF,
            default => self::COMMITMENT_ROLLING,
        };
    }

    /**
     * Normalize the contract end behaviour to a canonical DB value.
     */
    public static function normalizeContractEndBehaviour(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        return match ($normalized) {
            self::CONTRACT_END_END, 'ends', 'fixed', 'fixed_term', 'stop' => self::CONTRACT_END_END,
            default => self::CONTRACT_END_ROLL_MONTHLY,
        };
    }

    /**
     * Normalize how a rolling plan is collected to a canonical DB value.
     */
    public static function normalizeRenewalCollection(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));
        $normalized = str_replace([' ', '-'], '_', $normalized);

        return match ($normalized) {
            self::RENEWAL_COLLECTION_AUTOMATIC, 'auto', 'auto_renew' => self::RENEWAL_COLLECTION_AUTOMATIC,
            self::RENEWAL_COLLECTION_AT_GYM, 'at_the_gym', 'gym', 'kiosk', 'reception' => self::RENEWAL_COLLECTION_AT_GYM,
            default => self::RENEWAL_COLLECTION_MEMBER_CHOICE,
        };
    }

    /**
     * Normalize who a plan is for to a canonical DB value. Anything the app
     * does not recognise means the plan is open to anyone, which is how every
     * plan behaved before the field existed.
     */
    public static function normalizeAudience(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));

        return match ($normalized) {
            self::AUDIENCE_WOMEN, 'woman', 'female', 'ladies', 'lady', 'f' => self::AUDIENCE_WOMEN,
            self::AUDIENCE_MEN, 'man', 'male', 'gents', 'gent', 'm' => self::AUDIENCE_MEN,
            default => self::AUDIENCE_ANYONE,
        };
    }

    /**
     * The audience a member's gender puts them in, or null where the gym has
     * not recorded one. Members are stored as "Male"/"Female" by the gym and
     * member portal forms and as lowercase "male"/"female"/"other" by the
     * platform admin, so read it case-insensitively and treat anything else
     * as not knowing.
     */
    public static function audienceForGender(?string $gender): ?string
    {
        $normalized = strtolower(trim((string) $gender));

        return match ($normalized) {
            'female', 'woman', 'women', 'f' => self::AUDIENCE_WOMEN,
            'male', 'man', 'men', 'm' => self::AUDIENCE_MEN,
            default => null,
        };
    }

    protected $fillable = [
        'gym_id',
        'uuid',
        'name',
        'slug',
        'description',
        'features',
        'price',
        'joining_fee',
        'currency',
        'billing_period',
        'billing_interval',
        'duration_days',
        'auto_renew',
        'commitment_type',
        'minimum_contract_months',
        'contract_end_behaviour',
        'renewal_collection',
        'allows_linked_gym_access',
        'linked_gym_access_gym_ids',
        'has_class_access',
        'class_bookings_per_period',
        'visit_limit_per_period',
        'has_trainer_access',
        'trainer_sessions_per_period',
        'has_epos_discount',
        'epos_discount_percentage',
        'access_hours',
        'has_24_7_access',
        'max_access_per_day',
        'max_members',
        'current_member_count',
        'is_featured',
        'display_order',
        'badge_text',
        'badge_color',
        'is_active',
        'is_visible',
        'audience',
        'available_from',
        'available_until',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'joining_fee' => 'decimal:2',
            'epos_discount_percentage' => 'decimal:2',
            'features' => 'array',
            'access_hours' => 'array',
            'auto_renew' => 'boolean',
            'minimum_contract_months' => 'integer',
            'allows_linked_gym_access' => 'boolean',
            'linked_gym_access_gym_ids' => 'array',
            'has_class_access' => 'boolean',
            'has_trainer_access' => 'boolean',
            'has_epos_discount' => 'boolean',
            'has_24_7_access' => 'boolean',
            'is_featured' => 'boolean',
            'is_active' => 'boolean',
            'is_visible' => 'boolean',
            'available_from' => 'datetime',
            'available_until' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($plan) {
            if (empty($plan->uuid)) {
                $plan->uuid = (string) Str::uuid();
            }
            if (empty($plan->slug)) {
                $plan->slug = static::uniqueSlugForGym((string) $plan->name, (int) $plan->gym_id);
            }
        });
    }

    /**
     * Slugs are unique per gym, so two plans sharing a name (or a plan reusing the
     * name of a deleted one) get a numbered slug instead of a constraint violation.
     */
    public static function uniqueSlugForGym(string $name, int $gymId): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'plan';
        }

        $taken = static::withTrashed()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where(function ($query) use ($base): void {
                $query->where('slug', $base)
                    ->orWhere('slug', 'like', $base.'-%');
            })
            ->pluck('slug')
            ->all();

        $taken = array_flip($taken);

        if (! isset($taken[$base])) {
            return $base;
        }

        $suffix = 2;
        while (isset($taken[$base.'-'.$suffix])) {
            $suffix++;
        }

        return $base.'-'.$suffix;
    }

    /**
     * The currency a gym's plans are priced in: the gym's own, the one the
     * Plans page shows prices in. GBP, the column default, when the gym has no
     * usable code on file.
     */
    public static function currencyForGym(?Gym $gym): string
    {
        return MembershipPlanCurrencySync::normalise($gym?->currency) ?? 'GBP';
    }

    /**
     * Move the gym's plans, deleted ones included, onto the gym's currency.
     * Members are charged in the plan's currency while the owner sees prices
     * in the gym's, so the two must not drift apart when the gym changes
     * currency. Plans that members still pay on in their old currency stay
     * as they are, for manual review: see MembershipPlanCurrencySync.
     *
     * The plans are looked for in the gym's own database, not on the current
     * connection, which belongs to whichever gym is open (none for an admin
     * edit or a change arriving from the admin node).
     *
     * @return array{moved: list<int>, held: list<int>, live: array<string, array<string, int>>, renewals: array<string, array<string, int>>}
     */
    public static function followGymCurrency(Gym $gym): array
    {
        // The admin node only keeps a directory entry for a gym hosted
        // elsewhere. The hosting node moves the plans when the change reaches
        // it, so there is nothing to do here.
        if (MembershipPlanCurrencySync::gymIsHostedOnAnotherNode($gym)) {
            return ['moved' => [], 'held' => [], 'live' => [], 'renewals' => []];
        }

        return MembershipPlanCurrencySync::alignForGym($gym, 'gym_currency_changed');
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Whether anyone is on this plan now, or signed up and waiting to start.
     *
     * A membership with no contract end date of its own takes its term from
     * the plan, so a plan with members on it cannot be made a contract: they
     * would be held to a term they never agreed to, and the long-standing
     * ones ended at their next due date.
     */
    public function hasCurrentMembers(): bool
    {
        return $this->memberships()
            ->whereIn('status', [
                Membership::STATUS_PENDING,
                Membership::STATUS_ACTIVE,
                Membership::STATUS_PAUSED,
                Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
            ])
            ->exists();
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeVisible($query)
    {
        return $query->where('is_visible', true);
    }

    public function scopeAvailable($query)
    {
        return $query->active()
                     ->visible()
                     ->where(function ($q) {
                         $q->whereNull('available_from')
                           ->orWhere('available_from', '<=', now());
                     })
                     ->where(function ($q) {
                         $q->whereNull('available_until')
                           ->orWhere('available_until', '>=', now());
                     });
    }

    /**
     * Determine if this plan is currently available for new sign-ups.
     *
     * This mirrors the scopeAvailable() criteria but operates on a single
     * instance so service-layer code can perform simple boolean checks
     * (e.g., MembershipService::createMembership) without re-querying.
     */
    public function isAvailable(): bool
    {
        return $this->is_visible && $this->canBeGivenToMembers();
    }

    /**
     * Whether a member can be put on this plan now: it is Active, inside its
     * on-sale dates and has room.
     *
     * "Show on your website" (is_visible) is left out on purpose. It decides
     * which plans the website, kiosk and till list for the public, and those
     * lists filter on it themselves. Staff forms list every Active plan, so
     * refusing a hidden one here meant a staff rate or legacy plan was
     * offered on every form and could not be sold anywhere.
     */
    public function canBeGivenToMembers(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $now = now();

        if ($this->available_from && $this->available_from->gt($now)) {
            return false;
        }

        if ($this->available_until && $this->available_until->lt($now)) {
            return false;
        }

        return $this->hasCapacity();
    }

    public function getFormattedPriceAttribute(): string
    {
        return $this->formatCurrencyAmount((float) $this->price);
    }

    public function getBillingDescriptionAttribute(): string
    {
        $interval = $this->billing_interval > 1 ? "{$this->billing_interval} " : '';
        $normalized = self::normalizeBillingPeriod((string) $this->billing_period);
        $period = $normalized === 'per_session'
            ? 'one-off'
            : str_replace('_', ' ', (string) $normalized);

        return "{$interval}{$period}";
    }

    public function getCommitmentTypeAttribute(?string $value): string
    {
        $normalizedBillingPeriod = self::normalizeBillingPeriod((string) ($this->attributes['billing_period'] ?? $this->billing_period ?? ''));
        if ($normalizedBillingPeriod === 'per_session') {
            return self::COMMITMENT_ONE_OFF;
        }

        return self::normalizeCommitmentType($value);
    }

    public function isContract(): bool
    {
        return $this->commitment_type === self::COMMITMENT_CONTRACT;
    }

    public function isOneOff(): bool
    {
        return $this->commitment_type === self::COMMITMENT_ONE_OFF;
    }

    public function effectiveMinimumContractMonths(): int
    {
        if (!$this->isContract()) {
            return 0;
        }

        $months = (int) ($this->minimum_contract_months ?? 0);

        return $months > 0 ? $months : 12;
    }

    public function getContractEndBehaviourAttribute(?string $value): string
    {
        return self::normalizeContractEndBehaviour($value);
    }

    public function getRenewalCollectionAttribute(?string $value): string
    {
        return self::normalizeRenewalCollection($value);
    }

    public function getAudienceAttribute(?string $value): string
    {
        return self::normalizeAudience($value);
    }

    /** Whether the plan is only sold to women, or only to men. */
    public function isGendered(): bool
    {
        return $this->audience !== self::AUDIENCE_ANYONE;
    }

    /** What the plan's audience is called on screen. */
    public function audienceLabel(): string
    {
        return match ($this->audience) {
            self::AUDIENCE_WOMEN => 'Women only',
            self::AUDIENCE_MEN => 'Men only',
            default => 'Anyone',
        };
    }

    /**
     * A contract that carries on month to month once its minimum term is up.
     */
    public function rollsOnAfterContract(): bool
    {
        return $this->isContract() && $this->contract_end_behaviour === self::CONTRACT_END_ROLL_MONTHLY;
    }

    /**
     * A contract that stops (and stops charging) once its minimum term is up.
     */
    public function endsAfterContract(): bool
    {
        return $this->isContract() && $this->contract_end_behaviour === self::CONTRACT_END_END;
    }

    /**
     * Rolling plans where the member picks between automatic renewal and
     * paying at the gym. Contracts and one-off plans never offer the choice.
     */
    public function memberChoosesRenewal(): bool
    {
        return !$this->isContract()
            && !$this->isOneOff()
            && $this->renewal_collection === self::RENEWAL_COLLECTION_MEMBER_CHOICE;
    }

    /**
     * Every membership on this plan is collected automatically (card or
     * Direct Debit): contracts always, and rolling plans set that way.
     */
    public function forcesAutomaticRenewal(): bool
    {
        if ($this->isOneOff()) {
            return false;
        }

        return $this->isContract() || $this->renewal_collection === self::RENEWAL_COLLECTION_AUTOMATIC;
    }

    /**
     * Every membership on this plan is paid at the gym when the period is up.
     */
    public function forcesPayAtGym(): bool
    {
        return !$this->isContract()
            && !$this->isOneOff()
            && $this->renewal_collection === self::RENEWAL_COLLECTION_AT_GYM;
    }

    /**
     * Whether the plan is charged without the member present (a contract, or
     * an "always automatic" rolling plan), so it needs a card or Direct Debit
     * provider connected to be sold at all.
     */
    public function needsAutomaticPayments(): bool
    {
        return $this->forcesAutomaticRenewal();
    }

    /**
     * A cash-only gym cannot sell a plan it has no way of charging.
     */
    public function canBeSoldBy(?Gym $gym): bool
    {
        if (!$this->needsAutomaticPayments()) {
            return true;
        }

        return $gym !== null && $gym->takesAutomaticPayments();
    }

    /**
     * Plans the gym is able to sell: everything, or, for a gym with neither
     * Stripe nor GoCardless connected, only the plans paid at the gym.
     */
    public function scopeSellableBy($query, Gym $gym)
    {
        if ($gym->takesAutomaticPayments()) {
            return $query;
        }

        return $query->where(function ($q) {
            $q->where('commitment_type', '!=', self::COMMITMENT_CONTRACT)
                ->where(function ($inner) {
                    $inner->whereNull('renewal_collection')
                        ->orWhere('renewal_collection', '!=', self::RENEWAL_COLLECTION_AUTOMATIC)
                        ->orWhere('commitment_type', self::COMMITMENT_ONE_OFF);
                });
        });
    }

    /**
     * The plans someone of this gender may buy: the ones open to anyone, plus
     * the ones for them.
     *
     * A gym that has not recorded the member's gender gets the whole list
     * back. Hiding plans from someone we cannot place would leave them with
     * nothing to buy, and most members signed up before the gym had a reason
     * to ask. The kiosk asks the question instead of guessing.
     */
    public function scopeForGender($query, ?string $gender)
    {
        $audience = self::audienceForGender($gender);

        if ($audience === null) {
            return $query;
        }

        return $query->where(function ($q) use ($audience) {
            $q->whereIn('audience', [self::AUDIENCE_ANYONE, $audience])
                ->orWhereNull('audience');
        });
    }

    /**
     * Whether this plan may be sold to someone of this gender.
     *
     * The single-instance mirror of scopeForGender(), so the service layer can
     * check one plan without re-querying. Same rule: an unrecorded gender
     * blocks nothing.
     */
    public function matchesGender(?string $gender): bool
    {
        if (! $this->isGendered()) {
            return true;
        }

        $audience = self::audienceForGender($gender);

        return $audience === null || $audience === $this->audience;
    }

    /**
     * Whether a new membership on this plan starts on automatic renewal.
     * Where the member gets to choose, the plan's own auto-renew flag is the
     * starting point until they say otherwise.
     */
    public function defaultAutoRenewForNewMembership(): bool
    {
        if ($this->isOneOff()) {
            return false;
        }

        if ($this->forcesAutomaticRenewal()) {
            return true;
        }

        if ($this->forcesPayAtGym()) {
            return false;
        }

        return (bool) $this->auto_renew;
    }

    public function getFeatureHighlightsAttribute(): array
    {
        $features = [];

        if ($this->has_class_access) {
            $classLimit = (int) ($this->class_bookings_per_period ?? 0);
            $features[] = $classLimit > 0
                ? "Class access ({$classLimit} per period)"
                : 'Class access';
        }

        $visitLimit = (int) ($this->visit_limit_per_period ?? 0);
        if ($visitLimit > 0) {
            $features[] = "{$visitLimit} visits per period";
        }

        if ($this->has_24_7_access) {
            $features[] = '24/7 access';
        }

        if ($this->has_trainer_access) {
            $trainerLimit = (int) ($this->trainer_sessions_per_period ?? 0);
            $features[] = $trainerLimit > 0
                ? "{$trainerLimit} trainer sessions per period"
                : 'Trainer access';
        }

        if ($this->has_epos_discount && (float) ($this->epos_discount_percentage ?? 0) > 0) {
            $discount = rtrim(rtrim(number_format((float) $this->epos_discount_percentage, 2), '0'), '.');
            $features[] = "{$discount}% shop discount";
        }

        if ($this->allows_linked_gym_access) {
            $features[] = 'Access at linked gyms';
        }

        return $features;
    }

    public function getPaymentTermsAttribute(): array
    {
        $terms = [];
        $billingDescription = strtolower(trim((string) $this->billing_description));

        if ($billingDescription === 'one-off') {
            $terms[] = 'One-off payment';
        } elseif ($billingDescription !== '') {
            $terms[] = $this->auto_renew
                ? 'Billed every ' . $billingDescription
                : 'Fixed ' . $billingDescription . ' term';
        }

        $joiningFee = (float) ($this->joining_fee ?? 0);
        if ($joiningFee > 0) {
            $terms[] = 'Joining fee ' . $this->formatCurrencyAmount($joiningFee) . ' (one-time)';
        }

        if ($this->isContract()) {
            $terms[] = 'Minimum ' . $this->effectiveMinimumContractMonths() . '-month contract';
            $terms[] = $this->rollsOnAfterContract()
                ? 'Carries on month to month after the contract'
                : 'Ends when the contract is up';
        } elseif ($this->isOneOff()) {
            $terms[] = 'One-off membership';
        } else {
            $terms[] = 'Rolling membership (cancel anytime)';
            if ($this->forcesPayAtGym()) {
                $terms[] = 'Paid at the gym each period';
            } elseif ($this->forcesAutomaticRenewal()) {
                $terms[] = 'Paid automatically each period';
            }
        }

        return $terms;
    }

    /**
     * The period a charge on $anchor pays for: [start of day, inclusive end].
     * Weekly, monthly, quarterly, six-monthly and yearly plans all land on the
     * same day next period, with month-end overflow held back (31 Jan → 28 Feb).
     *
     * Pass the membership's billing day to get that day back after a short
     * month. Without it a member who joined on the 31st is cut to the 28th in
     * February and stays on the 28th for good, and a 12-month contract then
     * takes a 13th payment a few days before it ends.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function billingPeriodWindow(Carbon $anchor, ?int $billingDay = null): array
    {
        $start = $anchor->copy()->startOfDay();
        $interval = max(1, (int) ($this->billing_interval ?? 1));
        $period = self::normalizeBillingPeriod((string) ($this->billing_period ?? 'monthly')) ?? 'monthly';

        $nextStart = match ($period) {
            'daily' => $start->copy()->addDays($interval),
            'weekly' => $start->copy()->addWeeks($interval),
            'quarterly' => $start->copy()->addMonthsNoOverflow(3 * $interval),
            'bi_annual' => $start->copy()->addMonthsNoOverflow(6 * $interval),
            'yearly' => $start->copy()->addYearsNoOverflow($interval),
            'per_session' => $start->copy()->addDay(),
            default => $start->copy()->addMonthsNoOverflow($interval),
        };

        // Only a due date that a short month cut back (the last day of its
        // month, before the billing day) moves back up. Any other date was
        // put there on purpose (a pause, a plan change) and is left alone.
        // The period only ever gets longer, so nobody is charged early.
        if (
            $billingDay !== null
            && $this->billsByCalendarMonth()
            && $start->day === $start->daysInMonth
            && $billingDay > $start->day
        ) {
            $nextStart->day(min($billingDay, $nextStart->daysInMonth));
        }

        return [$start, $nextStart->copy()->subDay()->endOfDay()];
    }

    /**
     * The date a due date stands for once the billing day is put back, when a
     * short month cut it to the 28th, 29th or 30th: 28 Jan for a member who
     * pays on the 31st stands for 31 Jan. Any other date, and any plan not
     * billed by the month, is returned as it is.
     */
    public function dueDateOnBillingDay(Carbon $dueDate, ?int $billingDay): Carbon
    {
        $due = $dueDate->copy()->startOfDay();

        if (!$this->billsByCalendarMonth() || $billingDay === null || $billingDay <= $due->day || $due->day < 28) {
            return $due;
        }

        return $due->day(min($billingDay, $due->daysInMonth));
    }

    /**
     * Whether a contract on this plan that ends at its term on $contractEnd
     * owes nothing for a period that starts on $due.
     *
     * - Put back on the billing day, $due is on or after the contract end.
     *   A short month moves a member who pays on the 31st to the 28th, so
     *   28 Jan stands for 31 Jan, the day the contract ends.
     * - Or $due is the day before the contract end, on a plan billed by the
     *   week or longer. That day comes from time zones, not from a period
     *   owed. A website sign-up is dated in UTC, and each card renewal is
     *   dated in the gym's zone. For a gym west of UTC the last renewal then
     *   falls on the gym's day before the contract end. A whole period is
     *   not charged for one day.
     */
    public function contractOwesNothingFrom(Carbon $due, Carbon $contractEnd, ?int $billingDay): bool
    {
        if (!$this->endsAfterContract()) {
            return false;
        }

        $due = $due->copy()->startOfDay();
        $end = $contractEnd->copy()->startOfDay();
        if ($this->dueDateOnBillingDay($due, $billingDay)->gte($end)) {
            return true;
        }

        $period = self::normalizeBillingPeriod((string) ($this->billing_period ?? 'monthly')) ?? 'monthly';

        return !in_array($period, ['daily', 'per_session'], true)
            && $due->copy()->addDay()->gte($end);
    }

    /**
     * The day of the month a membership is billed on: the one saved at
     * sign-up, or the day it started where none was saved (memberships made
     * by the Direct Debit sign-up never saved one).
     */
    public static function billingDayFor(Membership $membership): ?int
    {
        $day = (int) ($membership->billing_day ?? 0);
        if ($day >= 1 && $day <= 31) {
            return $day;
        }

        return $membership->start_date instanceof \DateTimeInterface
            ? (int) $membership->start_date->format('j')
            : null;
    }

    /** Monthly, quarterly, six-monthly and yearly plans: the ones a short month can cut. */
    private function billsByCalendarMonth(): bool
    {
        $period = self::normalizeBillingPeriod((string) ($this->billing_period ?? 'monthly')) ?? 'monthly';

        return !in_array($period, ['daily', 'weekly', 'per_session'], true);
    }

    public function contractMinimumEndDate(?\DateTimeInterface $startDate): ?Carbon
    {
        if (!$this->isContract() || !$startDate) {
            return null;
        }

        $months = $this->effectiveMinimumContractMonths();
        if ($months <= 0) {
            return null;
        }

        // Callers pass either Carbon flavour (or a plain DateTime); answer
        // in the framework's own so the date casts line up.
        return Carbon::instance($startDate)->startOfDay()->addMonthsNoOverflow($months);
    }

    private function formatCurrencyAmount(float $amount): string
    {
        $currency = strtoupper(trim((string) ($this->currency ?? 'GBP')));
        $formatted = number_format($amount, 2);

        return $currency === 'GBP'
            ? '£' . $formatted
            : $currency . ' ' . $formatted;
    }

    public function hasCapacity(): bool
    {
        if ($this->max_members === null) {
            return true;
        }
        return $this->current_member_count < $this->max_members;
    }

    public function incrementMemberCount(): void
    {
        $this->increment('current_member_count');
    }

    public function decrementMemberCount(): void
    {
        $this->decrement('current_member_count');
    }
}
