<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Setting;
use App\Services\ClusterContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RequireClusterRoleMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('cluster.role:admin')
            ->get('/_test/cluster-role-admin', fn () => response('ok', 200));
    }

    #[Test]
    public function admin_role_can_access_admin_scoped_route(): void
    {
        Setting::set('cluster.runtime_role', 'admin');
        app(ClusterContext::class)->hydrateConfig();

        $this->get('/_test/cluster-role-admin')->assertOk();
    }

    #[Test]
    public function client_role_receives_not_found_for_admin_scoped_route(): void
    {
        Setting::set('cluster.runtime_role', 'client');
        app(ClusterContext::class)->hydrateConfig();

        $this->get('/_test/cluster-role-admin')->assertNotFound();
    }
}
