<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use App\Services\Offline\OfflineMirrorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staff till PINs stay on the gym's server.
 *
 * A till PIN approves refunds and discounts and is only 4 to 6 digits, so its
 * hash is quick to crack. The PC in the gym never checks one, so it has no
 * reason to hold them.
 */
class OfflineTillPinRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_09_27_160000_clear_till_pin_hashes_on_offline_hubs.php';

    #[Test]
    public function an_owners_and_a_managers_till_pin_hash_never_go_down_to_the_gym_pc(): void
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $manager = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_MANAGER]);
        foreach ([$owner, $manager] as $user) {
            $user->forceFill(['till_pin_hash' => Hash::make('4821')])->save();
        }

        // Rows still being written this second are held back, so age them first.
        DB::table('users')->update(['updated_at' => now()->subMinutes(5)]);

        $rows = app(OfflineMirrorService::class)
            ->page((int) $gym->id, 'users', ['since_at' => null, 'since_id' => 0], 50)['rows'];

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('till_pin_hash', $row);
        }
    }

    #[Test]
    public function the_repair_clears_hashes_already_on_a_hub_and_leaves_the_server_alone(): void
    {
        $gym = Gym::factory()->create();
        $manager = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_MANAGER]);
        $manager->forceFill(['till_pin_hash' => Hash::make('4821')])->save();

        $migration = require database_path('migrations/'.self::MIGRATION);

        // On the gym's server these are the real PINs.
        config()->set('offline.role', 'cloud');
        $migration->up();
        $this->assertNotNull(DB::table('users')->where('id', $manager->id)->value('till_pin_hash'));

        config()->set('offline.role', 'hub');
        $migration->up();
        $this->assertNull(DB::table('users')->where('id', $manager->id)->value('till_pin_hash'));

        // Running it again changes nothing.
        $migration->up();
        $this->assertNull(DB::table('users')->where('id', $manager->id)->value('till_pin_hash'));
    }
}
