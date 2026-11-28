<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

class AuditLog extends Model
{
    use BelongsToGym;

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'auditable_type',
        'auditable_id',
        'event',
        'old_values',
        'new_values',
        'ip_address',
        'user_agent',
        'url',
        'notes',
    ];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    // ==================
    // CONSTANTS
    // ==================

    const EVENT_CREATED = 'created';
    const EVENT_UPDATED = 'updated';
    const EVENT_DELETED = 'deleted';
    const EVENT_RESTORED = 'restored';
    const EVENT_LOGIN = 'login';
    const EVENT_LOGOUT = 'logout';
    const EVENT_PAYMENT = 'payment';
    const EVENT_MEMBERSHIP_CHANGE = 'membership_change';

    /**
     * Stands in for a secret column that changed. The row still shows the
     * password or fingerprint was changed, without holding the hash or the
     * template itself.
     */
    public const HIDDEN_VALUE = '[hidden]';

    /**
     * Columns that are always secret, on any model.
     *
     * @var array<int, string>
     */
    private const SECRET_ATTRIBUTES = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'pin_code',
        'till_pin_hash',
        'kiosk_admin_pin_hash',
        'biometric_template',
        'token',
        'access_token',
        'refresh_token',
    ];

    /**
     * Column name endings that always mean a secret, such as api_token_hash
     * or secret_encrypted.
     *
     * @var array<int, string>
     */
    private const SECRET_SUFFIXES = ['_hash', '_encrypted', '_secret', '_token'];

    // ==================
    // BOOT
    // ==================

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (AuditLog $log) {
            if (empty($log->uuid)) {
                $log->uuid = (string) Str::uuid();
            }
        });
    }

    // ==================
    // RELATIONSHIPS
    // ==================

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    // ==================
    // SCOPES
    // ==================

    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForModel($query, string $modelClass, ?int $modelId = null)
    {
        $query->where('auditable_type', $modelClass);

        if ($modelId) {
            $query->where('auditable_id', $modelId);
        }

        return $query;
    }

    public function scopeEvent($query, string $event)
    {
        return $query->where('event', $event);
    }

    public function scopeRecent($query, int $days = 30)
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    // ==================
    // ACCESSORS
    // ==================

    public function getChangesAttribute(): array
    {
        $changes = [];
        $oldValues = $this->old_values ?? [];
        $newValues = $this->new_values ?? [];

        $allKeys = array_unique(array_merge(array_keys($oldValues), array_keys($newValues)));

        foreach ($allKeys as $key) {
            $old = $oldValues[$key] ?? null;
            $new = $newValues[$key] ?? null;

            if ($old !== $new) {
                $changes[$key] = [
                    'old' => $old,
                    'new' => $new,
                ];
            }
        }

        return $changes;
    }

    public function getEventDisplayAttribute(): string
    {
        return match($this->event) {
            self::EVENT_CREATED => 'Created',
            self::EVENT_UPDATED => 'Updated',
            self::EVENT_DELETED => 'Deleted',
            self::EVENT_RESTORED => 'Restored',
            self::EVENT_LOGIN => 'Logged In',
            self::EVENT_LOGOUT => 'Logged Out',
            self::EVENT_PAYMENT => 'Payment',
            self::EVENT_MEMBERSHIP_CHANGE => 'Membership Changed',
            default => ucfirst($this->event),
        };
    }

    public function getModelNameAttribute(): string
    {
        if (!$this->auditable_type) {
            return 'Unknown';
        }

        $parts = explode('\\', $this->auditable_type);
        return end($parts);
    }

    // ==================
    // STATIC METHODS
    // ==================

    /**
     * Log an audit entry.
     */
    public static function log(
        Model $model,
        string $event,
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $notes = null
    ): self {
        $user = auth()->user();

        return static::create([
            'gym_id' => $model->gym_id ?? $user?->gym_id,
            'user_id' => $user?->id,
            'auditable_type' => get_class($model),
            'auditable_id' => $model->getKey(),
            'event' => $event,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'url' => request()->fullUrl(),
            'notes' => $notes,
        ]);
    }

    /**
     * Log a model creation.
     */
    public static function logCreated(Model $model, ?string $notes = null): self
    {
        return static::log(
            $model,
            self::EVENT_CREATED,
            null,
            static::withoutSecrets($model, $model->getAttributes()),
            $notes
        );
    }

    /**
     * Log a model update.
     *
     * Only the columns that changed are kept. This used to copy the whole row
     * twice, so enrolling a fingerprint or bumping a login time also copied a
     * member's date of birth, address and medical notes, and the copies stayed
     * after the member was deleted.
     */
    public static function logUpdated(Model $model, array $originalValues, ?string $notes = null): self
    {
        $changed = array_keys($model->getChanges() ?: $model->getDirty());
        $attributes = $model->getAttributes();

        $old = [];
        $new = [];
        foreach ($changed as $key) {
            if (static::isSecretAttribute($model, (string) $key)) {
                // Say that it changed, never what it was or became.
                $old[$key] = self::HIDDEN_VALUE;
                $new[$key] = self::HIDDEN_VALUE;

                continue;
            }

            $old[$key] = $originalValues[$key] ?? null;
            $new[$key] = $attributes[$key] ?? null;
        }

        return static::log(
            $model,
            self::EVENT_UPDATED,
            $old,
            $new,
            $notes
        );
    }

    /**
     * Log a model deletion.
     */
    public static function logDeleted(Model $model, ?string $notes = null): self
    {
        return static::log(
            $model,
            self::EVENT_DELETED,
            static::withoutSecrets($model, $model->getAttributes()),
            null,
            $notes
        );
    }

    /**
     * Drop the copied values from audit rows about records that are now gone
     * for good, such as a member purged by the database cleanup.
     *
     * The rows stay, so the gym still sees what was done, when and by whom.
     * Only the copies of the person's details go, because they must not
     * outlive the person's own record.
     *
     * @param  array<int, int>  $ids
     */
    public static function forgetValuesFor(string $auditableType, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        // toBase() so the audit row's updated_at is not rewritten.
        return static::query()
            ->withoutGlobalScope('gym')
            ->where('auditable_type', $auditableType)
            ->whereIn('auditable_id', $ids)
            ->where(fn ($query) => $query->whereNotNull('old_values')->orWhereNotNull('new_values'))
            ->toBase()
            ->update(['old_values' => null, 'new_values' => null]);
    }

    /**
     * Whether a column holds a secret that must never be copied into an
     * audit row: password and PIN hashes, tokens, and a member's fingerprint
     * template. The model's own hidden columns and audit exclude list count,
     * plus names that always mean a secret, so a new column is covered even
     * when nobody remembered to list it.
     */
    public static function isSecretAttribute(Model $model, string $key): bool
    {
        if (static::isAlwaysSecret($key) || in_array($key, $model->getHidden(), true)) {
            return true;
        }

        return method_exists($model, 'getAuditExclude') && in_array($key, (array) $model->getAuditExclude(), true);
    }

    /**
     * Whether a column name always means a secret, whatever the model. Also
     * used to clean rows written before secrets were kept out.
     */
    public static function isAlwaysSecret(string $key): bool
    {
        if (in_array($key, self::SECRET_ATTRIBUTES, true)) {
            return true;
        }

        foreach (self::SECRET_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function withoutSecrets(Model $model, array $values): array
    {
        return array_filter(
            $values,
            fn ($key): bool => ! static::isSecretAttribute($model, (string) $key),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Log a custom event.
     */
    public static function logCustomEvent(
        string $event,
        ?Model $model = null,
        ?int $gymId = null,
        ?array $data = null,
        ?string $notes = null
    ): self {
        $user = auth()->user();

        return static::create([
            'gym_id' => $gymId ?? $model?->gym_id ?? $user?->gym_id,
            'user_id' => $user?->id,
            'auditable_type' => $model ? get_class($model) : 'App\\Models\\System',
            'auditable_id' => $model?->getKey() ?? 0,
            'event' => $event,
            'old_values' => null,
            'new_values' => $data,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'url' => request()->fullUrl(),
            'notes' => $notes,
        ]);
    }
}