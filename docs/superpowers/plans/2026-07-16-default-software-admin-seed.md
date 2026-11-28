# Default Software Administrator Seed Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the legacy default administrator login with `admin@gymsoftware.pro`, enforce the supplied seeded password and `software_admin` role, and safely migrate an existing legacy account.

**Architecture:** Keep the behavior inside `DatabaseSeeder`, where the default account is already managed. Resolve the legacy and replacement accounts before applying account attributes: migrate the legacy model in place when possible, otherwise update the replacement model and soft-delete a separate legacy duplicate so it can no longer authenticate.

**Tech Stack:** PHP 8.2, Laravel 12, Eloquent, PHPUnit 11, Laravel `RefreshDatabase`.

## Global Constraints

- Preserve the legacy user's database ID and UUID when it is migrated in place.
- Store the supplied plaintext password only as Laravel's secure password hash.
- Leave the test member seed and all other seeders unchanged.
- Rerunning `DatabaseSeeder` must leave exactly one active-scope account at `admin@gymsoftware.pro` and none at `admin@gyms.software`.

---

### Task 1: Repair the software administrator login test fixture

**Files:**
- Modify: `tests/Feature/SoftwareAdminLoginTest.php`

**Interfaces:**
- Consumes: `App\Models\ServerNode`, `App\Models\User`, `route.surface:master`, and the admin guard.
- Produces: a deterministic master-host login test with a registered admin-node fixture.

- [ ] **Step 1: Reproduce the existing failure**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/SoftwareAdminLoginTest.php
```

Expected before the fixture fix: FAIL because a relative `/admin/login` request resolves as an unknown host and `route.surface:master` returns 404.

- [ ] **Step 2: Establish the master-host fixture**

Configure `app.url`, `cluster.admin_url`, and `cluster.node_role`, create a `ServerNode` whose `is_admin_node` value is true, assign its UUID to `cluster.admin_node_uuid`, and post to the absolute `https://gyms.software/admin/login` URL. Keep the existing assertions proving the unapproved software administrator authenticates through the admin guard.

- [ ] **Step 3: Verify the repaired test**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/SoftwareAdminLoginTest.php
```

Expected: 1 test and 5 assertions pass.

### Task 2: Test and implement the default software administrator migration

**Files:**
- Create: `tests/Feature/DatabaseSeederTest.php`
- Modify: `database/seeders/DatabaseSeeder.php`

**Interfaces:**
- Consumes: `App\Models\User`, Eloquent soft deletes, Laravel's `Hash::make()` and `Hash::check()`, and `Database\Seeders\DatabaseSeeder`.
- Produces: idempotent `DatabaseSeeder::run(): void` behavior that migrates or updates the default software administrator.

- [ ] **Step 1: Write focused failing tests**

Create `tests/Feature/DatabaseSeederTest.php` with migration and duplicate-account coverage:

```php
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

    private const LEGACY_EMAIL = 'admin@gyms.software';
    private const DEFAULT_EMAIL = 'admin@gymsoftware.pro';
    private const DEFAULT_PASSWORD = 'oNe!R3p0B£UPB!Nuu8!';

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
```

- [ ] **Step 2: Run the focused test to verify RED**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/DatabaseSeederTest.php
```

Expected: both tests fail because the current seeder still creates or updates `admin@gyms.software` and does not create `admin@gymsoftware.pro`.

- [ ] **Step 3: Implement the minimal migration behavior**

In `database/seeders/DatabaseSeeder.php`, add constants and replace the current default-admin `User::updateOrCreate(...)` block with a call to a focused private method:

```php
private const LEGACY_SOFTWARE_ADMIN_EMAIL = 'admin@gyms.software';
private const DEFAULT_SOFTWARE_ADMIN_EMAIL = 'admin@gymsoftware.pro';
private const DEFAULT_SOFTWARE_ADMIN_PASSWORD = 'oNe!R3p0B£UPB!Nuu8!';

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
        $defaultAdmin ??= new User();
    }

    if ($defaultAdmin->trashed()) {
        $defaultAdmin->restore();
    }

    $defaultAdmin->uuid ??= (string) \Illuminate\Support\Str::uuid();
    $defaultAdmin->fill([
        'name' => 'Software Admin',
        'first_name' => 'Software',
        'last_name' => 'Admin',
        'email' => self::DEFAULT_SOFTWARE_ADMIN_EMAIL,
        'email_verified_at' => now(),
        'password' => \Illuminate\Support\Facades\Hash::make(self::DEFAULT_SOFTWARE_ADMIN_PASSWORD),
        'role' => User::ROLE_SOFTWARE_ADMIN,
        'is_active' => true,
        'approved_at' => now(),
        'approved_by' => null,
    ]);
    $defaultAdmin->save();
}
```

At the existing default-admin location in `run()`, invoke:

```php
$this->seedDefaultSoftwareAdmin();
```

Do not modify the test member block.

- [ ] **Step 4: Run focused tests to verify GREEN**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/DatabaseSeederTest.php
```

Expected: 2 tests pass with no failures or warnings.

- [ ] **Step 5: Format the changed PHP files**

Run:

```powershell
vendor/bin/pint database/seeders/DatabaseSeeder.php tests/Feature/DatabaseSeederTest.php
```

Expected: Pint exits successfully and changes only formatting in the two scoped PHP files.

- [ ] **Step 6: Re-run focused tests after formatting**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/DatabaseSeederTest.php
```

Expected: 2 tests pass with no failures or warnings.

- [ ] **Step 7: Run regression verification**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit --no-coverage tests/Feature/DatabaseSeederTest.php tests/Feature/GymPackageSeederTest.php tests/Feature/SoftwareAdminLoginTest.php
```

Expected: all selected tests pass with no failures or warnings.

- [ ] **Step 8: Inspect and commit the scoped implementation**

Run:

```powershell
git diff --check
git diff -- database/seeders/DatabaseSeeder.php tests/Feature/DatabaseSeederTest.php
git add database/seeders/DatabaseSeeder.php tests/Feature/DatabaseSeederTest.php tests/Feature/SoftwareAdminLoginTest.php docs/superpowers/plans/2026-07-16-default-software-admin-seed.md
git commit -m "fix: migrate default software admin seed"
```

Expected: the diff contains only the approved admin seed behavior, its tests, and this plan; the commit succeeds without staging unrelated files.
