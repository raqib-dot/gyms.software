<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_EMAIL = 'admin@gymsoftware.pro';

    private const DEFAULT_EMAIL = 'admin@gyms.software';

    private const DEFAULT_PASSWORD = '122122123';

    public function test_it_migrates_the_legacy_software_admin_in_place(): void
    {
        $uuid = (string) Str::uuid();
        $legacyAdmin = User::factory()->create([
            'uuid' => $uuid,
            'email' => self::LEGACY_EMAIL,
            'password' => Hash::make('old-password'),
            'role' => 'member',
            'is_active' => false,
            'approved_at' => null,
        ]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', self::DEFAULT_EMAIL)->sole();

        $this->assertSame($legacyAdmin->id, $admin->id);
        $this->assertSame($uuid, $admin->uuid);
        $this->assertSame(User::ROLE_SOFTWARE_ADMIN, $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNotNull($admin->approved_at);
        $this->assertTrue(Hash::check(self::DEFAULT_PASSWORD, $admin->password));
        $this->assertNull(User::query()->where('email', self::LEGACY_EMAIL)->first());
        $this->assertSame(1, User::query()->where('email', self::DEFAULT_EMAIL)->count());
    }

    public function test_it_removes_a_separate_legacy_login_when_the_replacement_exists(): void
    {
        User::factory()->create(['email' => self::LEGACY_EMAIL]);
        $replacement = User::factory()->create([
            'email' => self::DEFAULT_EMAIL,
            'role' => 'member',
            'is_active' => false,
            'approved_at' => null,
        ]);

        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', self::DEFAULT_EMAIL)->sole();

        $this->assertSame($replacement->id, $admin->id);
        $this->assertSame(User::ROLE_SOFTWARE_ADMIN, $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNotNull($admin->approved_at);
        $this->assertTrue(Hash::check(self::DEFAULT_PASSWORD, $admin->password));
        $this->assertNull(User::query()->where('email', self::LEGACY_EMAIL)->first());
    }
}
