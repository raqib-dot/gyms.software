# Master-Node Gym Login Resume Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let gym owners use master-host `/gym/login` as an auth-only entrypoint that either resumes pre-onboarding or hands provisioned owners off to their tenant URL, while keeping password recovery on the same surface.

**Architecture:** Loosen route-surface gating only for the gym login endpoints, then centralize the master-host owner decision in auth controllers. Pre-onboarding owners stay local and resume onboarding; provisioned owners get a dedicated master-host handoff page instead of app access. Recovery views/controllers carry a small `surface=gym` hint so the flow returns to `/gym/login`.

**Tech Stack:** Laravel, Blade, existing auth controllers and middleware, PHPUnit feature tests, Tailwind-backed Blade views

---

## File Structure

### Create

- `resources/views/auth/gym-owner-handoff.blade.php`
  Master-host handoff page for provisioned gym owners, with tenant-host CTA and branded copy.

### Modify

- `routes/auth.php`
  Allow gym login routes on both master and tenant hosts, but keep the rest of the route families unchanged.

- `app/Http/Middleware/EnsureRouteSurface.php`
  Support a surface mode that allows master-or-tenant auth entry routes without exposing unrelated pages.

- `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
  Enforce master-host gym-owner-only auth, resume pre-onboarding owners locally, and redirect provisioned owners to the new handoff page.

- `app/Http/Controllers/Auth/WebAuthnController.php`
  Apply the same master-host gym-owner auth policy for passkey login.

- `app/Http/Controllers/Auth/PasswordResetLinkController.php`
  Pass surface context into the forgot-password view.

- `app/Http/Controllers/Auth/NewPasswordController.php`
  Preserve surface context across reset, expired-link, and success redirects.

- `resources/views/auth/login.blade.php`
  Send the gym login forgot-password link with `surface=gym`.

- `resources/views/auth/tenant-login.blade.php`
  Send the tenant gym login forgot-password link with `surface=gym`.

- `resources/views/auth/forgot-password.blade.php`
  Return users to the correct sign-in surface.

- `resources/views/auth/reset-password.blade.php`
  Preserve the active auth surface through password reset submission.

- `resources/views/auth/reset-password-expired.blade.php`
  Preserve the active auth surface when requesting a fresh reset link.

- `tests/Feature/TenantAuthSurfaceRoutingTest.php`
  Cover master-host `/gym/login` rendering and continued tenant-host behavior.

- `tests/Feature/AdminNodeLoginRestrictionTest.php`
  Cover pre-onboarding resume, provisioned owner handoff, and master-host non-owner blocking.

- `tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`
  Cover gym-surface redirect after successful password reset.

## Chunk 1: Route Access And Failing Tests

### Task 1: Add failing route and login-behavior tests

**Files:**
- Modify: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Modify: `tests/Feature/AdminNodeLoginRestrictionTest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Test: `tests/Feature/AdminNodeLoginRestrictionTest.php`

- [ ] **Step 1: Write the failing route-surface tests**

Add coverage that:

```php
public function test_master_host_gym_login_page_renders(): void
{
    config(['cluster.node_role' => 'admin']);

    $response = $this->get('https://gyms.software/gym/login');

    $response->assertOk();
    $response->assertSee('Email address');
}
```

Also add:
- pre-onboarding owner on master-host `/gym/login` redirects to `route('register.packages.show')`
- provisioned owner on master-host `/gym/login` redirects to a new handoff route
- staff user on master-host `/gym/login` is rejected

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/TenantAuthSurfaceRoutingTest.php tests/Feature/AdminNodeLoginRestrictionTest.php`

Expected: FAIL because master-host `/gym/login` is currently blocked by route surface rules and the post-login handoff route does not exist.

## Chunk 2: Implement Master-Host Gym Login Resume/Handoff

### Task 2: Open the auth route and add the handoff experience

**Files:**
- Modify: `routes/auth.php`
- Modify: `app/Http/Middleware/EnsureRouteSurface.php`
- Modify: `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- Modify: `app/Http/Controllers/Auth/WebAuthnController.php`
- Create: `resources/views/auth/gym-owner-handoff.blade.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Test: `tests/Feature/AdminNodeLoginRestrictionTest.php`

- [ ] **Step 1: Implement the route-surface opening**

Allow `/gym/login` GET/POST to run on master or tenant hosts only, without opening the rest of `/gym/*`.

- [ ] **Step 2: Implement the master-host gym-owner auth decision**

Add minimal logic so:
- non-owners cannot use master-host `/gym/login`
- pre-onboarding, unassigned owners resume registration
- provisioned owners redirect to the handoff page

- [ ] **Step 3: Build the handoff page**

Create a modern branded page with:
- gym name and tenant URL
- primary CTA to open the tenant host
- explanatory copy that future sign-in should happen there

- [ ] **Step 4: Run targeted tests to verify they pass**

Run: `php artisan test tests/Feature/TenantAuthSurfaceRoutingTest.php tests/Feature/AdminNodeLoginRestrictionTest.php`

Expected: PASS.

## Chunk 3: Keep Password Recovery On The Gym Surface

### Task 3: Add failing recovery-flow tests and implement surface-aware redirects

**Files:**
- Modify: `tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`
- Modify: `app/Http/Controllers/Auth/PasswordResetLinkController.php`
- Modify: `app/Http/Controllers/Auth/NewPasswordController.php`
- Modify: `resources/views/auth/login.blade.php`
- Modify: `resources/views/auth/tenant-login.blade.php`
- Modify: `resources/views/auth/forgot-password.blade.php`
- Modify: `resources/views/auth/reset-password.blade.php`
- Modify: `resources/views/auth/reset-password-expired.blade.php`
- Test: `tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`

- [ ] **Step 1: Write the failing recovery tests**

Add coverage that:
- gym-surface forgot-password page links back to `/gym/login`
- successful password reset from `surface=gym` redirects to `/gym/login`

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`

Expected: FAIL because reset success currently redirects to `route('login')`.

- [ ] **Step 3: Implement the surface-aware recovery flow**

Propagate `surface=gym` through the views/controllers and resolve sign-in links accordingly.

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`

Expected: PASS.

## Chunk 4: Verification

### Task 4: Run focused regression coverage

**Files:**
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Test: `tests/Feature/AdminNodeLoginRestrictionTest.php`
- Test: `tests/Feature/AuthLoginSurfaceSeparationTest.php`
- Test: `tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`

- [ ] **Step 1: Run the focused auth suite**

Run: `php artisan test tests/Feature/TenantAuthSurfaceRoutingTest.php tests/Feature/AdminNodeLoginRestrictionTest.php tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/RemoteGymOwnerPasswordResetSyncTest.php`

Expected: PASS with master-host gym-owner resume/handoff and gym-surface recovery behavior preserved.
