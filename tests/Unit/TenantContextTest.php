<?php

namespace Tests\Unit;

use App\Services\TenantContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    #[Test]
    public function it_clears_active_tenant_runtime_bindings(): void
    {
        app()->instance('base_app_timezone', 'UTC');
        app()->instance('current_gym', 123);
        app()->instance('tenant_gym_ids', [123]);
        app()->instance('linked_gym_ids', [123, 456]);
        app()->instance('tenant_connection_name', 'tenant');
        app()->instance('tenant_database', 'gym_123');
        app()->instance('current_gym_model', (object) ['id' => 123]);

        config()->set('app.timezone', 'Europe/London');
        date_default_timezone_set('Europe/London');

        TenantContext::clearCurrentGym();

        $this->assertFalse(app()->has('current_gym'));
        $this->assertFalse(app()->has('tenant_gym_ids'));
        $this->assertFalse(app()->has('linked_gym_ids'));
        $this->assertFalse(app()->has('tenant_connection_name'));
        $this->assertFalse(app()->has('tenant_database'));
        $this->assertNull(app('current_gym_model'));
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
    }
}
