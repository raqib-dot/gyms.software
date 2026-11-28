# Member Portal Foundation Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the first dedicated member portal surface on tenant/custom domains so existing member users can sign in and view a polished read-only dashboard, visits, billing history, profile details, and class bookings.

**Architecture:** Introduce a tenant-only `/member/*` route group protected by a dedicated member-surface middleware, then render all member pages from a shared `MemberPortalViewModelBuilder` instead of reading raw relationships inside Blade. Keep the phase server-rendered with Blade and reuse existing `User`, `Membership`, `Payment`, `CheckIn`, `ClassBooking`, `MemberQrPayload`, and `QrCodeService` primitives.

**Tech Stack:** Laravel 11 bootstrap middleware config, Blade, existing session auth, existing tenant/custom-domain routing, `User` / `Membership` / `Payment` / `CheckIn` / `ClassBooking` models, PHPUnit feature/unit tests

---

## File Structure

### Create

- `app/Http/Middleware/EnsureMemberPortalUser.php`
  Restricts authenticated `/member/*` routes to real member accounts and redirects wrong-role users to their correct surface.

- `app/Http/Controllers/MemberPortal/MemberPortalController.php`
  Thin read-only controller for `dashboard`, `visits`, `billing`, `profile`, and `bookings`.

- `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
  Normalizes member portal data from existing Eloquent relationships and shared services.

- `resources/views/member-portal/layout.blade.php`
  Shared member portal shell, branded for the tenant host.

- `resources/views/member-portal/partials/nav.blade.php`
  Navigation that hides unavailable pages such as bookings when classes are not enabled.

- `resources/views/member-portal/dashboard.blade.php`
- `resources/views/member-portal/visits.blade.php`
- `resources/views/member-portal/billing.blade.php`
- `resources/views/member-portal/profile.blade.php`
- `resources/views/member-portal/bookings.blade.php`
  Read-only member pages.

- `tests/Feature/MemberPortalAccessTest.php`
  Tenant-only routing, guest redirect, and wrong-role protection for `/member/*`.

- `tests/Feature/MemberPortalDashboardTest.php`
  Dashboard rendering, inactive membership state, QR/PIN card behavior, and summary cards.

- `tests/Feature/MemberPortalHistoryPagesTest.php`
  Visits, billing, and profile rendering plus empty states.

- `tests/Feature/MemberPortalBookingsTest.php`
  Read-only bookings rendering, hidden navigation, and classes-module gating.

- `tests/Unit/MemberPortalViewModelBuilderTest.php`
  Builder normalization tests independent of Blade output.

### Modify

- `bootstrap/app.php`
  Register the new member-portal middleware alias.

- `routes/web.php`
  Replace the current placeholder member route with a dedicated tenant-only route group ordered so `route.surface:tenant` runs before auth redirects.

- `app/Http/Controllers/DashboardController.php`
  Remove the obsolete placeholder member action once `/member/dashboard` is fully moved to the new controller.

- `tests/Feature/TenantAuthSurfaceRoutingTest.php`
  Extend canonical-host and member-surface route assertions beyond the login page.

### Delete

- `resources/views/dashboard/member.blade.php`
  Remove the temporary placeholder once the real member portal is wired in.

## Implementation Notes

- Use `@superpowers/test-driven-development` for each task and `@superpowers/verification-before-completion` before claiming completion.
- Keep all `/member/*` routes tenant-only with `route.surface:tenant`; member pages must not exist on the master host.
- Route middleware order matters. Define the member group so tenant-surface rejection happens before `Authenticate` tries to send master-host guests to `/member/login`.
- Reuse `App\Support\MemberQrPayload` and `App\Services\QrCodeService` for the QR access card. Do not add new QR persistence.
- Current `users.pin_code` values are hashed. Phase A should show a PIN status card (`PIN set` / masked display) rather than revealing the stored digits.
- Use the existing custom-domain canonical redirect behavior instead of creating new domain logic for the member portal.
- Bookings remain read-only in this phase. No book, cancel, renew, or messaging actions should be added.

## Chunk 1: Surface Protection And Shared Data Model

### Task 1: Move `/member/*` to a dedicated tenant-only controller layer

**Files:**
- Create: `app/Http/Middleware/EnsureMemberPortalUser.php`
- Create: `app/Http/Controllers/MemberPortal/MemberPortalController.php`
- Create: `tests/Feature/MemberPortalAccessTest.php`
- Modify: `bootstrap/app.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/DashboardController.php`
- Modify: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Delete: `resources/views/dashboard/member.blade.php`
- Test: `tests/Feature/MemberPortalAccessTest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`

- [ ] **Step 1: Write the failing access and routing tests**

```php
public function test_master_host_member_dashboard_returns_not_found(): void
{
    config(['cluster.node_role' => 'admin']);

    $this->get('https://gyms.software/member/dashboard')
        ->assertNotFound();
}

public function test_authenticated_owner_is_redirected_away_from_member_portal(): void
{
    $response = $this->actingAs($owner)
        ->get('http://flexfitness.gyms.software/member/dashboard');

    $response->assertRedirect('/gym/dashboard');
}
```

Also add:
- guest tenant request to `/member/dashboard` redirects to `/member/login`
- authenticated member can reach `/member/dashboard`
- platform subdomain `/member/dashboard` redirects to the custom domain when `custom_domain` is set

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalAccessTest.php tests\\Feature\\TenantAuthSurfaceRoutingTest.php`

Expected: FAIL because the current `/member/dashboard` route lives inside the generic authenticated group, the placeholder controller is still in `DashboardController`, and there is no member-only middleware.

- [ ] **Step 3: Implement the route group, middleware alias, and thin controller scaffold**

```php
Route::prefix('member')
    ->name('member.')
    ->middleware(['route.surface:tenant', 'auth', 'auth.ip_block', 'member.portal'])
    ->group(function () {
        Route::get('/dashboard', [MemberPortalController::class, 'dashboard'])->name('dashboard');
    });
```

```php
final class EnsureMemberPortalUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user?->isMember()) {
            return $next($request);
        }

        if ($user?->isSoftwareAdmin()) {
            return redirect()->route('dashboard');
        }

        return redirect()->route('gym.dashboard');
    }
}
```

Implementation checklist:
- register a `member.portal` alias in `bootstrap/app.php`
- move member routes out of the broad authenticated group so `route.surface:tenant` executes first
- create `MemberPortalController` with a minimal `dashboard()` response or stub view so access tests pass before the polished dashboard lands in Task 3
- remove `DashboardController::memberDashboard()`
- delete the placeholder `resources/views/dashboard/member.blade.php`

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalAccessTest.php tests\\Feature\\TenantAuthSurfaceRoutingTest.php`

Expected: PASS for tenant-only access, guest redirect, wrong-role redirects, and canonical custom-domain behavior on `/member/dashboard`.

- [ ] **Step 5: Commit**

```bash
git add bootstrap/app.php routes/web.php app/Http/Middleware/EnsureMemberPortalUser.php app/Http/Controllers/MemberPortal/MemberPortalController.php app/Http/Controllers/DashboardController.php tests/Feature/MemberPortalAccessTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php
git rm resources/views/dashboard/member.blade.php
git commit -m "feat: add member portal route protection"
```

### Task 2: Build the shared member portal view model

**Files:**
- Create: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Create: `tests/Unit/MemberPortalViewModelBuilderTest.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberPortalController.php`
- Test: `tests/Unit/MemberPortalViewModelBuilderTest.php`

- [ ] **Step 1: Write the failing view-model tests**

```php
public function test_dashboard_view_model_uses_active_membership_and_builds_member_qr(): void
{
    $payload = app(MemberPortalViewModelBuilder::class)->dashboard($member);

    $this->assertSame('Flex Fitness', $payload['gym']['name']);
    $this->assertSame('active', $payload['membership']['status']);
    $this->assertStringStartsWith('m1.', $payload['qr']['payload']);
    $this->assertTrue($payload['pin']['is_set']);
    $this->assertSame('•••••', $payload['pin']['display']);
}
```

Also add:
- latest membership fallback when no active membership exists
- recent visits and recent payments normalization
- bookings summary when classes are enabled
- bookings hidden flag when classes are disabled
- QR SVG gracefully falls back when `QrCodeService` returns `null`

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\MemberPortalViewModelBuilderTest.php`

Expected: FAIL because no builder exists and the controller cannot yet compose the shared member data contract.

- [ ] **Step 3: Implement the builder and wire the controller to it**

```php
final class MemberPortalViewModelBuilder
{
    public function dashboard(User $member): array
    {
        $membership = $member->activeMembership()->with('membershipPlan')->first()
            ?? $member->latestMembership()->with('membershipPlan')->first();

        return [
            'gym' => [...],
            'member' => [...],
            'membership' => [...],
            'qr' => [...],
            'pin' => ['is_set' => filled($member->pin_code), 'display' => '•••••'],
        ];
    }
}
```

Implementation checklist:
- normalize shared gym/member identity used by every page
- use `MemberQrPayload::build()` plus `QrCodeService::svg()` for the QR card
- normalize membership, visits, payments, and booking-summary data
- expose booleans such as `has_active_membership`, `classes_enabled`, `show_bookings_nav`, `has_visits`, and `has_payments`
- make the controller delegate to the builder instead of assembling page data inline

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\MemberPortalViewModelBuilderTest.php tests\\Feature\\MemberPortalAccessTest.php`

Expected: PASS with a normalized payload ready for Blade rendering and no regression in route protection.

- [ ] **Step 5: Commit**

```bash
git add app/Support/MemberPortal/MemberPortalViewModelBuilder.php app/Http/Controllers/MemberPortal/MemberPortalController.php tests/Unit/MemberPortalViewModelBuilderTest.php
git commit -m "feat: add member portal view model"
```

## Chunk 2: Core Read-Only Member Pages

### Task 3: Build the shared member shell and dashboard page

**Files:**
- Create: `resources/views/member-portal/layout.blade.php`
- Create: `resources/views/member-portal/partials/nav.blade.php`
- Create: `resources/views/member-portal/dashboard.blade.php`
- Create: `tests/Feature/MemberPortalDashboardTest.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberPortalController.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Test: `tests/Feature/MemberPortalDashboardTest.php`

- [ ] **Step 1: Write the failing dashboard rendering tests**

```php
public function test_member_dashboard_shows_membership_qr_pin_and_recent_activity(): void
{
    $response = $this->actingAs($member)
        ->get('http://flexfitness.gyms.software/member/dashboard');

    $response->assertOk();
    $response->assertSee('Member Portal');
    $response->assertSee('Recent visits');
    $response->assertSee('Billing history');
    $response->assertSee('PIN set');
}
```

Also add:
- inactive membership state renders intentionally
- dashboard shows next upcoming booking summary when classes are enabled
- dashboard hides booking summary when classes are disabled

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalDashboardTest.php`

Expected: FAIL because there is no member portal layout, dashboard view, or polished summary rendering yet.

- [ ] **Step 3: Implement the shared layout, navigation, and dashboard**

Implementation checklist:
- create a branded `resources/views/member-portal/layout.blade.php`
- render nav links for dashboard, visits, billing, profile, and conditional bookings
- build dashboard cards for membership, QR access, PIN status, recent visits, recent payments, and next bookings
- handle empty/inactive states with deliberate copy rather than blank tables

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalDashboardTest.php tests\\Unit\\MemberPortalViewModelBuilderTest.php`

Expected: PASS with the real member dashboard rendering from the shared view model.

- [ ] **Step 5: Commit**

```bash
git add resources/views/member-portal/layout.blade.php resources/views/member-portal/partials/nav.blade.php resources/views/member-portal/dashboard.blade.php app/Http/Controllers/MemberPortal/MemberPortalController.php app/Support/MemberPortal/MemberPortalViewModelBuilder.php tests/Feature/MemberPortalDashboardTest.php
git commit -m "feat: add member portal dashboard"
```

### Task 4: Add visits, billing, and profile pages

**Files:**
- Create: `resources/views/member-portal/visits.blade.php`
- Create: `resources/views/member-portal/billing.blade.php`
- Create: `resources/views/member-portal/profile.blade.php`
- Create: `tests/Feature/MemberPortalHistoryPagesTest.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberPortalController.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Test: `tests/Feature/MemberPortalHistoryPagesTest.php`

- [ ] **Step 1: Write the failing page tests**

```php
public function test_member_can_view_visits_billing_and_profile_pages(): void
{
    $this->actingAs($member)->get($this->tenantUrl('/member/visits'))->assertOk();
    $this->actingAs($member)->get($this->tenantUrl('/member/billing'))->assertOk();
    $this->actingAs($member)->get($this->tenantUrl('/member/profile'))->assertOk();
}
```

Also add:
- visits page empty state for a new member
- billing page empty state when there are no payments
- billing page shows latest membership when there is no active membership
- profile page renders emergency contact details when present

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalHistoryPagesTest.php`

Expected: FAIL because only `/member/dashboard` exists and the remaining member pages are unimplemented.

- [ ] **Step 3: Implement the routes, controller actions, and Blade pages**

```php
Route::get('/visits', [MemberPortalController::class, 'visits'])->name('visits');
Route::get('/billing', [MemberPortalController::class, 'billing'])->name('billing');
Route::get('/profile', [MemberPortalController::class, 'profile'])->name('profile');
```

Implementation checklist:
- add the three new member routes inside the protected member group
- paginate visits and payments using the builder/controller boundary cleanly
- reuse the shared member layout for consistent navigation
- show intentional empty states instead of blank grids or missing sections

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalHistoryPagesTest.php tests\\Feature\\MemberPortalDashboardTest.php`

Expected: PASS for visits, billing, and profile rendering, including empty-state coverage.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/MemberPortal/MemberPortalController.php app/Support/MemberPortal/MemberPortalViewModelBuilder.php resources/views/member-portal/visits.blade.php resources/views/member-portal/billing.blade.php resources/views/member-portal/profile.blade.php tests/Feature/MemberPortalHistoryPagesTest.php
git commit -m "feat: add member portal history pages"
```

## Chunk 3: Bookings And Regression Coverage

### Task 5: Add the read-only bookings page and finish routing regressions

**Files:**
- Create: `resources/views/member-portal/bookings.blade.php`
- Create: `tests/Feature/MemberPortalBookingsTest.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/MemberPortal/MemberPortalController.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Modify: `resources/views/member-portal/partials/nav.blade.php`
- Modify: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Test: `tests/Feature/MemberPortalBookingsTest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`

- [ ] **Step 1: Write the failing bookings and canonical-host tests**

```php
public function test_bookings_page_is_available_when_classes_feature_is_enabled(): void
{
    $response = $this->actingAs($member)
        ->get('http://flexfitness.gyms.software/member/bookings');

    $response->assertOk();
    $response->assertSee('Upcoming classes');
    $response->assertSee('Confirmed');
}
```

Also add:
- bookings nav item is hidden when classes are disabled
- `/member/bookings` returns `404` when classes are disabled
- custom-domain redirect preserves `/member/bookings`
- empty-state copy for members with no bookings

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalBookingsTest.php tests\\Feature\\TenantAuthSurfaceRoutingTest.php`

Expected: FAIL because there is no bookings route/page, no classes-module gating, and no canonical-host coverage beyond login/dashboard.

- [ ] **Step 3: Implement the bookings route, page, and gating**

Implementation checklist:
- add `/member/bookings` to the protected member route group
- in the controller or builder, `abort(404)` when `!$member->gym?->hasFeature('classes')`
- normalize upcoming and recent bookings from `ClassBooking` + `classSchedule`
- render statuses: confirmed, waitlisted, attended, cancelled, no-show
- update the shared nav and dashboard summaries to use the same `show_bookings_nav` flag

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalBookingsTest.php tests\\Feature\\TenantAuthSurfaceRoutingTest.php`

Expected: PASS for classes-aware bookings rendering, hidden nav, 404 gating, and canonical-host redirects.

- [ ] **Step 5: Run the member portal verification sweep**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortalAccessTest.php tests\\Feature\\MemberPortalDashboardTest.php tests\\Feature\\MemberPortalHistoryPagesTest.php tests\\Feature\\MemberPortalBookingsTest.php tests\\Feature\\TenantAuthSurfaceRoutingTest.php tests\\Unit\\MemberPortalViewModelBuilderTest.php`

Expected: PASS across the complete member portal foundation surface.

- [ ] **Step 6: Commit**

```bash
git add routes/web.php app/Http/Controllers/MemberPortal/MemberPortalController.php app/Support/MemberPortal/MemberPortalViewModelBuilder.php resources/views/member-portal/bookings.blade.php resources/views/member-portal/partials/nav.blade.php tests/Feature/MemberPortalBookingsTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php
git commit -m "feat: add member portal bookings page"
```

Plan complete and saved to `docs/superpowers/plans/2026-03-11-member-portal-foundation.md`. Ready to execute?
