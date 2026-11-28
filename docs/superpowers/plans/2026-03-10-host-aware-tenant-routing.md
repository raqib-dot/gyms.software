# Host-Aware Tenant Routing Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Implement host-first tenant routing so active gyms own their root host for public pages, while software admin, gym operator, and member traffic move through explicit and canonical route families.

**Architecture:** Add a request-host resolution layer ahead of auth and tenant scope, remount operator and member app traffic under `/gym/*` and `/member/*`, and let tenant root render either a public website or a branded holding page based on package entitlement and publish state. Keep `TenantScope` focused on signed-in data access instead of using it to decide public host behavior.

**Tech Stack:** Laravel, Blade, existing middleware stack in `bootstrap/app.php`, feature tests with `php artisan test`, Tailwind-backed Blade views, existing cluster/BYOD host data on `gyms.subdomain` and `gyms.custom_domain`

---

## File Structure

### Create

- `app/Services/TenantHostResolver.php`
  Resolves the incoming host into master-host, tenant-subdomain, tenant-custom-domain, or unknown-host outcomes.

- `app/Support/TenantHostContext.php`
  Small immutable value object for resolved gym, host kind, canonical host, and surface permissions.

- `app/Http/Middleware/ResolveTenantHost.php`
  Runs early in the web middleware stack and binds the host context into the container/request lifecycle.

- `app/Http/Middleware/EnsureRouteSurface.php`
  Guards route families such as `master`, `tenant-public`, `tenant-gym`, and `tenant-member`.

- `app/Http/Controllers/TenantWebsiteController.php`
  Handles tenant root and initial public pages, including the polished holding-page fallback.

- `resources/views/tenant/holding.blade.php`
  Styled fallback page for active gyms that do not have an enabled/published website.

- `tests/Feature/TenantHostRoutingTest.php`
  Covers host resolution, canonical host redirects, tenant-root outcomes, and 404 behavior.

- `tests/Feature/TenantAuthSurfaceRoutingTest.php`
  Covers `/gym/login`, `/member/login`, wrong-host 404s, and prefixed unauthenticated redirects.

### Modify

- `bootstrap/app.php`
  Insert host-resolution middleware ahead of tenant scope and register any new aliases.

- `app/Http/Middleware/CanonicalHostRedirect.php`
  Extend beyond `www.*` normalization to enforce tenant canonical hosts.

- `app/Http/Middleware/TenantScope.php`
  Stop using guest requests to infer public host behavior and redirect invalid signed-in tenants to the correct prefixed login route.

- `app/Providers/AppServiceProvider.php`
  Allow `current_gym_model` and related helpers to read host context for guest/public tenant pages.

- `app/Http/Middleware/Authenticate.php`
  Redirect unauthenticated `/admin/*`, `/gym/*`, and `/member/*` requests to the correct prefixed login surfaces.

- `routes/web.php`
  Split root/master routes, tenant public routes, and prefixed tenant app routes.

- `routes/auth.php`
  Replace the old root login tree with explicit `admin`, `gym`, and `member` auth route families.

- `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
  Resolve three login surfaces and enforce the role-to-surface matrix.

- `app/Http/Requests/Auth/LoginRequest.php`
  Keep shared login mechanics while preserving meaningful auth-surface logging.

- `app/Http/Controllers/DashboardController.php`
  Redirect roles to `/gym/dashboard` or `/member/dashboard` instead of the legacy root dashboard surface.

- `resources/views/auth/login.blade.php`
  Make links, copy, and action targets work for `admin`, `gym`, and `member` surfaces.

- `app/Models/GymPackage.php`
  Add website feature-key support so package gating can use `Gym::hasFeature(...)`.

- `resources/views/admin/packages/partials/form.blade.php`
  Add the website-module package toggle.

- `tests/Feature/RootLandingByNodeRoleTest.php`
  Update the old root expectations so client/tenant roots no longer redirect to `/login`.

- `tests/Feature/AuthLoginSurfaceSeparationTest.php`
  Evolve existing login-surface assertions to the new `admin` vs `gym` vs `member` split.

- `tests/Feature/ClusterProvisionTenantSettingsMergeTest.php`
  Add coverage that tenant-managed `settings.website.*` survives partial merges.

- `tests/Feature/AdminGymChildNodeSettingsSyncTest.php`
  Add coverage that admin-side changes do not overwrite tenant-managed website configuration.

## Implementation Notes

- Reuse `withServerVariables(['HTTP_HOST' => '...'])` in feature tests to drive host-aware behavior.
- Prefer route names like `admin.login`, `gym.login`, `member.login`, `gym.dashboard`, and `member.dashboard`.
- Keep `users.role = member` as the member identity source. Do not introduce a new member auth table or guard in this cycle.
- Keep package entitlement in `GymPackage::features` and tenant configuration in `gyms.settings.website.*`.
- Do not preserve legacy tenant `/login` compatibility. The spec explicitly approved `404`.

## Chunk 1: Host Context And Canonical Routing

### Task 1: Add failing host-routing tests

**Files:**
- Create: `tests/Feature/TenantHostRoutingTest.php`
- Modify: `tests/Feature/RootLandingByNodeRoleTest.php`
- Test: `tests/Feature/TenantHostRoutingTest.php`

- [ ] **Step 1: Write the failing tests**

```php
public function test_active_tenant_platform_host_renders_holding_page_when_website_is_unavailable(): void
{
    config()->set('cluster.node_role', 'client');
    config()->set('cluster.cloudflare.base_domain', 'gyms.software');

    $gym = Gym::factory()->create([
        'subdomain' => 'flexfitness',
        'custom_domain' => null,
        'is_active' => true,
    ]);

    $this->withServerVariables(['HTTP_HOST' => 'flexfitness.gyms.software'])
        ->get('/')
        ->assertOk();
}
```

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/RootLandingByNodeRoleTest.php tests/Feature/TenantHostRoutingTest.php`

Expected: FAIL because `/` still redirects on non-admin nodes and tenant-host handling does not exist yet.

- [ ] **Step 3: Implement the host-resolution foundation**

```php
final class TenantHostResolver
{
    public function resolve(Request $request): TenantHostContext
    {
        // Match master host, custom domain, platform subdomain, or unknown host.
    }
}
```

Implementation checklist:
- create `app/Support/TenantHostContext.php`
- create `app/Services/TenantHostResolver.php`
- create `app/Http/Middleware/ResolveTenantHost.php`
- prepend `ResolveTenantHost` before `CanonicalHostRedirect` and `TenantScope` in `bootstrap/app.php`
- extend `CanonicalHostRedirect` to handle custom-domain canonicalization in addition to `www.*`
- update `AppServiceProvider` so `current_gym_model` can read the resolved host gym for guest/public requests

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/RootLandingByNodeRoleTest.php tests/Feature/TenantHostRoutingTest.php`

Expected: PASS for master-host marketing, tenant host resolution, canonical custom-domain redirect, and unknown/inactive host `404`.

- [ ] **Step 5: Commit**

```bash
git add bootstrap/app.php app/Services/TenantHostResolver.php app/Support/TenantHostContext.php app/Http/Middleware/ResolveTenantHost.php app/Http/Middleware/CanonicalHostRedirect.php app/Providers/AppServiceProvider.php tests/Feature/RootLandingByNodeRoleTest.php tests/Feature/TenantHostRoutingTest.php
git commit -m "feat: add host-aware tenant resolution"
```

### Task 2: Render tenant root outcomes

**Files:**
- Create: `app/Http/Controllers/TenantWebsiteController.php`
- Create: `resources/views/tenant/holding.blade.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/TenantHostRoutingTest.php`

- [ ] **Step 1: Extend the failing tests for root outcomes**

```php
public function test_unknown_host_returns_not_found(): void
{
    $this->withServerVariables(['HTTP_HOST' => 'missing.gyms.software'])
        ->get('/')
        ->assertNotFound();
}

public function test_active_tenant_with_unpublished_website_uses_same_holding_page(): void
{
    // Expect the holding page, not a partial website.
}
```

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/TenantHostRoutingTest.php`

Expected: FAIL because the tenant root still points at legacy route behavior and no holding-page view exists.

- [ ] **Step 3: Implement tenant-root rendering**

```php
Route::get('/', [TenantWebsiteController::class, 'root'])
    ->middleware('route.surface:root-entry');
```

Implementation checklist:
- make `routes/web.php` dispatch `/` through host context instead of raw node-role redirects
- add `TenantWebsiteController::root()` that returns:
  - platform marketing on master host
  - polished holding page for active tenant without enabled/published website
  - the tenant website response for published websites
  - `404` for unknown/inactive hosts
- build `resources/views/tenant/holding.blade.php` with centered gym branding and a styled `Powered by gyms.software` footer

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/TenantHostRoutingTest.php`

Expected: PASS for holding-page and `404` outcomes across resolved host states.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/TenantWebsiteController.php resources/views/tenant/holding.blade.php tests/Feature/TenantHostRoutingTest.php
git commit -m "feat: render tenant root by host state"
```

## Chunk 2: Route Partition And Auth Surfaces

### Task 3: Add failing tests for prefixed auth surfaces

**Files:**
- Create: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Modify: `tests/Feature/AuthLoginSurfaceSeparationTest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`

- [ ] **Step 1: Write the failing tests**

```php
public function test_tenant_host_gym_login_page_renders(): void
{
    $this->withServerVariables(['HTTP_HOST' => 'flexfitness.gyms.software'])
        ->get('/gym/login')
        ->assertOk();
}

public function test_tenant_host_root_login_returns_not_found(): void
{
    $this->withServerVariables(['HTTP_HOST' => 'flexfitness.gyms.software'])
        ->get('/login')
        ->assertNotFound();
}
```

Include cases for:
- master host `/admin/login` works
- master host `/login` is `404`
- tenant host `/admin/login` is `404`
- tenant host `/gym/login` works
- tenant host `/member/login` works
- custom-domain tenant `/gym/login` canonicalizes away from the platform subdomain

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php`

Expected: FAIL because `/gym/login` and `/member/login` do not exist, and `/login` still exists globally.

- [ ] **Step 3: Rebuild the auth route tree**

```php
Route::prefix('gym')->name('gym.')->group(function () {
    Route::get('/login', ...)->name('login');
});
```

Implementation checklist:
- replace root-level tenant auth routes in `routes/auth.php` with explicit `admin`, `gym`, and `member` families
- remove or neutralize the legacy fallback auth registration in `routes/web.php`
- update `AuthenticatedSessionController::resolveLoginSurface()` to return `admin`, `gym`, or `member`
- update `AuthenticatedSessionController::isAllowedLoginSurfaceForUser()` for the approved role matrix
- keep `web` guard usage intact

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php`

Expected: PASS for login-surface availability, 404s, and role mismatch behavior.

- [ ] **Step 5: Commit**

```bash
git add routes/auth.php routes/web.php app/Http/Controllers/Auth/AuthenticatedSessionController.php tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php
git commit -m "feat: separate admin gym and member auth surfaces"
```

### Task 4: Redirect unauthenticated traffic and post-login destinations correctly

**Files:**
- Modify: `app/Http/Middleware/Authenticate.php`
- Modify: `app/Http/Middleware/TenantScope.php`
- Modify: `app/Http/Controllers/DashboardController.php`
- Modify: `resources/views/auth/login.blade.php`
- Modify: `app/Http/Requests/Auth/LoginRequest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`

- [ ] **Step 1: Extend the tests for redirect destinations**

```php
public function test_guest_request_to_gym_dashboard_redirects_to_gym_login(): void
{
    $this->get('/gym/dashboard')->assertRedirect(route('gym.login', absolute: false));
}

public function test_member_logs_in_and_is_sent_to_member_dashboard(): void
{
    // Expect /member/dashboard.
}
```

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/TenantAuthSurfaceRoutingTest.php`

Expected: FAIL because unauthenticated redirects still point at `/login` and dashboard routing still assumes the legacy root app surface.

- [ ] **Step 3: Implement redirect and destination logic**

```php
protected function redirectTo($request): ?string
{
    return match (true) {
        $request->is('admin/*') => route('admin.login'),
        $request->is('gym/*') => route('gym.login'),
        $request->is('member/*') => route('member.login'),
        default => null,
    };
}
```

Implementation checklist:
- teach `Authenticate` to redirect by path family
- make invalid signed-in tenant handling in `TenantScope` avoid redirecting to the removed root login
- update `DashboardController` to branch software admin vs gym operator vs member destinations
- adapt `resources/views/auth/login.blade.php` so forgot-password/register/help links target the active surface
- update login/audit metadata in `LoginRequest` only where surface naming needs to stay meaningful

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/TenantAuthSurfaceRoutingTest.php`

Expected: PASS for unauthenticated redirects and role-specific post-login landings.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Middleware/Authenticate.php app/Http/Middleware/TenantScope.php app/Http/Controllers/DashboardController.php resources/views/auth/login.blade.php app/Http/Requests/Auth/LoginRequest.php tests/Feature/TenantAuthSurfaceRoutingTest.php
git commit -m "feat: route auth redirects by tenant surface"
```

## Chunk 3: Website Gating, Settings Safety, And Verification

### Task 5: Add website-module gating and preserve tenant website settings

**Files:**
- Modify: `app/Models/GymPackage.php`
- Modify: `resources/views/admin/packages/partials/form.blade.php`
- Modify: `tests/Feature/ClusterProvisionTenantSettingsMergeTest.php`
- Modify: `tests/Feature/AdminGymChildNodeSettingsSyncTest.php`
- Test: `tests/Feature/ClusterProvisionTenantSettingsMergeTest.php`

- [ ] **Step 1: Write the failing settings and package tests**

```php
public function test_package_has_feature_supports_website_module(): void
{
    $package = GymPackage::query()->create([
        'features' => ['website_enabled' => true],
    ]);

    $this->assertTrue($package->hasFeature('website_enabled'));
}
```

Also add assertions that:
- tenant-managed `settings.website.*` survives `/api/internal/tenants/provision` partial merges
- admin-side child-node sync payloads do not overwrite `settings.website.*`

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `php artisan test tests/Feature/ClusterProvisionTenantSettingsMergeTest.php tests/Feature/AdminGymChildNodeSettingsSyncTest.php`

Expected: FAIL because website feature handling and website-settings preservation are not yet explicitly covered.

- [ ] **Step 3: Implement the minimal package/settings changes**

```php
return match ($key) {
    'website' => (bool) data_get($features, 'website_enabled', false),
    'website_enabled' => (bool) data_get($features, 'website', false),
    default => false,
};
```

Implementation checklist:
- add website feature handling in `GymPackage::hasFeature()`
- add the website checkbox to the admin package form
- only change sync/merge code if the new preservation tests reveal a real overwrite path

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `php artisan test tests/Feature/ClusterProvisionTenantSettingsMergeTest.php tests/Feature/AdminGymChildNodeSettingsSyncTest.php`

Expected: PASS with `settings.website.*` preserved and package entitlement readable.

- [ ] **Step 5: Commit**

```bash
git add app/Models/GymPackage.php resources/views/admin/packages/partials/form.blade.php tests/Feature/ClusterProvisionTenantSettingsMergeTest.php tests/Feature/AdminGymChildNodeSettingsSyncTest.php
git commit -m "feat: add website module package gating"
```

### Task 6: Run the full routing-focused verification suite

**Files:**
- Modify: `tests/Feature/TenantHostRoutingTest.php` (if assertions need final tightening)
- Modify: `tests/Feature/TenantAuthSurfaceRoutingTest.php` (if assertions need final tightening)
- Test: `tests/Feature/RootLandingByNodeRoleTest.php`
- Test: `tests/Feature/TenantHostRoutingTest.php`
- Test: `tests/Feature/AuthLoginSurfaceSeparationTest.php`
- Test: `tests/Feature/TenantAuthSurfaceRoutingTest.php`
- Test: `tests/Feature/ClusterProvisionTenantSettingsMergeTest.php`
- Test: `tests/Feature/AdminGymChildNodeSettingsSyncTest.php`

- [ ] **Step 1: Run the focused regression suite**

Run:

```bash
php artisan test tests/Feature/RootLandingByNodeRoleTest.php tests/Feature/TenantHostRoutingTest.php tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php tests/Feature/ClusterProvisionTenantSettingsMergeTest.php tests/Feature/AdminGymChildNodeSettingsSyncTest.php
```

Expected: PASS across root rendering, auth-surface partitioning, and settings preservation.

- [ ] **Step 2: Fix any failing assertions or redirect mismatches**

Typical fixes should stay inside:
- `routes/web.php`
- `routes/auth.php`
- `app/Http/Middleware/Authenticate.php`
- `app/Http/Middleware/CanonicalHostRedirect.php`
- `app/Http/Controllers/Auth/AuthenticatedSessionController.php`

- [ ] **Step 3: Re-run the focused regression suite**

Run:

```bash
php artisan test tests/Feature/RootLandingByNodeRoleTest.php tests/Feature/TenantHostRoutingTest.php tests/Feature/AuthLoginSurfaceSeparationTest.php tests/Feature/TenantAuthSurfaceRoutingTest.php tests/Feature/ClusterProvisionTenantSettingsMergeTest.php tests/Feature/AdminGymChildNodeSettingsSyncTest.php
```

Expected: PASS with no route regressions.

- [ ] **Step 4: Run a broader auth and host sanity pass**

Run:

```bash
php artisan test --filter=Login
php artisan test --filter=Root
```

Expected: PASS for adjacent auth/root tests that were not edited directly.

- [ ] **Step 5: Commit**

```bash
git add app routes resources/views tests
git commit -m "test: verify host-aware tenant routing rollout"
```
