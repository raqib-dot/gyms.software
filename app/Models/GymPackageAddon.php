<?php

namespace App\Models;

use App\Services\BillingStorageBootstrapper;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class GymPackageAddon extends Model
{
    use BelongsToGym, HasFactory;

    protected static ?string $resolvedStorageConnection = null;

    protected $fillable = [
        'gym_id',
        'key',
        'status',
        'quantity',
        'unit_amount_pence',
        'currency',
        'stripe_price_id',
        'stripe_subscription_item_id',
        'last_error',
        'metadata',
        'activated_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'activated_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    protected function usesTenantConnection(): bool
    {
        return false;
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
     * add-on lookup — a dozen information_schema queries per kiosk payload.
     * Only "yes" is remembered: a missing table must keep re-checking so the
     * bootstrap path still gets its chance.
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

        if (! $ready && $attemptBootstrap) {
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
        if (! static::storageReady()) {
            throw new RuntimeException('Package add-on storage is not available on this node. Run the latest migrations first.');
        }
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active' && (int) $this->quantity > 0;
    }

    /**
     * A paid add-on is an item on the gym's platform subscription. When the
     * gym leaves that subscription the item goes with it, and a new
     * subscription starts with the package price only. Left active, the
     * add-on would be on with nothing billing it, and every change or cancel
     * would fail against the dead item. So the add-ons billed on the old
     * subscription are released here, and the owner turns them back on from
     * the billing page, which adds them to the plan the gym is on then.
     *
     * A row with no item was never on the subscription and is left alone.
     */
    public static function releaseBilledOnOldSubscription(Gym $gym): void
    {
        // No table, no rows to release: nothing to set up for.
        if (! static::storageReady(false)) {
            return;
        }

        // Without the tenant scope: the gym being saved is not always the gym
        // the request is signed in to.
        $addons = static::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->whereNotNull('stripe_subscription_item_id')
            ->where('stripe_subscription_item_id', '!=', '')
            ->get();

        foreach ($addons as $addon) {
            $itemId = (string) $addon->stripe_subscription_item_id;
            $addon->forceFill([
                'status' => 'inactive',
                'quantity' => 0,
                'stripe_subscription_item_id' => null,
                'last_error' => null,
                'cancelled_at' => now(),
            ])->save();

            Log::info('Package add-on released because the gym left the subscription it was billed on', [
                'gym_id' => $gym->id,
                'addon' => $addon->key,
                'stripe_subscription_item_id' => $itemId,
            ]);
        }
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
