<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    private const LEGACY_SOFTWARE_ADMIN_EMAIL = 'admin@gymsoftware.pro';

    private const DEFAULT_SOFTWARE_ADMIN_EMAIL = 'admin@gym.software';

    private const DEFAULT_SOFTWARE_ADMIN_PASSWORD = '122122123';

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(GymPackageSeeder::class);
        $this->call(ReachAutomationSeeder::class);

        $this->seedDefaultSoftwareAdmin();

        // Create or update test member user
        User::updateOrCreate(
            ['email' => 'wajid@gym.software'],
            [
                'uuid' => \Illuminate\Support\Str::uuid(),
                'name' => 'Wajid Akhtar',
                'first_name' => 'Wajid',
                'last_name' => 'Akhtar',
                'email_verified_at' => now(),
                'password' => \Illuminate\Support\Facades\Hash::make('flexflex1022'),
                'role' => 'member',
                'is_active' => true,
                'approved_at' => now(),
                'approved_by' => null,
            ]
        );

    }

    private function seedDefaultSoftwareAdmin(): void
    {
        $legacyAdmin = User::query()
            ->where('email', self::LEGACY_SOFTWARE_ADMIN_EMAIL)
            ->first();
        $defaultAdmin = User::withTrashed()
            ->where('email', self::DEFAULT_SOFTWARE_ADMIN_EMAIL)
            ->first();

        if ($defaultAdmin === null && $legacyAdmin !== null) {
            $defaultAdmin = $legacyAdmin;
        } else {
            $legacyAdmin?->delete();
            $defaultAdmin ??= new User;
        }

        if ($defaultAdmin->trashed()) {
            $defaultAdmin->restore();
        }

        $defaultAdmin->uuid ??= (string) Str::uuid();
        $defaultAdmin->fill([
            'name' => 'Software Admin',
            'first_name' => 'Software',
            'last_name' => 'Admin',
            'email' => self::DEFAULT_SOFTWARE_ADMIN_EMAIL,
            'email_verified_at' => now(),
            'password' => Hash::make(self::DEFAULT_SOFTWARE_ADMIN_PASSWORD),
            'role' => User::ROLE_SOFTWARE_ADMIN,
            'is_active' => true,
            // Seeded software admin should never be blocked by the approval gate.
            'approved_at' => now(),
            'approved_by' => null,
        ]);
        $defaultAdmin->save();
    }
}
