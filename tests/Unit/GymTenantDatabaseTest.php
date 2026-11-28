<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use Tests\TestCase;

class GymTenantDatabaseTest extends TestCase
{
    #[Test]
    public function it_auto_generates_tenant_database_on_create_when_missing(): void
    {
        $gym = Gym::factory()->create([
            'tenant_database' => null,
        ]);

        $this->assertNotEmpty($gym->tenant_database);
        $this->assertSame('gym_' . str_replace('-', '', (string) $gym->uuid), $gym->tenant_database);
    }

    #[Test]
    public function it_allows_mass_assignment_of_tenant_database(): void
    {
        $gym = Gym::factory()->create();

        $gym->update([
            'tenant_database' => 'gym_custom_schema',
        ]);

        $gym->refresh();

        $this->assertSame('gym_custom_schema', $gym->tenant_database);
    }
}
