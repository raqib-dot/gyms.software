<?php

namespace App\Providers;

use App\Services\CloudflareSaasService;
use App\Services\ClusterContext;
use App\Services\ServerConnector;
use Illuminate\Support\ServiceProvider;

/**
 * ClusterServiceProvider
 *
 * Registers cluster-related services and conditionally adjusts route
 * registration based on the node role (admin vs client).
 */
class ClusterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ServerConnector::class, fn () => new ServerConnector());
        $this->app->singleton(CloudflareSaasService::class, fn () => new CloudflareSaasService());
        $this->app->singleton(ClusterContext::class, fn () => new ClusterContext());
    }

    public function boot(): void
    {
        $this->publishNodeId();
        $this->hydrateRuntimeClusterConfig();
    }

    /**
     * Ensure the node has an identifier even if not set in .env.
     * (Generates one and caches it in the filesystem for persistence.)
     */
    private function publishNodeId(): void
    {
        if (config('cluster.node_id')) {
            return;
        }

        $path = storage_path('framework/cluster_node_id');

        if (file_exists($path)) {
            $nodeId = trim(file_get_contents($path));
        } else {
            $nodeId = (string) \Illuminate\Support\Str::uuid();
            @file_put_contents($path, $nodeId);
        }

        config(['cluster.node_id' => $nodeId]);
    }

    /**
     * Populate cluster runtime config from DB settings.
     *
     * If DB/runtime settings are temporarily unavailable during early bootstrap
     * (e.g. install/migrate), keep existing process config values in place.
     * This is bootstrap resilience only, not node-routing fallback logic.
     */
    private function hydrateRuntimeClusterConfig(): void
    {
        try {
            app(ClusterContext::class)->hydrateConfig();
        } catch (\Throwable $e) {
            // Do not switch node targets here; leave current config untouched.
            logger()->warning('Cluster runtime context hydration failed; using bootstrap config values only.', [
                'message' => mb_substr($e->getMessage(), 0, 220),
            ]);
        }
    }
}
