<?php

namespace App\Models;

use App\Notifications\BrandedResetPasswordNotification;
use App\Services\BiometricService;
use App\Services\MemberNumberGenerator;
use App\Support\MemberFilePaths;
use App\Support\SmsPhoneNumber;
use App\Support\TenantHostContext;
use App\Traits\Auditable;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes, Auditable, BelongsToGym;

    public const ACCOUNT_STATUS_ACTIVE = 'active';
    public const ACCOUNT_STATUS_PRE_ONBOARDING = 'pre_onboarding';
    public const ACCOUNT_STATUS_ONBOARDING = 'onboarding';
    public const ACCOUNT_STATUS_ACTIVE_TRIAL = 'active_trial';

    public const ROLE_SOFTWARE_ADMIN = 'software_admin';
    public const ROLE_GYM_OWNER = 'gym_owner';
    public const ROLE_GYM_MANAGER = 'gym_admin';
    public const ROLE_GYM_FRONT_DESK = 'gym_front_desk';
    public const ROLE_GYM_COACH = 'gym_trainer';
    public const ROLE_MEMBER = 'member';

    /**
     * Dashboard role capabilities used for UI and route gating in the staff portal.
     *
     * @var array<string, array<int, string>>
     */
    private const DASHBOARD_ROLE_CAPABILITIES = [
        self::ROLE_GYM_OWNER => ['*'],
        self::ROLE_GYM_MANAGER => [
            'dashboard.view',
            'members.view',
            'members.manage',
            'classes.manage',
            'finance.view',
            'finance.process',
            'reports.view',
            'support.manage',
            'settings.view',
            'settings.manage',
            'website.manage',
            'kiosk.manage',
        ],
        self::ROLE_GYM_FRONT_DESK => [
            'dashboard.view',
            'members.view',
            'members.manage',
            'finance.view',
            'finance.process',
            'support.manage',
            'kiosk.manage',
        ],
        self::ROLE_GYM_COACH => [
            'dashboard.view',
            'members.view',
            'classes.manage',
        ],
    ];

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'gym_id',
        'trainer_id',
        'is_pt_trainee',
        'uuid',
        'name',
        'first_name',
        'last_name',
        'email',
        'email_verified_at',
        'registration_email_otp_verified_at',
        'password',
        'must_change_password',
        'role',
        'account_status',
        'phone',
        'phone_verified_at',
        'sms_consent_given_at',
        'sms_opted_out_at',
        'date_of_birth',
        'gender',
        'is_student',
        'avatar_path',
        'photo_path',
        'photo_captured_at',
        'address_line_1',
        'address_line_2',
        'city',
        'county',
        'postcode',
        'country',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relationship',
        'member_number',
        'pin_code',
        'biometric_template',
        'fingerprint_id',
        'fingerprint_enrolled_at',
        'has_biometric_enrolled',
        'medical_conditions',
        'notes',
        'trainer_bio',
        'trainer_specializations',
        'trainer_hourly_rate',
        'notification_preferences',
        'preferred_language',
        'timezone',
        'is_active',
        'approved_at',
        'approved_by',
        'onboarding_checkout_completed_at',
        'onboarding_completed_at',
        'stripe_setup_intent_id',
        'stripe_payment_method_id',
        'last_login_at',
        'last_check_in_at',
        'last_login_ip',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_enabled',
    ];

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin_code',
        // A till PIN is only 4 to 6 digits, so its hash is quick to crack if
        // it ever leaves the server in a JSON payload.
        'till_pin_hash',
        'biometric_template',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'registration_email_otp_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'date_of_birth' => 'date',
            'phone_verified_at' => 'datetime',
            'sms_consent_given_at' => 'datetime',
            'sms_opted_out_at' => 'datetime',
            'fingerprint_enrolled_at' => 'datetime',
            'has_biometric_enrolled' => 'boolean',
            'is_pt_trainee' => 'boolean',
            'medical_conditions' => 'array',
            'trainer_specializations' => 'array',
            'trainer_hourly_rate' => 'decimal:2',
            'notification_preferences' => 'array',
            'is_active' => 'boolean',
            'is_student' => 'boolean',
            'approved_at' => 'datetime',
            'approved_by' => 'integer',
            'onboarding_checkout_completed_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'last_check_in_at' => 'datetime',
            'photo_captured_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_enabled' => 'boolean',
            'desk_hold_at' => 'datetime',
        ];
    }

    /**
     * Users are stored in the central/shared DB even in multi_db mode.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    /**
     * Users should be scoped to the active gym only (not the full shared dataset).
     */
    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (User $user) {
            if (empty($user->uuid)) {
                $user->uuid = (string) Str::uuid();
            }
            if ($user->role === 'member' && empty($user->member_number)) {
                $user->member_number = static::generateMemberNumber($user->gym_id);
            }
            // Auto-generate PIN for gym users (members)
            if ($user->role === 'member' && empty($user->pin_code)) {
                $user->pin_code = static::encodePinForStorage(static::generateUniquePin($user->gym_id));
            }

            // Members should never require admin approval.
            if ($user->role === 'member' && $user->approved_at === null) {
                $user->approved_at = now();
            }

            // Members are active by default (they are created by gym staff / kiosk flows).
            if ($user->role === 'member' && $user->is_active === null) {
                $user->is_active = true;
            }

            if (empty($user->account_status)) {
                $user->account_status = match ($user->role) {
                    'gym_owner' => $user->approved_at === null
                        ? self::ACCOUNT_STATUS_PRE_ONBOARDING
                        : self::ACCOUNT_STATUS_ACTIVE,
                    default => self::ACCOUNT_STATUS_ACTIVE,
                };
            }

            if (empty($user->name)) {
                if ($user->first_name || $user->last_name) {
                    $user->name = trim(sprintf('%s %s', (string) $user->first_name, (string) $user->last_name));
                } elseif (!empty($user->email)) {
                    $user->name = $user->email;
                } else {
                    $user->name = 'Member';
                }
            }
        });

        static::updating(function (User $user) {
            // A new number has not been verified. The member portal, the staff
            // API, profile settings and the kiosk all save phone numbers, and
            // only the staff edit page used to clear the mark, so a member
            // could point the gym's paid texts at any number. The same number
            // written another way keeps its mark: with spaces, or 07700 900123
            // for +44 7700 900123 in a UK gym.
            if ($user->isDirty('phone')
                && ! $user->isDirty('phone_verified_at')
                && $user->phone_verified_at !== null) {
                $before = $user->getOriginal('phone');
                if (SmsPhoneNumber::sameNumber($before, $user->phone)) {
                    return;
                }

                $region = SmsPhoneNumber::needsRegion($before) || SmsPhoneNumber::needsRegion($user->phone)
                    ? $user->smsPhoneRegion()
                    : null;

                if (! SmsPhoneNumber::sameNumber($before, $user->phone, $region)) {
                    $user->phone_verified_at = null;
                }
            }
        });

        static::deleting(function (User $user) {
            // Users are soft-deleted, which means the DB row remains.
            // Ensure fingerprint templates/IDs do not linger for deleted members.
            if ($user->isMember()) {
                app(BiometricService::class)->deleteEnrollment($user);
            }
        });
    }

    // ==================
    // RELATIONSHIPS
    // ==================

    /**
     * Get the gym this user belongs to.
     */
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    /**
     * The gym's country, used to read a phone number typed without a
     * country code, such as 07700 900123 in a UK gym. Null when unknown.
     */
    public function smsPhoneRegion(): ?string
    {
        $gym = $this->relationLoaded('gym')
            ? $this->gym
            : ($this->gym_id ? Gym::query()->withoutGlobalScopes()->find($this->gym_id) : null);

        $country = $gym instanceof Gym ? trim((string) $gym->country) : '';

        return $country !== '' ? $country : null;
    }

    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class, 'owner_user_id');
    }

    /**
     * Get user's memberships.
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * Get user's active membership.
     */
    public function activeMembership(): HasOne
    {
        return $this->hasOne(Membership::class)
                    ->where('status', 'active')
                    ->orderByDesc('start_date')
                    ->orderByDesc('id');
    }

    /**
     * Get user's latest membership regardless of status.
     */
    public function latestMembership(): HasOne
    {
        return $this->hasOne(Membership::class)
            ->orderByDesc('start_date')
            ->orderByDesc('id');
    }

    /**
     * Get user's class bookings.
     */
    public function classBookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    /**
     * Get user's check-ins.
     */
    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    /**
     * Get user's transactions (as customer).
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Get user's payments.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Get user's feedback submissions.
     */
    public function feedback(): HasMany
    {
        return $this->hasMany(Feedback::class);
    }

    /**
     * Get support tickets opened by this user.
     */
    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'created_by');
    }

    /**
     * Get support cases requested by this user.
     */
    public function requestedSupportCases(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'requester_user_id');
    }

    /**
     * Get support ticket messages authored by this user.
     */
    public function supportTicketMessages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class);
    }

    /**
     * Get classes taught by this trainer.
     */
    public function taughtSchedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class, 'trainer_id');
    }

    /**
     * Get the trainer for this PT trainee.
     */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trainer_id');
    }

    /**
     * Get trainees for this trainer.
     */
    public function trainees(): HasMany
    {
        return $this->hasMany(User::class, 'trainer_id');
    }

    /**
     * Get login attempts for this user.
     */
    public function loginAttempts(): HasMany
    {
        return $this->hasMany(LoginAttempt::class);
    }

    /**
     * Get audit logs for this user.
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    /**
     * Get WebAuthn / Windows Hello credentials registered for this user.
     */
    public function webauthnCredentials(): HasMany
    {
        return $this->hasMany(WebAuthnCredential::class);
    }

    // ==================
    // SCOPES
    // ==================

    /**
     * Scope to active users.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to users awaiting approval.
     */
    public function scopeAwaitingApproval($query)
    {
        return $query->whereNull('approved_at');
    }

    /**
     * Scope to users by account lifecycle status.
     */
    public function scopeWithAccountStatus($query, string $status)
    {
        return $query->where('account_status', $status);
    }

    /**
     * Scope to users by role.
     */
    public function scopeRole($query, string $role)
    {
        return $query->where('role', $role);
    }

    /**
     * Scope to members.
     */
    public function scopeMembers($query)
    {
        return $query->where('role', self::ROLE_MEMBER);
    }

    /**
     * Scope to trainers.
     */
    public function scopeTrainers($query)
    {
        return $query->where('role', self::ROLE_GYM_COACH);
    }

    /**
     * Scope to gym owners.
     */
    public function scopeOwners($query)
    {
        return $query->where('role', self::ROLE_GYM_OWNER);
    }

    /**
     * Scope to users with biometric enrolled.
     */
    public function scopeWithBiometric($query)
    {
        return $query->where('has_biometric_enrolled', true);
    }

    /**
     * Scope to PT trainees.
     */
    public function scopePtTrainees($query)
    {
        return $query->where('is_pt_trainee', true);
    }

    /**
     * Scope to trainees of a specific trainer.
     */
    public function scopeOfTrainer($query, int $trainerId)
    {
        return $query->where('trainer_id', $trainerId);
    }

    // ==================
    // ACCESSORS
    // ==================

    /**
     * Get full name.
     */
    public function getFullNameAttribute(): string
    {
        $first = is_string($this->first_name) ? trim($this->first_name) : '';
        $last = is_string($this->last_name) ? trim($this->last_name) : '';
        $full = trim("{$first} {$last}");
        if ($full !== '') {
            return $full;
        }

        $name = is_string($this->name) ? trim($this->name) : '';
        if ($name !== '') {
            return $name;
        }

        $email = is_string($this->email) ? trim($this->email) : '';
        if ($email !== '') {
            return $email;
        }

        if ($this->id !== null) {
            return "User #{$this->id}";
        }

        return 'User';
    }

    /**
     * Get the avatar URL.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar_path ? asset('storage/' . $this->avatar_path) : null;
    }

    /**
     * Get display role.
     */
    public function getRoleDisplayAttribute(): string
    {
        return self::roleLabel((string) $this->role);
    }

    /**
     * Display name for a role key, without needing a user instance.
     */
    public static function roleLabel(string $role): string
    {
        return match($role) {
            self::ROLE_SOFTWARE_ADMIN => 'Software Admin',
            self::ROLE_GYM_OWNER => 'Gym Owner',
            self::ROLE_GYM_MANAGER => 'Manager',
            self::ROLE_GYM_FRONT_DESK => 'Front Desk',
            self::ROLE_GYM_COACH => 'Coach',
            self::ROLE_MEMBER => 'Member',
            default => ucfirst($role),
        };
    }

    /**
     * A gender as the gym's member form and the member portal offer it:
     * "Male", "Female", or null. The platform admin stores lowercase
     * "male"/"female"/"other", and those two forms have no option for
     * anything but the first two.
     */
    public static function formGender(?string $gender): ?string
    {
        return match (MembershipPlan::audienceForGender($gender)) {
            MembershipPlan::AUDIENCE_WOMEN => 'Female',
            MembershipPlan::AUDIENCE_MEN => 'Male',
            default => null,
        };
    }

    /**
     * Whether a gender is recorded that those forms cannot show. They show it
     * as blank and post blank back, which must not wipe it.
     */
    public function hasGenderOutsideForms(): bool
    {
        return trim((string) $this->gender) !== '' && self::formGender($this->gender) === null;
    }

    /**
     * Staff roles shown in owner-managed staff settings.
     *
     * @return array<string, string>
     */
    public static function ownerAssignableStaffRoles(): array
    {
        return [
            self::ROLE_GYM_MANAGER => 'Manager',
            self::ROLE_GYM_FRONT_DESK => 'Front Desk',
            self::ROLE_GYM_COACH => 'Coach',
        ];
    }

    /**
     * Get age from date of birth.
     */
    public function getAgeAttribute(): ?int
    {
        return $this->date_of_birth?->age;
    }

    /**
     * Get full address.
     */
    public function getFullAddressAttribute(): string
    {
        $parts = array_filter([
            $this->address_line_1,
            $this->address_line_2,
            $this->city,
            $this->county,
            $this->postcode,
            $this->country,
        ]);

        return implode(', ', $parts);
    }

    /**
     * Get the photo URL.
     */
    public function getPhotoUrlAttribute(): ?string
    {
        if ($this->getKey() === null) {
            return null;
        }

        // photo_path can come from a CSV import. Only a path in this gym's
        // member photo folder counts, never another gym's file.
        $path = MemberFilePaths::memberPhoto(is_string($this->photo_path) ? $this->photo_path : null, $this->gym_id);
        if ($path === null) {
            return null;
        }

        if (!Storage::disk('local')->exists($path)) {
            return null;
        }

        return route('members.photo', ['member' => $this->getKey()]);
    }

    /**
     * Check if user has 2FA enabled.
     */
    public function getHasTwoFactorAttribute(): bool
    {
        return $this->two_factor_enabled && $this->two_factor_confirmed_at !== null;
    }

    // ==================
    // ROLE CHECKS
    // ==================

    /**
     * Check if user is a software admin.
     */
    public function isSoftwareAdmin(): bool
    {
        return $this->role === self::ROLE_SOFTWARE_ADMIN;
    }

    /**
     * Check if user is a gym owner.
     */
    public function isGymOwner(): bool
    {
        return $this->role === self::ROLE_GYM_OWNER;
    }

    public function isGymAdmin(): bool
    {
        return $this->role === self::ROLE_GYM_MANAGER;
    }

    public function isFrontDesk(): bool
    {
        return $this->role === self::ROLE_GYM_FRONT_DESK;
    }

    /**
     * Check if user is a trainer.
     */
    public function isTrainer(): bool
    {
        return $this->role === self::ROLE_GYM_COACH;
    }

    /**
     * Check if user is a member.
     */
    public function isMember(): bool
    {
        return $this->role === self::ROLE_MEMBER;
    }

    /**
     * Check if user is staff (owner or trainer).
     */
    public function isStaff(): bool
    {
        return in_array($this->role, [
            self::ROLE_GYM_OWNER,
            self::ROLE_GYM_MANAGER,
            self::ROLE_GYM_FRONT_DESK,
            self::ROLE_GYM_COACH,
        ], true);
    }

    /**
     * Check if user can manage the gym.
     */
    public function canManageGym(): bool
    {
        return in_array($this->role, [self::ROLE_SOFTWARE_ADMIN, self::ROLE_GYM_OWNER], true);
    }

    public function hasDashboardCapability(string $capability): bool
    {
        if ($this->isSoftwareAdmin()) {
            return true;
        }

        $capabilities = self::dashboardCapabilitiesForRole((string) $this->role);

        return in_array('*', $capabilities, true) || in_array($capability, $capabilities, true);
    }

    /**
     * The dashboard capabilities a role carries. '*' means every capability.
     *
     * @return array<int, string>
     */
    public static function dashboardCapabilitiesForRole(string $role): array
    {
        return self::DASHBOARD_ROLE_CAPABILITIES[$role] ?? [];
    }

    /**
     * Check if the user account has been approved by a software admin.
     */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    public function isPreOnboarding(): bool
    {
        return $this->account_status === self::ACCOUNT_STATUS_PRE_ONBOARDING;
    }

    public function isOnboarding(): bool
    {
        return $this->account_status === self::ACCOUNT_STATUS_ONBOARDING;
    }

    public function isActiveTrial(): bool
    {
        return $this->account_status === self::ACCOUNT_STATUS_ACTIVE_TRIAL;
    }

    /**
     * Determine whether this user can access owner documentation pages.
     */
    public function canAccessOwnerDocs(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->isSoftwareAdmin()) {
            return true;
        }

        if (!$this->isGymOwner()) {
            return false;
        }

        $status = (string) $this->account_status;
        if ($status === '') {
            // Legacy owner records without lifecycle status are treated as active.
            return true;
        }

        return in_array($status, [
            self::ACCOUNT_STATUS_ACTIVE,
            self::ACCOUNT_STATUS_ACTIVE_TRIAL,
        ], true);
    }

    public function hasVerifiedRegistrationEmail(): bool
    {
        return $this->registration_email_otp_verified_at !== null;
    }

    public function hasVerifiedPhone(): bool
    {
        return $this->phone_verified_at !== null;
    }

    public function hasSmsConsent(): bool
    {
        return $this->sms_consent_given_at !== null;
    }

    public function hasSmsOptedOut(): bool
    {
        return $this->sms_opted_out_at !== null;
    }

    public function isSmsEligible(): bool
    {
        $phone = trim((string) $this->phone);

        return preg_match('/^\+[1-9]\d{6,14}$/', $phone) === 1
            && $this->hasVerifiedPhone()
            && $this->hasSmsConsent()
            && !$this->hasSmsOptedOut();
    }

    public function hasCompletedOnboardingCheckout(): bool
    {
        return $this->onboarding_checkout_completed_at !== null;
    }

    /**
     * Check if user is a PT trainee.
     */
    public function isPtTrainee(): bool
    {
        return $this->is_pt_trainee && $this->trainer_id !== null;
    }

    /**
     * Check if user requires 2FA.
     */
    public function requiresTwoFactor(): bool
    {
        if ($this->isSoftwareAdmin()) {
            return true; // Software admins always require 2FA
        }

        if ($this->isGymOwner() && $this->gym?->require_2fa_for_owners) {
            return true;
        }

        if ($this->isStaff() && !$this->isGymOwner() && $this->gym?->require_2fa_for_staff) {
            return true;
        }

        return $this->two_factor_enabled;
    }

    // ==================
    // MEMBERSHIP HELPERS
    // ==================

    /**
     * Check if user has active membership.
     *
     * A day pass (or other one-off plan) whose day has gone does not count,
     * though its status still says active: nothing ever marks it expired.
     * Counting it gave a one-time visitor member prices for good and blocked
     * staff and the till from selling them a new plan.
     *
     * getCurrentMembership() still returns such a pass when it is all they
     * have, so the door can tell the visitor it has run out and offer another.
     */
    public function hasActiveMembership(): bool
    {
        return $this->memberships()
            ->where('status', 'active')
            ->get()
            ->contains(fn (Membership $membership): bool => ! $membership->isLapsedOneOffPass());
    }

    /**
     * Get current membership: the active one that started last.
     *
     * A day pass whose day has gone (Membership::isLapsedOneOffPass) only
     * counts when there is nothing else. Beside a membership that is still
     * running it used to win on its later start date, and the door turned
     * the member away as overdue on the old pass.
     */
    public function getCurrentMembership(): ?Membership
    {
        $active = $this->memberships()
            ->where('status', 'active')
            ->latest('start_date')
            ->get();

        return $active->first(fn (Membership $membership): bool => ! $membership->isLapsedOneOffPass())
            ?? $active->first();
    }

    /**
     * Signed up for a membership that has not been paid for yet: pending,
     * or waiting for payment at reception.
     */
    public function hasUnpaidMembership(): bool
    {
        return $this->memberships()
            ->whereIn('status', [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT])
            ->exists();
    }

    /**
     * Override update so that legacy qr_code attributes from older flows/tests
     * do not cause SQL errors against the users table, which no longer has a
     * dedicated qr_code column. We ignore qr_code on persistence while the
     * kiosk QR flow relies on the encoded payload passed in the request body
     * instead of a stored column.
     */
    public function update(array $attributes = [], array $options = []): bool
    {
        if (array_key_exists('qr_code', $attributes)) {
            unset($attributes['qr_code']);
        }

        return parent::update($attributes, $options);
    }

    // ==================
    // AUTHENTICATION HELPERS
    // ==================

    /**
     * Verify PIN code.
     */
    public function verifyPin(string $pin): bool
    {
        return static::pinMatches($this, $pin);
    }

    /**
     * Get a revealable PIN value when storage format supports decryption.
     */
    public function getRevealedPinAttribute(): ?string
    {
        return static::decodePinFromStorage($this->pin_code);
    }

    /**
     * Set PIN code.
     */
    public function setPin(string $pin): void
    {
        $this->update(['pin_code' => static::encodePinForStorage($pin)]);
    }

    /**
     * Record login.
     */
    public function recordLogin(?string $ip = null): void
    {
        $this->update([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
        ]);
    }

    /**
     * Record check-in.
     */
    public function recordCheckIn(): void
    {
        $this->update(['last_check_in_at' => now()]);
    }

    /**
     * Is the front desk waiting to speak to this member?
     *
     * A hold placed from the monitoring station stops them at the sign-in and
     * sign-out kiosks until a member of staff clears it.
     */
    public function isHeldAtDesk(): bool
    {
        return $this->desk_hold_at !== null;
    }

    /** Hold this member at the desk from now until staff release them. */
    public function holdAtDesk(?self $staff = null, ?string $reason = null): void
    {
        $this->forceFill([
            'desk_hold_at' => now(),
            'desk_hold_by' => $staff?->id,
            'desk_hold_reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
        ])->save();
    }

    /** Let the member back through the kiosks. */
    public function releaseDeskHold(): void
    {
        if (! $this->isHeldAtDesk()) {
            return;
        }

        $this->forceFill([
            'desk_hold_at' => null,
            'desk_hold_by' => null,
            'desk_hold_reason' => null,
        ])->save();
    }

    /** Who put the hold on. */
    public function deskHoldBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'desk_hold_by');
    }

    /**
     * Resolve the regional server URL this user should sign in on.
     *
     * Returns null when:
     * - the user has no gym
     * - the gym has no server node assigned
     * - the gym is hosted on the admin node
     */
    public function regionalServerUrl(): ?string
    {
        if (!$this->gym_id) {
            return null;
        }

        $gym = $this->gym;
        if (!$gym) {
            return null;
        }

        $gym->loadMissing('serverNode');
        $node = $gym->serverNode;

        if (!$node || $node->is_admin_node) {
            return null;
        }

        $customDomain = trim((string) ($gym->custom_domain ?? ''));
        if (str_contains($customDomain, '://')) {
            $parts = parse_url($customDomain);
            $customDomain = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
        } else {
            $customDomain = preg_replace('#^https?://#i', '', $customDomain) ?? $customDomain;
            $customDomain = explode('/', $customDomain, 2)[0];
        }
        $customDomain = strtolower(trim($customDomain, '.'));
        if ($customDomain !== '') {
            return 'https://' . $customDomain;
        }

        // Prefer the gym vanity hostname when available so users are directed
        // to their own tenant URL, not the shared node hostname.
        $subdomain = strtolower(trim((string) ($gym->subdomain ?? ''), '.'));
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.'));
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://' . $subdomain . '.' . $baseDomain;
        }

        if (!is_string($node->url) || trim($node->url) === '') {
            return null;
        }

        return rtrim($node->url, '/');
    }

    /**
     * Send the password reset notification with branded HTML.
     */
    public function sendPasswordResetNotification($token): void
    {
        $surface = request()?->input('surface', request()?->query('surface', ''));
        $surface = is_string($surface) ? $surface : null;

        $this->notify(new BrandedResetPasswordNotification(
            (string) $token,
            $surface,
            $this->passwordResetRootUrl(),
            is_string($this->uuid) && $this->uuid !== '' ? $this->uuid : null,
        ));
    }

    /**
     * The origin the reset link should open on. The mail is rendered later by
     * the queue worker, which only knows APP_URL (the platform host), so the
     * host has to be chosen now. Members can only sign in on their gym's own
     * host, so a member link built on the platform host ends on a 404.
     */
    protected function passwordResetRootUrl(): ?string
    {
        $request = request();
        $hostContext = app()->bound(TenantHostContext::class) ? app(TenantHostContext::class) : null;

        if ($request !== null
            && $hostContext instanceof TenantHostContext
            && $hostContext->isTenantHost()
            && (int) $hostContext->gym?->id === (int) $this->gym_id) {
            return $request->root();
        }

        if ($this->role === self::ROLE_MEMBER && $this->gym instanceof Gym) {
            return $this->gym->tenantBaseUrl();
        }

        return null;
    }

    /**
     * Pick the one account a password reset is for.
     *
     * Several accounts can share an email (a member at one gym who owns
     * another, or a member of two gyms), and reset tokens are stored per
     * email, so the email alone cannot say which account to change. The link
     * we email names the account; without that (an older link, or the
     * forgot-password form) we prefer the gym whose host the request is on,
     * then the account type of the sign-in page the person came from.
     */
    public static function passwordResetAccount(
        string $email,
        ?string $accountUuid = null,
        ?string $surface = null,
        ?int $tenantGymId = null,
    ): ?self {
        $candidates = static::authCandidatesByEmail($email)->get();

        $accountUuid = trim((string) $accountUuid);
        if ($accountUuid !== '') {
            // A link names its account. If that account no longer has this
            // email, refuse rather than guess and change someone else's password.
            return $candidates->first(fn (self $user): bool => (string) $user->uuid === $accountUuid);
        }

        $matchesSurface = static fn (self $user): bool => match ((string) $surface) {
            'member' => $user->role === self::ROLE_MEMBER,
            'gym' => !in_array($user->role, [self::ROLE_MEMBER, self::ROLE_SOFTWARE_ADMIN], true),
            'admin' => $user->role === self::ROLE_SOFTWARE_ADMIN,
            default => true,
        };

        // Stable sort: best match first, then the usual sign-in order.
        return $candidates
            ->values()
            ->sortBy(fn (self $user, int $index): array => [
                $tenantGymId !== null && (int) $user->gym_id !== $tenantGymId ? 1 : 0,
                $matchesSurface($user) ? 0 : 1,
                $index,
            ])
            ->first();
    }

    // ==================
    // STATIC METHODS
    // ==================

    /**
     * Resolve login candidates for an email in a deterministic order.
     */
    public static function authCandidatesByEmail(string $email, ?int $preferredGymId = null): Builder
    {
        $normalizedEmail = mb_strtolower(trim($email));

        return static::orderAuthCandidates(
            static::query()->where('email', $normalizedEmail),
            $preferredGymId
        );
    }

    /**
     * The order sign-in tries same-email accounts in. With a preferred gym
     * (the gym whose site the person is signing in on) that gym's accounts
     * come first, so someone with an account at two gyms gets the right one
     * even when both use the same password.
     */
    public static function orderAuthCandidates(Builder $query, ?int $preferredGymId = null): Builder
    {
        if ($preferredGymId !== null) {
            $query->orderByRaw('CASE WHEN gym_id = ? THEN 0 ELSE 1 END', [$preferredGymId]);
        }

        return $query
            ->orderByRaw(
                "CASE role
                    WHEN 'software_admin' THEN 1
                    WHEN 'gym_owner' THEN 2
                    WHEN 'gym_admin' THEN 3
                    WHEN 'gym_front_desk' THEN 4
                    WHEN 'gym_trainer' THEN 5
                    WHEN 'member' THEN 6
                    ELSE 7
                END"
            )
            ->orderByDesc('is_active')
            ->orderBy('id');
    }

    /**
     * Find the first user for an email whose stored password hash matches.
     */
    public static function findPasswordMatchByEmail(string $email, string $password): ?self
    {
        if ($password === '') {
            return null;
        }

        $candidates = static::authCandidatesByEmail($email)->get();

        foreach ($candidates as $candidate) {
            $storedPassword = $candidate->getAuthPassword();
            if (!is_string($storedPassword) || $storedPassword === '') {
                continue;
            }

            try {
                if (Hash::check($password, $storedPassword)) {
                    return $candidate;
                }
            } catch (\Throwable) {
                // Skip malformed legacy password hashes without breaking auth flow.
            }
        }

        return null;
    }

    /**
     * Preferred account for an email (used for audit metadata only).
     */
    public static function preferredAuthCandidateByEmail(string $email): ?self
    {
        return static::authCandidatesByEmail($email)->first();
    }

    /**
     * Generate a unique member number.
     *
     * Gyms that switched on auto-generated member IDs in General Settings get
     * their own prefix and sequence; everyone else keeps the random number.
     */
    public static function generateMemberNumber(?int $gymId): string
    {
        return app(MemberNumberGenerator::class)->generate($gymId);
    }

    /**
     * Generate a unique PIN for a gym.
     */
    public static function generateUniquePin(?int $gymId): string
    {
        $maxAttempts = 100;
        $attempts = 0;

        do {
            $pin = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            $attempts++;
            // Avoid weak/predictable patterns (e.g. 00000, 12345, 11111, 12121, palindromes).
            $inUse = static::isWeakPin($pin) ? true : static::pinInUse($gymId, $pin);
        } while ($inUse && $attempts < $maxAttempts);

        if ($inUse) {
            throw new \RuntimeException('Unable to generate a unique PIN code.');
        }

        return $pin;
    }

    /**
     * Encode a PIN for reversible-at-rest storage.
     */
    public static function encodePinForStorage(string $pin): string
    {
        $pin = trim($pin);

        if (preg_match('/^\d{5}$/', $pin) !== 1) {
            throw new \InvalidArgumentException('PIN must be exactly 5 digits.');
        }

        return Crypt::encryptString($pin);
    }

    /**
     * Check whether a PIN is too weak/predictable to assign.
     *
     * Public so the member import can hand out PINs by the same rules.
     */
    public static function isWeakPin(string $pin): bool
    {
        $pin = trim($pin);
        if (strlen($pin) !== 5 || preg_match('/^\d{5}$/', $pin) !== 1) {
            return true;
        }

        // All digits the same.
        if (preg_match('/^(\d)\1{4}$/', $pin) === 1) {
            return true;
        }

        // Common sequences.
        $blacklist = [
            '00000',
            '01234', '12345', '23456', '34567', '45678', '56789',
            '98765', '87654', '76543', '65432', '54321',
        ];

        if (in_array($pin, $blacklist, true)) {
            return true;
        }

        $d = str_split($pin);

        // Ascending/descending straight runs.
        $ascending = true;
        $descending = true;
        for ($i = 1; $i < 5; $i++) {
            $prev = (int) $d[$i - 1];
            $cur = (int) $d[$i];
            if ($cur !== $prev + 1) {
                $ascending = false;
            }
            if ($cur !== $prev - 1) {
                $descending = false;
            }
        }
        if ($ascending || $descending) {
            return true;
        }

        // Alternating pattern ABABA (e.g. 12121).
        if ($d[0] === $d[2] && $d[2] === $d[4] && $d[1] === $d[3]) {
            return true;
        }

        // Palindrome ABCBA (e.g. 12321).
        if ($d[0] === $d[4] && $d[1] === $d[3]) {
            return true;
        }

        return false;
    }

    /**
     * Check whether a given PIN is already in use for this gym (legacy-plain or bcrypt-hashed).
     *
     * Note: this intentionally does NOT upgrade legacy pins; it's used in the generator loop.
     */
    protected static function pinInUse(?int $gymId, string $pin): bool
    {
        $query = static::query()
            ->where('role', 'member')
            ->whereNotNull('pin_code');

        if ($gymId === null) {
            $query->whereNull('gym_id');
        } else {
            $query->where('gym_id', $gymId);
        }

        $candidates = $query->get(['id', 'pin_code']);

        foreach ($candidates as $candidate) {
            $stored = $candidate->pin_code;

            if (!is_string($stored) || $stored === '') {
                continue;
            }

            $decoded = static::decodePinFromStorage($stored);
            if ($decoded !== null && hash_equals($decoded, $pin)) {
                return true;
            }

            try {
                if (Hash::check($pin, $stored)) {
                    return true;
                }
            } catch (\Throwable) {
                // Ignore non-hash/non-bcrypt legacy strings.
            }
        }

        return false;
    }

    /**
     * Assign a trainer to this member.
     */
    public function assignTrainer(User $trainer): void
    {
        if (!$trainer->isTrainer()) {
            throw new \InvalidArgumentException('User must be a trainer');
        }

        $this->update([
            'trainer_id' => $trainer->id,
            'is_pt_trainee' => true,
        ]);
    }

    /**
     * Remove trainer assignment.
     */
    public function removeTrainer(): void
    {
        $this->update([
            'trainer_id' => null,
            'is_pt_trainee' => false,
        ]);
    }

    /**
     * Find user by PIN (within gym scope).
     *
     * Every PIN typed at a kiosk comes through here, and a wrong one is
     * checked against everybody, so the search reads only people who hold a
     * PIN and only the columns the check needs. The one match is then loaded
     * in full.
     */
    public static function findByPin(int $gymId, string $pin): ?self
    {
        $match = static::where('gym_id', $gymId)
                            ->where('is_active', true)
                            ->whereNotNull('pin_code')
                            ->get(['id', 'gym_id', 'pin_code'])
                            ->first(function (self $user) use ($pin) {
                                return static::pinMatches($user, $pin);
                            });

        if (! $match) {
            return null;
        }

        return static::where('gym_id', $gymId)->whereKey($match->getKey())->first();
    }

    /**
     * Find user by PIN across multiple gyms (used for linked-gym memberships).
     */
    public static function findByPinAcrossGyms(array $gymIds, string $pin): ?self
    {
        $gymIds = array_values(array_unique(array_filter(array_map(fn ($v) => is_numeric($v) ? (int) $v : null, $gymIds))));
        if (!$gymIds) {
            return null;
        }

        $candidates = static::whereIn('gym_id', $gymIds)
            ->where('is_active', true)
            ->get();

        return $candidates->first(function (self $user) use ($pin) {
            return static::pinMatches($user, $pin);
        });
    }

    /**
     * Check whether the provided PIN matches the stored value.
     *
     * Supported storage formats:
     * - Preferred: encrypted reversible value
     * - Legacy: plain 5-digit value
     * - Legacy: bcrypt hash
     */
    protected static function pinMatches(self $user, string $pin): bool
    {
        $stored = $user->pin_code;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        $decoded = static::decodePinFromStorage($stored);
        if ($decoded !== null) {
            $matches = hash_equals($decoded, $pin);
            if (!$matches) {
                return false;
            }

            // Upgrade legacy plain pins to encrypted storage.
            if (preg_match('/^\d{5}$/', $stored) === 1) {
                $user->pin_code = static::encodePinForStorage($pin);
                $user->saveQuietly();
            }

            return true;
        }

        try {
            $matches = Hash::check($pin, $stored);
            if ($matches) {
                $user->pin_code = static::encodePinForStorage($pin);
                $user->saveQuietly();
            }

            return $matches;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Decode a stored PIN value when reversible.
     *
     * Only with this machine's app key. The offline hub has a key of its own,
     * so PINs cross between the two through OfflinePinWire, which reads them
     * here and stores them again at the other end.
     */
    public static function decodePinFromStorage(?string $stored): ?string
    {
        if (!is_string($stored)) {
            return null;
        }

        $stored = trim($stored);
        if ($stored === '') {
            return null;
        }

        // Legacy plain storage format.
        if (preg_match('/^\d{5}$/', $stored) === 1) {
            return $stored;
        }

        if (str_starts_with($stored, '$')) {
            return null;
        }

        try {
            $decrypted = trim((string) Crypt::decryptString($stored));
        } catch (\Throwable) {
            return null;
        }

        return preg_match('/^\d{5}$/', $decrypted) === 1 ? $decrypted : null;
    }
    /**
     * Find user by member number (within gym scope).
     */
    public static function findByMemberNumber(int $gymId, string $memberNumber): ?self
    {
        return static::where('gym_id', $gymId)
                     ->where('member_number', $memberNumber)
                     ->first();
    }
}
