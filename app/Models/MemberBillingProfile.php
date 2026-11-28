<?php

namespace App\Models;

use App\Services\BillingStorageBootstrapper;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class MemberBillingProfile extends Model
{
    use HasFactory, BelongsToGym;

    protected static ?string $resolvedStorageConnection = null;

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'provider',
        'payment_mode',
        'provider_customer_id',
        'provider_mandate_id',
        'provider_subscription_id',
        'mandate_status',
        'subscription_status',
        'next_billing_date',
        'last_successful_payment_at',
        'last_failed_payment_at',
        'action_required',
        'action_reason',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'next_billing_date' => 'date',
            'last_successful_payment_at' => 'datetime',
            'last_failed_payment_at' => 'datetime',
            'action_required' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $profile): void {
            if (empty($profile->uuid)) {
                $profile->uuid = (string) Str::uuid();
            }
        });
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getConnectionName()
    {
        $connection = parent::getConnectionName();
        if (is_string($connection) && trim($connection) !== '') {
            return $connection;
        }

        return static::resolveStorageConnectionName();
    }

    /**
     * Tables only appear at migrate time, but this gate runs ahead of every
     * profile lookup. Only "yes" is remembered: a missing table must keep
     * re-checking so the bootstrap path still gets its chance.
     *
     * @var array<string, bool>
     */
    protected static array $storageReadyMemo = [];

    public static function storageReady(bool $attemptBootstrap = true): bool
    {
        $instance = new static();
        $connection = static::resolveStorageConnectionName();

        if (static::$storageReadyMemo[$connection] ?? false) {
            return true;
        }

        try {
            $ready = Schema::connection($connection)->hasTable($instance->getTable());
        } catch (\Throwable) {
            $ready = false;
        }

        if (!$ready && $attemptBootstrap) {
            app(BillingStorageBootstrapper::class)->ensureReady($connection);
            static::$resolvedStorageConnection = null;

            return static::storageReady(false);
        }

        if ($ready) {
            static::$storageReadyMemo[$connection] = true;
        }

        return $ready;
    }

    /**
     * For tests that drop the table to exercise the missing-storage paths.
     */
    public static function flushStorageReadyMemo(): void
    {
        static::$storageReadyMemo = [];
    }

    public static function requireStorage(): void
    {
        if (!static::storageReady()) {
            throw new RuntimeException('Member billing profile storage is not available on this node. Run the latest migrations first.');
        }
    }

    public static function findForGymMember(int $gymId, int $userId, string $provider = 'gocardless'): ?self
    {
        if (!static::storageReady()) {
            return null;
        }

        return static::query()
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->where('provider', $provider)
            ->first();
    }

    protected static function resolveStorageConnectionName(): string
    {
        if (is_string(static::$resolvedStorageConnection) && static::$resolvedStorageConnection !== '') {
            return static::$resolvedStorageConnection;
        }

        $instance = new static();
        $configuredConnections = (array) config('database.connections', []);
        $candidates = [];

        $modelConnection = $instance->connection;
        if (is_string($modelConnection) && trim($modelConnection) !== '') {
            $candidates[] = trim($modelConnection);
        }

        $defaultConnection = trim((string) config('database.default', ''));
        if ($defaultConnection !== '') {
            $candidates[] = $defaultConnection;
        }

        $tenantConnection = trim((string) config('tenancy.tenant_connection', 'tenant'));
        if ($tenantConnection !== '') {
            $candidates[] = $tenantConnection;
        }

        if (array_key_exists('mysql', $configuredConnections)) {
            $candidates[] = 'mysql';
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            try {
                if (Schema::connection($candidate)->hasTable($instance->getTable())) {
                    static::$resolvedStorageConnection = $candidate;

                    return $candidate;
                }
            } catch (\Throwable) {
                // Try the next candidate.
            }
        }

        static::$resolvedStorageConnection = $candidates[0] ?? (string) config('database.default', 'mysql');

        return static::$resolvedStorageConnection;
    }
}
