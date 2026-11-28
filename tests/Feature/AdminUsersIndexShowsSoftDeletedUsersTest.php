<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminUsersIndexShowsSoftDeletedUsersTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function all_users_page_bootstraps_react_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Premium Fitness',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Paul Roberts',
            'email' => 'paul@premiumfitness.one',
            'created_at' => now()->subDay(),
            'last_login_at' => now()->subHours(2),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response->assertOk();
        $response->assertSee('id="admin-users-root"', false);
        $response->assertSee('id="admin-users-props"', false);
        $response->assertSee('data-admin-users-entry="resources/js/admin-users/index.jsx"', false);
        $response->assertSee('Paul Roberts');
        $response->assertSee('Premium Fitness');
        $response->assertSee('"roleDistribution"', false);
        $response->assertDontSee('app-filter-bar', false);
    }

    #[Test]
    public function it_displays_soft_deleted_users_in_the_admin_index(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create();

        $activeUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Active Visibility User',
        ]);

        $deletedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Deleted Visibility User',
        ]);
        $deletedUser->delete();

        $response = $this->actingAs($admin)
            ->get(route('admin.users.index'));

        $response->assertOk();
        $response->assertSee($activeUser->name);
        $response->assertSee($deletedUser->name);
        $response->assertSee('Soft Deleted');
    }

    #[Test]
    public function deleted_status_filter_only_shows_soft_deleted_users(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create();

        $activeUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Filter Active User',
        ]);

        $deletedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Filter Deleted User',
        ]);
        $deletedUser->delete();

        $response = $this->actingAs($admin)
            ->get(route('admin.users.index', ['status' => 'deleted']));

        $response->assertOk();
        $response->assertSee($deletedUser->name);
        $response->assertDontSee($activeUser->name);
    }

    #[Test]
    public function purge_soft_deleted_endpoint_permanently_deletes_soft_deleted_users(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create();

        $softDeletedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'name' => 'Purge Target User',
        ]);
        $softDeletedUser->delete();

        $this->assertSoftDeleted('users', [
            'id' => $softDeletedUser->id,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.users.purge-soft-deleted'));

        $response->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseMissing('users', [
            'id' => $softDeletedUser->id,
        ]);
    }
}
