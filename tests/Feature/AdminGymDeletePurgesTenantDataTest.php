<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminGymDeletePurgesTenantDataTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function deleting_a_gym_purges_tenant_rows_in_single_db_mode(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create();
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
        ]);

        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($admin)
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.index'));

        $this->assertDatabaseMissing('gyms', [
            'id' => $gym->id,
        ]);

        $this->assertDatabaseMissing('gym_classes', [
            'id' => $gymClass->id,
        ]);

        $this->assertDatabaseMissing('class_schedules', [
            'id' => $schedule->id,
        ]);

        $this->assertDatabaseMissing('users', [
            'id' => $member->id,
        ]);
    }

    #[Test]
    public function deleting_remote_gym_aborts_when_remote_purge_fails(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);

        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/purge-single-db*' => Http::response([
                'success' => false,
                'message' => 'simulated purge failure',
            ], 500),
        ]);

        $response = $this->actingAs($admin)
            ->from(route('admin.gyms.show', $gym))
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.show', $gym));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('gyms', [
            'id' => $gym->id,
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'gym_id' => $gym->id,
        ]);
    }

    #[Test]
    public function deleting_a_gym_removes_associated_media_files(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        Storage::fake('local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'logo_path' => 'gym-media/logos/gym-logo.png',
            'banner_path' => 'gym-media/banners/gym-banner.png',
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'photo_path' => 'member-photos/member-1.jpg',
            'avatar_path' => 'avatars/member-1.jpg',
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'image_path' => 'class-images/class-1.jpg',
            'thumbnail_path' => 'class-images/class-1-thumb.jpg',
        ]);

        DB::table('webcam_captures')->insert([
            'gym_id' => $gym->id,
            'terminal_id' => null,
            'user_id' => $member->id,
            'check_in_id' => null,
            's3_key' => 'webcam-captures/capture-1.jpg',
            'local_path' => 'webcam-captures/capture-1.jpg',
            'reason' => 'manual_capture',
            'captured_at' => now(),
            'reviewed' => false,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'notes' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $paths = [
            (string) $gym->logo_path,
            (string) $gym->banner_path,
            (string) $member->photo_path,
            (string) $member->avatar_path,
            (string) $gymClass->image_path,
            (string) $gymClass->thumbnail_path,
            'webcam-captures/capture-1.jpg',
        ];

        foreach ($paths as $path) {
            Storage::disk('local')->put($path, 'test-file');
            Storage::disk('local')->assertExists($path);
        }

        $response = $this->actingAs($admin)
            ->delete(route('admin.gyms.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.index'));
        $response->assertSessionHas('success');

        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
    }
}
