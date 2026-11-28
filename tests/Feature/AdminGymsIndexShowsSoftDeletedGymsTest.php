<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymsIndexShowsSoftDeletedGymsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_displays_soft_deleted_gyms_in_the_admin_index(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $activeGym = Gym::factory()->create([
            'name' => 'Active Visibility Gym',
        ]);

        $deletedGym = Gym::factory()->create([
            'name' => 'Deleted Visibility Gym',
        ]);
        $deletedGym->delete();

        $response = $this->actingAs($admin)
            ->get(route('admin.gyms.index'));

        $response->assertOk();
        $response->assertSee($activeGym->name);
        $response->assertSee($deletedGym->name);
        $response->assertSee('Soft Deleted');
    }

    #[Test]
    public function deleted_status_filter_only_shows_soft_deleted_gyms(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $activeGym = Gym::factory()->create([
            'name' => 'Filter Active Gym',
        ]);

        $deletedGym = Gym::factory()->create([
            'name' => 'Filter Deleted Gym',
        ]);
        $deletedGym->delete();

        $response = $this->actingAs($admin)
            ->get(route('admin.gyms.index', ['status' => 'deleted']));

        $response->assertOk();

        $rows = collect($response->viewData('adminGymsPayload')['table']['rows']);
        $names = $rows->pluck('name');

        $this->assertTrue($names->contains($deletedGym->name));
        $this->assertFalse($names->contains($activeGym->name));
        $this->assertSame(
            'Soft Deleted',
            $rows->firstWhere('name', $deletedGym->name)['status']['label']
        );
    }

    #[Test]
    public function purge_soft_deleted_endpoint_removes_soft_deleted_gyms(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $softDeletedGym = Gym::factory()->create([
            'name' => 'Endpoint Purge Gym',
        ]);
        $softDeletedGym->delete();

        $this->assertSoftDeleted('gyms', [
            'id' => $softDeletedGym->id,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.purge-soft-deleted'));

        $response->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', [
            'id' => $softDeletedGym->id,
        ]);
    }
}
