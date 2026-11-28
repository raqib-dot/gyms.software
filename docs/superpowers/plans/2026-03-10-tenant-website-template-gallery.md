# Tenant Website Template Gallery Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build a six-template tenant website gallery with owner-side configuration, public template rendering, module-aware public pages, and locally served template photography.

**Architecture:** Introduce a shared website data contract and template registry so all public templates render from one normalized payload instead of bespoke query logic. Add a dedicated owner website settings surface under gym settings, then expand tenant public routing from the root holding-page entry into published template pages that respect package entitlement, website status, and data/module availability.

**Tech Stack:** Laravel, Blade, existing host-aware tenant routing, `gyms.settings.website.*`, existing `Gym`, `GymClass`, `ClassSchedule`, `MembershipPlan` models, feature/unit tests with PHPUnit, locally stored static assets under the app

---

## File Structure

### Create

- `app/Support/Website/WebsiteTemplateRegistry.php`
  Central source of truth for available templates, metadata, preview labels, page support, and local preview asset paths.

- `app/Support/Website/WebsiteViewModelBuilder.php`
  Builds the normalized public website payload from `Gym`, classes, schedules, plans, contact details, and website overrides.

- `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
  Validates owner-side website configuration updates cleanly outside `SettingsController`.

- `resources/views/settings/website.blade.php`
  Owner UI for template selection, light overrides, page toggles, and publish controls.

- `resources/views/tenant/templates/layout.blade.php`
  Shared public website shell used by all templates.

- `resources/views/tenant/templates/partials/`
  Shared building blocks for hero, nav, section wrappers, cards, page headers, etc.

- `resources/views/tenant/templates/strength/`
- `resources/views/tenant/templates/boutique/`
- `resources/views/tenant/templates/yoga/`
- `resources/views/tenant/templates/functional/`
- `resources/views/tenant/templates/combat/`
- `resources/views/tenant/templates/wellness/`
  Template-specific page views for `home`, `classes`, `memberships`, and `contact`.

- `tests/Unit/WebsiteTemplateRegistryTest.php`
  Registry metadata and local-asset assertions.

- `tests/Feature/SettingsWebsiteConfigurationTest.php`
  Owner website settings persistence, entitlement gating, and validation.

- `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
  Template rendering at tenant root and page routes.

- `tests/Feature/TenantWebsiteAssetPolicyTest.php`
  Guards against hotlinked template/gallery assets in rendered output.

- `public/images/website-templates/`
  Downloaded, locally served gallery and template photography.

- `docs/website-assets/pexels-manifest.json`
  Internal manifest of downloaded template imagery, original Pexels source URLs, and photographer attribution.

### Modify

- `app/Http/Controllers/TenantWebsiteController.php`
  Replace placeholder published response with view-model-driven template rendering.

- `app/Http/Controllers/SettingsController.php`
  Add website settings page + update action using the new request class and website config namespace.

- `routes/web.php`
  Add tenant public routes for `/classes`, `/memberships`, and `/contact`, plus owner-side website settings routes.

- `resources/views/settings/index.blade.php`
  Add the website module entry card to the settings dashboard.

- `tests/Feature/TenantHostRoutingTest.php`
  Tighten holding-page vs published-template expectations where needed.

- `tests/Feature/AdminPackageWebsiteFeatureTest.php`
  Extend assertions so owner website settings routes are only useful when the website package feature is enabled.

## Implementation Notes

- Keep `gyms.settings.website.*` as the only owner-managed website configuration namespace.
- Do not add a separate website CMS table in this phase.
- Default content should come from existing gym/class/plan/contact data; owner overrides remain intentionally light.
- Public website pages must 404 when disabled, unpublished, or missing required data/module support.
- All gallery and template stock imagery must be local. No `pexels.com` or `images.pexels.com` URLs may appear in rendered HTML.
- When a gym uploads override media later, serve that from local app-managed storage, not third-party URLs.

## Chunk 1: Shared Website Engine Foundation

### Task 1: Add failing registry and template rendering tests

**Files:**
- Create: `tests/Unit/WebsiteTemplateRegistryTest.php`
- Create: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- Modify: `tests/Feature/TenantHostRoutingTest.php`
- Test: `tests/Unit/WebsiteTemplateRegistryTest.php`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Write the failing registry tests**

```php
public function test_registry_exposes_all_six_templates(): void
{
    $templates = app(WebsiteTemplateRegistry::class)->all();

    $this->assertCount(6, $templates);
    $this->assertSame([
        'strength',
        'boutique',
        'yoga',
        'functional',
        'combat',
        'wellness',
    ], array_values(array_map(fn (array $template) => $template['key'], $templates)));
}
```

Also assert:
- each template exposes a local preview image path
- each template declares supported pages

- [ ] **Step 2: Write the failing tenant rendering tests**

```php
public function test_published_tenant_root_renders_selected_template_homepage(): void
{
    // Create website-enabled gym with settings.website.template_key = strength
    // Expect rendered HTML, not "Tenant website root"
}
```

Also add:
- draft tenant still uses holding page
- published tenant with unknown template falls back to a safe default template

- [ ] **Step 3: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\WebsiteTemplateRegistryTest.php tests\\Feature\\TenantWebsiteTemplateRenderingTest.php tests\\Feature\\TenantHostRoutingTest.php`

Expected: FAIL because no registry, no public template rendering, and published tenant root still returns placeholder content.

- [ ] **Step 4: Implement the shared website engine foundation**

```php
final class WebsiteTemplateRegistry
{
    public function all(): array
    {
        return [
            // six template definitions with metadata + local preview assets
        ];
    }
}
```

Implementation checklist:
- create `app/Support/Website/WebsiteTemplateRegistry.php`
- create `app/Support/Website/WebsiteViewModelBuilder.php`
- make `TenantWebsiteController` use the registry + view-model builder for published tenants
- keep holding-page fallback intact for draft or non-entitled tenants

- [ ] **Step 5: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\WebsiteTemplateRegistryTest.php tests\\Feature\\TenantWebsiteTemplateRenderingTest.php tests\\Feature\\TenantHostRoutingTest.php`

Expected: PASS for registry metadata, template selection, and published-vs-holding behavior.

- [ ] **Step 6: Commit**

```bash
git add app/Support/Website/WebsiteTemplateRegistry.php app/Support/Website/WebsiteViewModelBuilder.php app/Http/Controllers/TenantWebsiteController.php tests/Unit/WebsiteTemplateRegistryTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantHostRoutingTest.php
git commit -m "feat: add tenant website template registry"
```

### Task 2: Normalize the website view model from existing data

**Files:**
- Modify: `app/Support/Website/WebsiteViewModelBuilder.php`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Extend the failing feature tests for auto-populated content**

```php
public function test_template_homepage_uses_existing_gym_class_and_membership_data(): void
{
    // Seed gym profile, visible plans, visible classes, and website settings.
    // Assert the rendered page includes the gym name, a class name, and a plan name.
}
```

Also assert:
- hero copy falls back to gym-derived defaults when overrides are missing
- light overrides replace only the intended fields

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: FAIL because the view model is not yet populating classes, plans, hours, and overrides.

- [ ] **Step 3: Implement the normalized website view model**

Implementation checklist:
- collect gym branding/contact/location/opening-hours data
- collect visible membership plans from `MembershipPlan`
- collect featured/visible classes and upcoming schedules from `GymClass` + `ClassSchedule`
- merge shared website overrides from `settings.website.overrides.*`
- emit booleans for page visibility eligibility such as `has_public_classes` and `has_public_memberships`

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: PASS with public content sourced from existing models and owner overrides applied narrowly.

- [ ] **Step 5: Commit**

```bash
git add app/Support/Website/WebsiteViewModelBuilder.php tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: build tenant website view model from gym data"
```

## Chunk 2: Owner Website Configuration Surface

### Task 3: Add failing owner website settings tests

**Files:**
- Create: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `resources/views/settings/index.blade.php`
- Test: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing settings tests**

```php
public function test_gym_owner_can_open_website_settings_when_website_feature_is_enabled(): void
{
    // Expect GET /settings/website returns 200 for entitled owner.
}
```

Also add:
- non-entitled gyms get redirected back with a useful message
- owner can persist `template_key`, `status`, page toggles, and light overrides
- invalid template key is rejected

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SettingsWebsiteConfigurationTest.php tests\\Feature\\AdminPackageWebsiteFeatureTest.php`

Expected: FAIL because no website settings routes or update logic exist yet.

- [ ] **Step 3: Implement owner website settings routes and controller actions**

```php
Route::get('/settings/website', [SettingsController::class, 'website'])->name('settings.website');
Route::put('/settings/website', [SettingsController::class, 'updateWebsite'])->name('settings.website.update');
```

Implementation checklist:
- add website settings routes
- create `UpdateWebsiteSettingsRequest`
- add `website()` and `updateWebsite()` to `SettingsController`
- add the website card to `resources/views/settings/index.blade.php`
- gate the page behind `Gym::hasFeature('website')`

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SettingsWebsiteConfigurationTest.php tests\\Feature\\AdminPackageWebsiteFeatureTest.php`

Expected: PASS for route access, entitlement gating, and settings persistence.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/SettingsController.php app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php resources/views/settings/index.blade.php tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/AdminPackageWebsiteFeatureTest.php
git commit -m "feat: add owner website configuration routes"
```

### Task 4: Build the owner gallery/settings UI

**Files:**
- Create: `resources/views/settings/website.blade.php`
- Modify: `app/Support/Website/WebsiteTemplateRegistry.php`
- Test: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Extend the failing settings tests for UI expectations**

```php
public function test_website_settings_page_lists_all_templates_and_tabs(): void
{
    // Expect template cards plus Template / Content / Pages / Publish sections.
}
```

Also assert:
- all six templates appear
- page toggles appear
- preview image paths are local

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SettingsWebsiteConfigurationTest.php`

Expected: FAIL because the view does not exist and the gallery UI is not rendered.

- [ ] **Step 3: Implement the owner website settings page**

Implementation checklist:
- create `resources/views/settings/website.blade.php`
- render gallery cards from `WebsiteTemplateRegistry`
- render the four configuration areas:
  - Template
  - Content
  - Pages
  - Publish
- keep this structured and polished, not a builder UI

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SettingsWebsiteConfigurationTest.php`

Expected: PASS for template gallery visibility and settings form affordances.

- [ ] **Step 5: Commit**

```bash
git add resources/views/settings/website.blade.php app/Support/Website/WebsiteTemplateRegistry.php tests/Feature/SettingsWebsiteConfigurationTest.php
git commit -m "feat: add tenant website template gallery settings UI"
```

## Chunk 3: Public Template Pages And Local Asset Policy

### Task 5: Add failing public page routing tests

**Files:**
- Modify: `routes/web.php`
- Modify: `app/Http/Controllers/TenantWebsiteController.php`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Extend the failing feature tests for public pages**

```php
public function test_published_tenant_can_render_classes_memberships_and_contact_pages(): void
{
    // Expect /classes, /memberships, and /contact to render on tenant host when enabled and data-backed.
}
```

Also add:
- disabled page returns `404`
- page with missing required data returns `404`
- nav hides disabled or unavailable pages

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: FAIL because tenant public page routes beyond `/` do not exist yet.

- [ ] **Step 3: Implement public page routes and controller rendering**

Implementation checklist:
- add tenant public routes for `/classes`, `/memberships`, and `/contact`
- keep these routes host-aware and tenant-only
- have `TenantWebsiteController` render the selected template page for each route
- enforce publish state, page toggle state, and data/module availability before rendering

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: PASS for enabled public pages and page-level `404` behavior.

- [ ] **Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/TenantWebsiteController.php tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: render tenant website public pages"
```

### Task 6: Deliver the six polished template families

**Files:**
- Create: `resources/views/tenant/templates/layout.blade.php`
- Create: `resources/views/tenant/templates/partials/*`
- Create: `resources/views/tenant/templates/strength/*`
- Create: `resources/views/tenant/templates/boutique/*`
- Create: `resources/views/tenant/templates/yoga/*`
- Create: `resources/views/tenant/templates/functional/*`
- Create: `resources/views/tenant/templates/combat/*`
- Create: `resources/views/tenant/templates/wellness/*`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Extend the failing rendering tests for template differentiation**

```php
public function test_each_template_renders_its_own_visual_identity_marker(): void
{
    // Switch template_key and assert template-specific labels/classes/headlines.
}
```

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: FAIL because the template directories and differentiated rendering do not exist yet.

- [ ] **Step 3: Implement the six template families**

Implementation checklist:
- create a shared website shell under `resources/views/tenant/templates/layout.blade.php`
- create shared partials only where they reduce repetition without flattening template identity
- implement all six template families with genuinely different composition, typography, and visual rhythm
- ensure each template works on desktop and mobile

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: PASS for template selection and differentiated rendering assertions.

- [ ] **Step 5: Commit**

```bash
git add resources/views/tenant/templates tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: add six tenant website templates"
```

### Task 7: Add local template assets and enforce the no-hotlink rule

**Files:**
- Create: `tests/Feature/TenantWebsiteAssetPolicyTest.php`
- Create: `public/images/website-templates/`
- Create: `docs/website-assets/pexels-manifest.json`
- Test: `tests/Feature/TenantWebsiteAssetPolicyTest.php`

- [ ] **Step 1: Write the failing asset policy tests**

```php
public function test_template_gallery_and_public_pages_do_not_hotlink_pexels_assets(): void
{
    // Assert rendered HTML does not contain pexels.com or images.pexels.com.
}
```

Also assert:
- gallery preview images use local paths
- public template images use local paths

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteAssetPolicyTest.php tests\\Feature\\SettingsWebsiteConfigurationTest.php tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: FAIL because no local template asset set or no-hotlink assertions exist yet.

- [ ] **Step 3: Download and integrate local template assets**

Implementation checklist:
- choose polished Pexels imagery for each template family
- download the chosen images locally into `public/images/website-templates/`
- add `docs/website-assets/pexels-manifest.json` with source URLs and photographer attribution
- update template registry and views to reference only local asset paths

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsiteAssetPolicyTest.php tests\\Feature\\SettingsWebsiteConfigurationTest.php tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: PASS with no external Pexels URLs in rendered markup.

- [ ] **Step 5: Commit**

```bash
git add public/images/website-templates docs/website-assets/pexels-manifest.json app/Support/Website/WebsiteTemplateRegistry.php resources/views/settings/website.blade.php resources/views/tenant/templates tests/Feature/TenantWebsiteAssetPolicyTest.php tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: add local assets for tenant website templates"
```

## Chunk 4: Verification And Stabilization

### Task 8: Run the focused regression suite

**Files:**
- Modify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php` (only if assertions need final tightening)
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php` (only if assertions need final tightening)
- Test: `tests/Feature/TenantHostRoutingTest.php`
- Test: `tests/Unit/WebsiteTemplateRegistryTest.php`
- Test: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- Test: `tests/Feature/TenantWebsiteAssetPolicyTest.php`
- Test: `tests/Feature/AdminPackageWebsiteFeatureTest.php`

- [ ] **Step 1: Run the focused gallery suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\TenantHostRoutingTest.php tests\Unit\WebsiteTemplateRegistryTest.php tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\TenantWebsiteTemplateRenderingTest.php tests\Feature\TenantWebsiteAssetPolicyTest.php tests\Feature\AdminPackageWebsiteFeatureTest.php
```

Expected: PASS for owner configuration, tenant rendering, page gating, and local asset policy.

- [ ] **Step 2: Fix any failing assertions or route mismatches**

Typical fixes should stay inside:
- `routes/web.php`
- `app/Http/Controllers/TenantWebsiteController.php`
- `app/Http/Controllers/SettingsController.php`
- `app/Support/Website/WebsiteTemplateRegistry.php`
- `app/Support/Website/WebsiteViewModelBuilder.php`
- `resources/views/settings/website.blade.php`
- `resources/views/tenant/templates/*`

- [ ] **Step 3: Re-run the focused gallery suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\TenantHostRoutingTest.php tests\Unit\WebsiteTemplateRegistryTest.php tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\TenantWebsiteTemplateRenderingTest.php tests\Feature\TenantWebsiteAssetPolicyTest.php tests\Feature\AdminPackageWebsiteFeatureTest.php
```

Expected: PASS.

- [ ] **Step 4: Run broader adjacent sanity checks**

Run:

```bash
vendor\bin\phpunit --no-coverage --filter=Website
vendor\bin\phpunit --no-coverage --filter=TenantHost
vendor\bin\phpunit --no-coverage --filter=Settings
```

Expected: PASS for adjacent tenant-host and settings behavior.

- [ ] **Step 5: Commit**

```bash
git add app routes resources/views tests public/images docs/website-assets
git commit -m "test: verify tenant website template gallery rollout"
```
