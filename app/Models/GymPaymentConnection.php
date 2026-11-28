<?php

namespace App\Models;

use App\Services\BillingStorageBootstrapper;
use App\Services\StripeMemberBillingService;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class GymPaymentConnection extends Model
{
    use HasFactory, BelongsToGym;

    protected static ?string $resolvedStorageConnection = null;

    protected $fillable = [
        'uuid',
        'gym_id',
        'provider',
        'connection_type',
        'environment',
        'status',
        'provider_account_id',
        'provider_organisation_id',
        'provider_creditor_id',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'connected_at',
        'last_verified_at',
        'last_sync_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_verified_at' => 'datetime',
            'last_sync_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $connection): void {
            if (empty($connection->uuid)) {
                $connection->uuid = (string) Str::uuid();
            }
        });

        // The gym moved to another Stripe account. Its members' customers and
        // saved cards were made on the old one and cannot be charged on the
        // new one: set them aside before the nightly run tries. Moving back
        // to an account it used before puts that account's cards back.
        // Caught here so a problem with that never stops the gym connecting.
        static::updated(function (self $connection): void {
            if ((string) $connection->provider !== 'stripe' || ! $connection->wasChanged('provider_account_id')) {
                return;
            }

            try {
                app(StripeMemberBillingService::class)->retireProfilesForAccountChange(
                    (int) $connection->gym_id,
                    (string) $connection->getOriginal('provider_account_id'),
                    (string) $connection->provider_account_id,
                );
            } catch (\Throwable $e) {
                Log::error('Could not set aside members\' saved cards after the gym changed Stripe account', [
                    'gym_id' => $connection->gym_id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    protected function usesTenantConnection(): bool
    {
        return false;
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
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
     * connection lookup — up to five information_schema queries on a single
     * member-registration payload. Only "yes" is remembered: a missing table
     * must keep re-checking so the bootstrap path still gets its chance.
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
            throw new RuntimeException('Gym payment connection storage is not available on this node. Run the latest migrations first.');
        }
    }

    public static function findForGym(int $gymId, string $provider, ?string $status = null, bool $latest = false): ?self
    {
        if (!static::storageReady()) {
            return null;
        }

        $query = static::query()
            ->where('gym_id', $gymId)
            ->where('provider', $provider);

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($latest) {
            $query->latest('id');
        }

        return $query->first();
    }

    public static function existsForGym(int $gymId, string $provider, ?string $status = null): bool
    {
        if (!static::storageReady()) {
            return false;
        }

        $query = static::query()
            ->where('gym_id', $gymId)
            ->where('provider', $provider);

        if ($status !== null) {
            $query->where('status', $status);
        }

        return $query->exists();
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
