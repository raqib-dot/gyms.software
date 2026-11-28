# Admin All Gyms Premium Redesign Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Redesign the software-admin `All Gyms` page into a premium card-table hybrid that is easier to scan while preserving all current admin actions and data points.

**Architecture:** Keep the page server-rendered in Blade and reuse the existing `AdminGymController@index` data contract. Limit implementation primarily to the view layer so the redesign improves hierarchy, spacing, and styling without changing workflows or route behavior.

**Tech Stack:** Laravel Blade, Tailwind CSS utilities, PHPUnit feature tests, existing admin layout/components

---

### Task 1: Lock The Current Render Contract With A Focused Feature Test

**Files:**
- Create: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`
- Modify: `resources/views/admin/gyms/index.blade.php`

**Step 1: Write the failing test**

Create a focused admin page test that proves the route still renders the important page contract:

```php
<?php

namespace Tests\Feature\Admin;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymsIndexRedesignTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_can_view_all_gyms_page_with_key_controls_and_row_data(): void
    {
        $admin = User::factory()->create(['role' => 'software_admin']);
        $gym = Gym::factory()->create([
            'name' => 'North Studio',
            'email' => 'hello@north.test',
            'city' => 'London',
            'postcode' => 'E1 1AA',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();
        $response->assertSee('All Gyms');
        $response->assertSee('Add New Gym');
        $response->assertSee('Search gyms');
        $response->assertSee('All Status');
        $response->assertSee('North Studio');
        $response->assertSee('hello@north.test');
        $response->assertSee('Active');
        $response->assertSee('View');
        $response->assertSee('Edit');
    }
}
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: FAIL because the current markup still uses the old search placeholder and/or final structure does not yet match the new premium contract.

**Step 3: Write minimal implementation**

Update the page copy and visible structure in `resources/views/admin/gyms/index.blade.php` so the test contract exists before deeper styling work.

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add tests/Feature/Admin/AdminGymsIndexRedesignTest.php resources/views/admin/gyms/index.blade.php
git commit -m "test: lock all gyms redesign render contract"
```

### Task 2: Redesign The Header And Top Filter Strip

**Files:**
- Modify: `resources/views/admin/gyms/index.blade.php`
- Test: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Write the failing test**

Add assertions that the page shows the new top-level hierarchy and filter-strip language:

```php
$response->assertSee('Manage all registered gyms in the system');
$response->assertSee('Search gyms, email, or city');
$response->assertSee('Status');
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php --filter top`

Expected: FAIL because the header/filter wording and polished structure are not in place yet.

**Step 3: Write minimal implementation**

In `resources/views/admin/gyms/index.blade.php`:
- replace the plain header wrapper with a premium hero/header container
- keep `Add New Gym` in the page header
- rebuild the search and status controls into a single rounded horizontal strip
- make the search input wider and visually primary

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: redesign admin gyms header and filters"
```

### Task 3: Convert Dense Table Rows Into A Premium Card-Table Hybrid

**Files:**
- Modify: `resources/views/admin/gyms/index.blade.php`
- Test: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Write the failing test**

Add assertions for the important row content staying visible together:

```php
$response->assertSee('North Studio');
$response->assertSee('hello@north.test');
$response->assertSee('View');
$response->assertSee('Magic Login');
$response->assertSee('Edit');
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: FAIL once you tighten expectations around the redesigned row grouping or copied labels.

**Step 3: Write minimal implementation**

In `resources/views/admin/gyms/index.blade.php`:
- keep the outer table/list semantics
- soften the list surface
- increase row height and padding
- make gym identity the most prominent block
- stack email directly beneath the gym name
- apply gentler hover states and rounded row treatment

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: redesign admin gyms rows into card table"
```

### Task 4: Simplify Hostname, Server, Status, And Action Styling

**Files:**
- Modify: `resources/views/admin/gyms/index.blade.php`
- Test: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Write the failing test**

Add assertions that keep hostname/server/status visible without changing behavior:

```php
$response->assertSee('Active');
$response->assertSee('Soft Deleted');
$response->assertSee('Disabled');
```

If convenient, create multiple fixture gyms so the page includes active/inactive/deleted states in one render.

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: FAIL if the new simplified state presentation has not been implemented yet.

**Step 3: Write minimal implementation**

In `resources/views/admin/gyms/index.blade.php`:
- reduce badge color noise
- keep hostname visible but quieter
- keep server visible but de-emphasized
- tighten action grouping
- make `View` feel primary, `Magic Login` secondary, `Edit` tertiary

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: simplify admin gyms metadata and actions"
```

### Task 5: Redesign The Soft-Deleted Warning Card

**Files:**
- Modify: `resources/views/admin/gyms/index.blade.php`
- Test: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Write the failing test**

Add a fixture that creates soft-deleted gyms and assert the admin warning still renders:

```php
$response->assertSee('Soft-deleted data detected');
$response->assertSee('Delete soft-deleted data now');
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: FAIL if the redesigned alert card wording/structure is not yet aligned.

**Step 3: Write minimal implementation**

In `resources/views/admin/gyms/index.blade.php`:
- keep the warning and purge action
- redesign the container with cleaner spacing and calmer visual weight
- keep the details expander intact

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: redesign admin gyms soft delete warning card"
```

### Task 6: Polish The Empty State And Pagination Surface

**Files:**
- Modify: `resources/views/admin/gyms/index.blade.php`
- Test: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Write the failing test**

Add an empty-state test:

```php
public function test_all_gyms_page_shows_polished_empty_state_when_no_gyms_exist(): void
{
    $admin = User::factory()->create(['role' => 'software_admin']);

    $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

    $response->assertOk();
    $response->assertSee('No gyms found');
    $response->assertSee('Add New Gym');
}
```

**Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: FAIL if the empty state and CTA arrangement have changed but the assertions are ahead of the implementation.

**Step 3: Write minimal implementation**

In `resources/views/admin/gyms/index.blade.php`:
- refine the empty-state block
- ensure pagination sits neatly in the redesigned outer surface
- keep the page visually balanced in both empty and populated states

**Step 4: Run test to verify it passes**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: polish admin gyms empty state and pagination"
```

### Task 7: Final Verification And Cleanup

**Files:**
- Verify: `resources/views/admin/gyms/index.blade.php`
- Verify: `tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

**Step 1: Run the focused redesign test file**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminGymsIndexRedesignTest.php`

Expected: PASS

**Step 2: Run a wider admin gym regression slice**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\AdminGymMagicLoginTest.php tests\Feature\AdminGymMemberImportSettingTest.php tests\Feature\AdminGymDefaultNodeAssignmentTest.php`

Expected: PASS, or document any unrelated pre-existing failures before moving on.

**Step 3: Run a Blade safety check**

Run: `php -l resources/views/admin/gyms/index.blade.php`

Expected: either clean output or skip if `php -l` is not meaningful for Blade in this environment.

**Step 4: Review the final diff**

Run: `git diff -- resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php`

Expected: only the intended UI and test changes

**Step 5: Commit**

```bash
git add resources/views/admin/gyms/index.blade.php tests/Feature/Admin/AdminGymsIndexRedesignTest.php
git commit -m "feat: refresh admin all gyms dashboard"
```

Plan complete and saved to `docs/plans/2026-04-19-admin-all-gyms-premium-redesign.md`. Two execution options:

**1. Subagent-Driven (this session)** - I dispatch fresh subagent per task, review between tasks, fast iteration

**2. Parallel Session (separate)** - Open new session with executing-plans, batch execution with checkpoints

**Which approach?**
