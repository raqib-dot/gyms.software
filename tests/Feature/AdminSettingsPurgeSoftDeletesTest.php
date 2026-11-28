<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminSettingsPurgeSoftDeletesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function non_software_admin_cannot_purge_soft_deletes(): void
    {
        $gym = Gym::factory()->create();

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($user);

        $response = $this->post(route('admin.settings.purge-soft-deletes'), [
            'confirm_text' => 'PURGE',
        ]);

        $response->assertStatus(403);
    }

    #[Test]
    public function software_admin_can_purge_soft_deleted_rows(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create();
        $softDeletedGym = Gym::factory()->create();

        $softDeletedGym->delete();

        $this->assertSoftDeleted('gyms', [
            'id' => $softDeletedGym->id,
        ]);

        $softDeletedUser = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $softDeletedUser->delete();

        $this->assertSoftDeleted('users', [
            'id' => $softDeletedUser->id,
        ]);

        $this->actingAs($admin);

        $response = $this->post(route('admin.settings.purge-soft-deletes'), [
            'confirm_text' => 'PURGE',
        ]);

        $response->assertRedirect(route('admin.settings.index'));

        $this->assertDatabaseMissing('gyms', [
            'id' => $softDeletedGym->id,
        ]);

        $this->assertDatabaseMissing('users', [
            'id' => $softDeletedUser->id,
        ]);
    }
}
