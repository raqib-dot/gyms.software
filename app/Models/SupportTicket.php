<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SupportTicket extends Model
{
    use HasFactory;

    /**
     * @var array<string, bool>
     */
    private static array $columnPresence = [];

    public const SCOPE_PLATFORM_SUPPORT = 'platform_support';
    public const SCOPE_MEMBER_SUPPORT = 'member_support';

    public const STATUS_OPEN = 'open';
    public const STATUS_WAITING_ON_STAFF = 'waiting_on_staff';
    public const STATUS_WAITING_ON_REQUESTER = 'waiting_on_requester';
    public const STATUS_OWNER_REPLIED = self::STATUS_WAITING_ON_STAFF;
    public const STATUS_ANSWERED = self::STATUS_WAITING_ON_REQUESTER;
    public const STATUS_CLOSED = 'closed';

    public const SCOPES = [
        self::SCOPE_PLATFORM_SUPPORT,
        self::SCOPE_MEMBER_SUPPORT,
    ];

    public const PRIORITY_LOW = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_URGENT = 'urgent';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_WAITING_ON_STAFF,
        self::STATUS_WAITING_ON_REQUESTER,
        self::STATUS_CLOSED,
    ];

    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_NORMAL,
        self::PRIORITY_HIGH,
        self::PRIORITY_URGENT,
    ];

    public const CATEGORIES = [
        'billing',
        'bug',
        'hardware',
        'account',
        'general',
    ];

    public const IMPACT_LEVELS = [
        'single_user',
        'entire_gym',
        'blocker',
    ];

    protected $fillable = [
        'uuid',
        'gym_id',
        'scope',
        'created_by',
        'requester_user_id',
        'requester_name',
        'requester_email',
        'requester_phone',
        'assigned_user_id',
        'subject',
        'status',
        'priority',
        'category',
        'impact_level',
        'gym_location_id',
        'notify_via_email',
        'last_reply_at',
        'closed_at',
        'closed_by',
    ];

    protected function casts(): array
    {
        return [
            'notify_via_email' => 'boolean',
            'gym_location_id' => 'integer',
            'requester_user_id' => 'integer',
            'assigned_user_id' => 'integer',
            'requester_name' => 'string',
            'requester_email' => 'string',
            'requester_phone' => 'string',
            'last_reply_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (SupportTicket $ticket): void {
            if (empty($ticket->uuid)) {
                $ticket->uuid = (string) Str::uuid();
            }

            if (empty($ticket->status)) {
                $ticket->status = self::STATUS_OPEN;
            }

            $ticket->status = self::normalizeStatus($ticket->status);

            if (empty($ticket->priority)) {
                $ticket->priority = self::PRIORITY_NORMAL;
            }

            if (empty($ticket->category)) {
                $ticket->category = 'general';
            }

            if (empty($ticket->impact_level)) {
                $ticket->impact_level = 'single_user';
            }

            if ($ticket->notify_via_email === null) {
                $ticket->notify_via_email = true;
            }

            $ticket->syncSharedCaseSchemaState();
        });

        static::saving(function (SupportTicket $ticket): void {
            $ticket->status = self::normalizeStatus($ticket->status);
            $ticket->syncSharedCaseSchemaState();
        });
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id')->withTrashed();
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id')->withTrashed();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withTrashed();
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('created_at');
    }

    public function latestMessage(): HasOne
    {
        // Internal notes stay out of previews — they are staff-only.
        return $this->hasOne(SupportTicketMessage::class)
            ->ofMany(['created_at' => 'max', 'id' => 'max'], fn ($query) => $query->conversation());
    }

    public function scopeForOwner(Builder $query, User $user): Builder
    {
        $query->where('gym_id', $user->gym_id);

        if (self::supportsScopeColumn()) {
            $query->where('scope', self::SCOPE_PLATFORM_SUPPORT);
        }

        return $this->scopeRequesterFallback($query, $user);
    }

    public function scopeForRequester(Builder $query, User $user): Builder
    {
        $query->where('gym_id', $user->gym_id);

        return $this->scopeRequesterFallback($query, $user);
    }

    public function scopePlatformSupport(Builder $query): Builder
    {
        if (!self::supportsScopeColumn()) {
            // Legacy schema fallback:
            // Platform support historically comes from non-member creators.
            return $query->whereExists(function ($builder): void {
                $builder->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'support_tickets.created_by')
                    ->where('users.role', '!=', 'member');
            });
        }

        return $query->where('scope', self::SCOPE_PLATFORM_SUPPORT);
    }

    public function scopeMemberSupport(Builder $query): Builder
    {
        if (!self::supportsScopeColumn()) {
            // Legacy schema fallback:
            // Before scoped support cases, infer member cases by creator role.
            return $query->whereExists(function ($builder): void {
                $builder->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'support_tickets.created_by')
                    ->where('users.role', 'member');
            });
        }

        return $query->where('scope', self::SCOPE_MEMBER_SUPPORT);
    }

    public function isPlatformSupport(): bool
    {
        if (!self::supportsScopeColumn()) {
            return !$this->wasOpenedByMemberInLegacySchema();
        }

        return (string) $this->scope === self::SCOPE_PLATFORM_SUPPORT;
    }

    public function isMemberSupport(): bool
    {
        if (!self::supportsScopeColumn()) {
            return $this->wasOpenedByMemberInLegacySchema();
        }

        return (string) $this->scope === self::SCOPE_MEMBER_SUPPORT;
    }

    public static function normalizeStatus(?string $status): string
    {
        return match ((string) $status) {
            'owner_replied' => self::STATUS_WAITING_ON_STAFF,
            'answered' => self::STATUS_WAITING_ON_REQUESTER,
            default => (string) $status,
        };
    }

    public static function supportsSharedCaseSchema(): bool
    {
        return self::supportsScopeColumn() && self::supportsRequesterColumn();
    }

    public static function flushColumnPresenceCache(): void
    {
        self::$columnPresence = [];
    }

    private function scopeRequesterFallback(Builder $query, User $user): Builder
    {
        if (!self::supportsRequesterColumn()) {
            return $query->where('created_by', $user->id);
        }

        return $query->where(function (Builder $builder) use ($user): void {
            $builder->where('requester_user_id', $user->id)
                ->orWhere(function (Builder $fallback) use ($user): void {
                    $fallback->whereNull('requester_user_id')
                        ->where('created_by', $user->id);
                });
        });
    }

    private function syncSharedCaseSchemaState(): void
    {
        if (self::supportsScopeColumn()) {
            if (empty($this->scope)) {
                $this->scope = self::SCOPE_PLATFORM_SUPPORT;
            }
        } else {
            unset($this->attributes['scope']);
        }

        if (self::supportsRequesterColumn()) {
            if (empty($this->requester_user_id) && !empty($this->created_by)) {
                $this->requester_user_id = $this->created_by;
            }
        } else {
            unset($this->attributes['requester_user_id']);
        }

        if (!self::supportsAssigneeColumn()) {
            unset($this->attributes['assigned_user_id']);
        }

        if (!self::supportsRequesterNameColumn()) {
            unset($this->attributes['requester_name']);
        }

        if (!self::supportsRequesterEmailColumn()) {
            unset($this->attributes['requester_email']);
        }

        if (!self::supportsRequesterPhoneColumn()) {
            unset($this->attributes['requester_phone']);
        }
    }

    private static function supportsScopeColumn(): bool
    {
        return self::hasColumn('scope');
    }

    private static function supportsRequesterColumn(): bool
    {
        return self::hasColumn('requester_user_id');
    }

    private static function supportsAssigneeColumn(): bool
    {
        return self::hasColumn('assigned_user_id');
    }

    private static function supportsRequesterNameColumn(): bool
    {
        return self::hasColumn('requester_name');
    }

    private static function supportsRequesterEmailColumn(): bool
    {
        return self::hasColumn('requester_email');
    }

    private static function supportsRequesterPhoneColumn(): bool
    {
        return self::hasColumn('requester_phone');
    }

    private static function hasColumn(string $column): bool
    {
        if (array_key_exists($column, self::$columnPresence)) {
            return self::$columnPresence[$column];
        }

        self::$columnPresence[$column] = Schema::hasColumn('support_tickets', $column);

        return self::$columnPresence[$column];
    }

    private function wasOpenedByMemberInLegacySchema(): bool
    {
        if (!$this->created_by) {
            return false;
        }

        $creator = $this->relationLoaded('creator') ? $this->getRelation('creator') : null;
        if ($creator instanceof User) {
            return $creator->isMember();
        }

        $creatorRole = User::query()
            ->whereKey($this->created_by)
            ->value('role');

        return (string) $creatorRole === 'member';
    }
}
