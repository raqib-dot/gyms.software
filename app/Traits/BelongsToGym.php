<?php

namespace App\Traits;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Trait BelongsToGym
 * 
 * Applies automatic tenant scoping to models that belong to a gym.
 * Queries will automatically be scoped to the current user's gym context.
 * 
 * The current gym is resolved via:
 * 1. app('current_gym') - set by TenantScope middleware
 * 2. No scope applied if unavailable (e.g., console commands, queues)
 */
trait BelongsToGym
{
    /**
     * Boot the BelongsToGym trait for a model.
     */
    protected static function bootBelongsToGym(): void
    {
        static::addGlobalScope('gym', function (Builder $builder) {
            $gymIds = static::resolveTenantGymIds();

            // If the query is already constrained to a specific gym_id, avoid building a large
            // `whereIn(gym_id, [...])` condition (which can be extremely memory-heavy when
            // share-dataset networks include many gyms). Instead, validate that the requested
            // gym_id is within the allowed tenant scope.
            $explicitGymId = static::extractExplicitGymIdConstraint($builder);
            if ($explicitGymId !== null) {
                // If the explicit gym_id is outside the allowed tenant scope, force an empty result.
                if ($gymIds !== [] && !in_array($explicitGymId, $gymIds, true)) {
                    $builder->whereRaw('1 = 0');
                }

                return;
            }

            if (count($gymIds) === 1) {
                $builder->where($builder->getModel()->getQualifiedGymIdColumn(), $gymIds[0]);
            } elseif (count($gymIds) > 1) {
                $builder->whereIn($builder->getModel()->getQualifiedGymIdColumn(), $gymIds);
            }
        });

        // Automatically set gym_id on creation if not already set
        static::creating(function (Model $model) {
            if (! $model->isDirty('gym_id')) {
                $currentGymId = static::resolveCurrentGymId();
                if ($currentGymId !== null) {
                    $model->setAttribute('gym_id', $currentGymId);
                }
            }
        });
    }

    /**
     * Resolve the current gym ID from the application context or authenticated user.
     */
    protected static function resolveCurrentGymId(): ?int
    {
        // First try to get from the container (set by TenantScope middleware)
        if (app()->has('current_gym')) {
            $gym = app('current_gym');
            return is_object($gym) ? $gym->id : (is_numeric($gym) ? (int) $gym : null);
        }

        // IMPORTANT: do NOT fall back to Auth::user() here.
        // This trait is implemented as a global Eloquent scope; calling Auth::user() from within
        // the scope can trigger recursive User queries during session/auth resolution, causing
        // runaway query-builder growth and production OOMs (even at very high memory limits).
        //
        // If TenantScope hasn't set a current gym in the container, we treat this as "no tenant
        // context" and apply no gym scoping.
        return null;
    }

    /**
     * Resolve the gym ids that make up the current dataset scope.
     *
     * For linked gyms with share_dataset=true, this will be multiple gym ids.
     */
    protected static function resolveTenantGymIds(): array
    {
        if (!static::useTenantDatasetScope()) {
            $current = static::resolveCurrentGymId();
            return $current === null ? [] : [$current];
        }

        if (app()->has('tenant_gym_ids')) {
            $ids = Arr::wrap(app('tenant_gym_ids'));
            $ids = array_values(array_filter(array_map(fn ($v) => is_numeric($v) ? (int) $v : null, $ids)));
            if ($ids) {
                return $ids;
            }
        }

        $current = static::resolveCurrentGymId();
        return $current === null ? [] : [$current];
    }

    /**
     * Whether this model should use the tenant dataset scope (tenant_gym_ids) when available.
     *
     * Models that should be scoped to only the active gym (not the full shared dataset)
     * may override this to return false.
     */
    protected static function useTenantDatasetScope(): bool
    {
        return true;
    }

    /**
     * Get the fully qualified gym_id column name.
     */
    public function getQualifiedGymIdColumn(): string
    {
        return $this->qualifyColumn('gym_id');
    }

    /**
     * Route tenant-scoped models to the tenant connection when it exists.
     */
    public function getConnectionName()
    {
        if ($this->usesTenantConnection() && app()->has('tenant_connection_name')) {
            return app('tenant_connection_name');
        }

        return parent::getConnectionName();
    }

    /**
     * Whether this model should route to the tenant DB connection when it exists.
     *
     * Central/shared models (e.g. users) can override this to keep using the default
     * connection even when tenant mode is enabled.
     */
    protected function usesTenantConnection(): bool
    {
        return true;
    }

    /**
     * Scope a query to bypass the gym scope (admin use).
     */
    public function scopeWithoutGymScope(Builder $query): Builder
    {
        return $query->withoutGlobalScope('gym');
    }

    /**
     * Scope a query to a specific gym.
     */
    public function scopeForGym(Builder $query, int $gymId): Builder
    {
        return $query->withoutGlobalScope('gym')->where('gym_id', $gymId);
    }

    /**
     * Attempt to detect an explicit single-gym constraint already present on the query.
     *
     * We only consider a simple "gym_id = <int>" Basic where; other patterns (whereIn,
     * joins, etc.) still rely on the normal scope logic.
     */
    private static function extractExplicitGymIdConstraint(Builder $builder): ?int
    {
        $query = $builder->getQuery();
        $wheres = $query->wheres ?? [];

        $model = $builder->getModel();
        $qualified = $model->getQualifiedGymIdColumn();
        $unqualified = 'gym_id';

        foreach ($wheres as $where) {
            if (($where['type'] ?? null) !== 'Basic') {
                continue;
            }

            if (($where['operator'] ?? null) !== '=') {
                continue;
            }

            $col = $where['column'] ?? null;
            if ($col !== $qualified && $col !== $unqualified) {
                continue;
            }

            $val = $where['value'] ?? null;
            if (is_numeric($val)) {
                return (int) $val;
            }
        }

        return null;
    }
}
