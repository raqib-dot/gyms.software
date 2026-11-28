# Website Media Gallery Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build a local-only website media studio in `/settings/website` with a shipped image catalog, reusable per-gym media library, slot-based assignments for all public website images, live preview updates, and explicit final save.

**Architecture:** Introduce a formal website image slot registry and shipped catalog manifest in the website support layer, add a reusable gym media library plus staged upload flow in the settings backend, and replace the current simple hero-image form with an Alpine-driven media studio that previews assignments immediately but persists only on final save. Public website rendering resolves slot assignments through the view model builder and falls back to local template defaults.

**Tech Stack:** Laravel 12, Blade, Alpine.js, Tailwind 4, PHPUnit feature tests, local public/storage assets, JSON manifest metadata.

---

## File Structure

### Existing files to modify
- `app/Http/Controllers/SettingsController.php`
  - Expand website settings payload building, staged upload promotion, library persistence, and slot assignment normalization.
- `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
  - Replace hero-only image validation with slot/media assignment validation and staged upload token validation.
- `app/Support/Website/WebsiteTemplateRegistry.php`
  - Expose richer image metadata hooks and per-template slot defaults/recommendations.
- `app/Support/Website/WebsiteViewModelBuilder.php`
  - Resolve slot assignments and expose all page/media URLs to public Blade templates.
- `resources/views/settings/website.blade.php`
  - Rebuild the image section into the media studio with slot navigator, live preview, and drawer tabs.
- `resources/js/app.js`
  - Register/import Alpine behavior for the media studio.
- `routes/web.php`
  - Add website media catalog/library/staging endpoints under settings.
- `tests/Feature/SettingsWebsiteConfigurationTest.php`
  - Extend to cover media studio rendering, staged uploads, and assignment persistence.
- `tests/Feature/TenantWebsiteAssetPolicyTest.php`
  - Update for new catalog manifest and local asset policy.
- `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
  - Add rendering coverage for slot assignment resolution on public pages.
- `docs/website-assets/pexels-manifest.json`
  - Replace or supersede with broader mixed-source catalog manifest.

### Existing public template files likely to modify
- `resources/views/tenant/templates/boutique/*.blade.php`
- `resources/views/tenant/templates/combat/*.blade.php`
- `resources/views/tenant/templates/functional/*.blade.php`
- `resources/views/tenant/templates/strength/*.blade.php`
- `resources/views/tenant/templates/wellness/*.blade.php`
- `resources/views/tenant/templates/yoga/*.blade.php`
  - Replace direct `hero_image_path` reuse with slot-driven media references for all editable page images.

### New backend/support files to create
- `app/Support/Website/WebsiteImageCatalog.php`
  - Loads shipped catalog manifest and exposes slot-aware asset lookup/filtering.
- `app/Support/Website/WebsiteImageSlotRegistry.php`
  - Defines all editable website image slots and recommended/default asset mapping.
- `app/Support/Website/WebsiteMediaLibrary.php`
  - Encapsulates gym-library metadata, staged upload promotion, and assignment normalization.
- `app/Http/Controllers/Settings/WebsiteMediaController.php`
  - Serves catalog/library responses and staged upload endpoints.
- `app/Http/Requests/Settings/StageWebsiteMediaRequest.php`
  - Validates staged uploads.

### New frontend/assets files to create
- `resources/js/settings/website-media-studio.js`
  - Alpine component handling slot navigation, drawer filtering, live preview state, and staged upload coordination.

### New docs/assets files to create
- `docs/website-assets/catalog-manifest.json`
  - Local shipped asset metadata for Pexels and Unsplash downloads.
- `public/images/website-gallery/...`
  - Curated local premade assets by template/theme.

### New tests to create
- `tests/Unit/WebsiteImageSlotRegistryTest.php`
- `tests/Unit/WebsiteImageCatalogTest.php`
- `tests/Feature/SettingsWebsiteMediaStudioTest.php`

---

## Chunk 1: Slot Registry And Catalog Foundation

### Task 1: Add the failing unit tests for slot registry and catalog loading

**Files:**
- Create: `tests/Unit/WebsiteImageSlotRegistryTest.php`
- Create: `tests/Unit/WebsiteImageCatalogTest.php`
- Test: `tests/Unit/WebsiteImageSlotRegistryTest.php`
- Test: `tests/Unit/WebsiteImageCatalogTest.php`

- [ ] **Step 1: Write the failing slot registry test**

```php
<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteImageSlotRegistry;
use Tests\TestCase;

class WebsiteImageSlotRegistryTest extends TestCase
{
    public function test_registry_exposes_slot_definitions_for_all_public_pages(): void
    {
        $registry = app(WebsiteImageSlotRegistry::class);

        $slots = collect($registry->all());

        $this->assertTrue($slots->contains(fn (array $slot) => $slot['id'] === 'home.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot) => $slot['id'] === 'classes.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot) => $slot['id'] === 'memberships.hero.primary'));
        $this->assertTrue($slots->contains(fn (array $slot) => $slot['id'] === 'contact.hero.primary'));
    }
}
```

- [ ] **Step 2: Write the failing catalog test**

```php
<?php

namespace Tests\Unit;

use App\Support\Website\WebsiteImageCatalog;
use Tests\TestCase;

class WebsiteImageCatalogTest extends TestCase
{
    public function test_catalog_loads_local_assets_with_source_metadata(): void
    {
        $catalog = app(WebsiteImageCatalog::class);

        $assets = $catalog->all();

        $this->assertNotEmpty($assets);
        $this->assertContains($assets[0]['source'], ['pexels', 'unsplash']);
        $this->assertStringStartsWith('/images/website-gallery/', $assets[0]['local_path']);
    }
}
```

- [ ] **Step 3: Run the tests to verify they fail**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Unit/WebsiteImageSlotRegistryTest.php tests/Unit/WebsiteImageCatalogTest.php
```

Expected:
- FAIL because `WebsiteImageSlotRegistry` and `WebsiteImageCatalog` do not exist yet

- [ ] **Step 4: Implement minimal registry and catalog classes**

Create:
- `app/Support/Website/WebsiteImageSlotRegistry.php`
- `app/Support/Website/WebsiteImageCatalog.php`
- `docs/website-assets/catalog-manifest.json`

Implementation requirements:
- slot registry returns structured definitions for all public pages
- catalog loads JSON manifest and exposes `all()`, `find()`, and slot/template filter helpers
- manifest uses local paths only
- no hotlinked asset URLs in returned payloads

- [ ] **Step 5: Run the tests to verify they pass**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Unit/WebsiteImageSlotRegistryTest.php tests/Unit/WebsiteImageCatalogTest.php
```

Expected:
- PASS

- [ ] **Step 6: Commit**

```bash
git add tests/Unit/WebsiteImageSlotRegistryTest.php tests/Unit/WebsiteImageCatalogTest.php app/Support/Website/WebsiteImageSlotRegistry.php app/Support/Website/WebsiteImageCatalog.php docs/website-assets/catalog-manifest.json
git commit -m "feat: add website image slot registry and catalog"
```

---

## Chunk 2: Shipped Asset Catalog And Local Files

### Task 2: Curate and register the shipped premade assets

**Files:**
- Modify: `docs/website-assets/catalog-manifest.json`
- Create/Modify: `public/images/website-gallery/<template>/*`
- Test: `tests/Feature/TenantWebsiteAssetPolicyTest.php`

- [ ] **Step 1: Expand the asset policy test to require the new catalog manifest and local gallery paths**

Add assertions covering:
- manifest file exists at `docs/website-assets/catalog-manifest.json`
- catalog includes both `pexels` and `unsplash` sources where available
- all local files referenced in the manifest exist
- settings page and public pages still do not expose remote source URLs

- [ ] **Step 2: Run the asset policy test to verify it fails**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteAssetPolicyTest.php
```

Expected:
- FAIL because the broader catalog and local files do not exist yet

- [ ] **Step 3: Download and place the curated local images**

Requirements:
- at least `12` shipped images per template
- store them under `public/images/website-gallery/{template}/`
- keep filenames stable and descriptive
- record source attribution and local path in the catalog manifest

Note:
- use web research only for source discovery
- do not hotlink any runtime asset
- download the actual files locally before referencing them in code

- [ ] **Step 4: Re-run the asset policy test**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteAssetPolicyTest.php
```

Expected:
- PASS

- [ ] **Step 5: Commit**

```bash
git add docs/website-assets/catalog-manifest.json public/images/website-gallery tests/Feature/TenantWebsiteAssetPolicyTest.php
git commit -m "feat: add local website gallery assets"
```

---

## Chunk 3: Media Library And Staged Upload Backend

### Task 3: Add failing feature tests for staged uploads and reusable gym media library

**Files:**
- Create: `tests/Feature/SettingsWebsiteMediaStudioTest.php`
- Test: `tests/Feature/SettingsWebsiteMediaStudioTest.php`
- Create: `app/Http/Controllers/Settings/WebsiteMediaController.php`
- Create: `app/Http/Requests/Settings/StageWebsiteMediaRequest.php`
- Create: `app/Support/Website/WebsiteMediaLibrary.php`
- Modify: `routes/web.php`

- [ ] **Step 1: Write the failing staged upload test**

Cover:
- authenticated gym owner can upload an image to a staging endpoint
- response returns temp id/token, local preview URL, dimensions, and orientation
- staged upload is not yet persisted into `settings.website.media.library`

- [ ] **Step 2: Write the failing library test**

Cover:
- website settings save can promote a staged upload into permanent gym media library metadata
- promoted asset is stored under `storage/app/public/website/{gym_id}/library`

- [ ] **Step 3: Run the tests to verify they fail**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteMediaStudioTest.php
```

Expected:
- FAIL because routes/controller/service do not exist yet

- [ ] **Step 4: Implement the media controller, request, routes, and library service**

Implementation requirements:
- add catalog endpoint
- add library endpoint
- add stage upload endpoint
- add stage delete endpoint
- use local temp storage for staged files
- capture metadata: width, height, mime type, orientation, original name
- ensure only the owning gym can see/manipulate its staged assets and library assets

- [ ] **Step 5: Run the tests to verify they pass**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteMediaStudioTest.php
```

Expected:
- PASS

- [ ] **Step 6: Commit**

```bash
git add tests/Feature/SettingsWebsiteMediaStudioTest.php app/Http/Controllers/Settings/WebsiteMediaController.php app/Http/Requests/Settings/StageWebsiteMediaRequest.php app/Support/Website/WebsiteMediaLibrary.php routes/web.php
git commit -m "feat: add website media staging and library endpoints"
```

---

## Chunk 4: Website Settings Persistence And Validation

### Task 4: Move website settings from page hero uploads to slot-based media assignments

**Files:**
- Modify: `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Test: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing settings persistence test for slot assignments and promoted library assets**

Add a test covering:
- saving `settings.website.media.assignments`
- saving catalog-backed slot selections
- promoting staged library assets during final save
- preserving existing brand/content/page settings behavior

- [ ] **Step 2: Run the test to verify it fails**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php --filter media
```

Expected:
- FAIL because request validation and normalization still expect page hero uploads only

- [ ] **Step 3: Update validation and normalization**

Implementation requirements:
- validate slot ids against the slot registry
- validate catalog asset ids against the catalog
- validate staged token ownership
- normalize `settings.website.media.assignments`
- merge promoted library assets into `settings.website.media.library`
- preserve backward compatibility for existing settings data where possible

- [ ] **Step 4: Re-run the settings configuration test suite**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php
```

Expected:
- PASS

- [ ] **Step 5: Commit**

```bash
git add app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php app/Http/Controllers/SettingsController.php tests/Feature/SettingsWebsiteConfigurationTest.php
git commit -m "feat: persist website media slot assignments"
```

---

## Chunk 5: Public View Model Resolution

### Task 5: Resolve slot-based media in the public website payload

**Files:**
- Modify: `app/Support/Website/WebsiteViewModelBuilder.php`
- Modify: `app/Support/Website/WebsiteTemplateRegistry.php`
- Test: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Write the failing rendering test for slot assignment override resolution**

Cover:
- if a tenant has a saved media assignment for a slot, public pages use that local asset
- otherwise the slot falls back to the template default asset
- no public page leaks remote source URLs

- [ ] **Step 2: Run the rendering test to verify it fails**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteTemplateRenderingTest.php --filter slot
```

Expected:
- FAIL because the view model only supports page hero images today

- [ ] **Step 3: Implement slot resolution in the view model layer**

Implementation requirements:
- expose a `media` structure in the website payload keyed by slot id or page/slot hierarchy
- keep helper methods for resolving assignment, gym library asset, and slot default
- do not leave slot resolution logic in Blade templates

- [ ] **Step 4: Re-run the rendering tests**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteTemplateRenderingTest.php
```

Expected:
- PASS

- [ ] **Step 5: Commit**

```bash
git add app/Support/Website/WebsiteViewModelBuilder.php app/Support/Website/WebsiteTemplateRegistry.php tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: resolve public website media by slot"
```

---

## Chunk 6: Public Template Updates For All Editable Images

### Task 6: Replace hardcoded image references in public templates with slot-driven media

**Files:**
- Modify: `resources/views/tenant/templates/boutique/home.blade.php`
- Modify: `resources/views/tenant/templates/boutique/classes.blade.php`
- Modify: `resources/views/tenant/templates/boutique/memberships.blade.php`
- Modify: `resources/views/tenant/templates/boutique/contact.blade.php`
- Modify: `resources/views/tenant/templates/combat/home.blade.php`
- Modify: `resources/views/tenant/templates/combat/classes.blade.php`
- Modify: `resources/views/tenant/templates/combat/memberships.blade.php`
- Modify: `resources/views/tenant/templates/combat/contact.blade.php`
- Modify: `resources/views/tenant/templates/functional/home.blade.php`
- Modify: `resources/views/tenant/templates/functional/classes.blade.php`
- Modify: `resources/views/tenant/templates/functional/memberships.blade.php`
- Modify: `resources/views/tenant/templates/functional/contact.blade.php`
- Modify: `resources/views/tenant/templates/strength/home.blade.php`
- Modify: `resources/views/tenant/templates/strength/classes.blade.php`
- Modify: `resources/views/tenant/templates/strength/memberships.blade.php`
- Modify: `resources/views/tenant/templates/strength/contact.blade.php`
- Modify: `resources/views/tenant/templates/wellness/home.blade.php`
- Modify: `resources/views/tenant/templates/wellness/classes.blade.php`
- Modify: `resources/views/tenant/templates/wellness/memberships.blade.php`
- Modify: `resources/views/tenant/templates/wellness/contact.blade.php`
- Modify: `resources/views/tenant/templates/yoga/home.blade.php`
- Modify: `resources/views/tenant/templates/yoga/classes.blade.php`
- Modify: `resources/views/tenant/templates/yoga/memberships.blade.php`
- Modify: `resources/views/tenant/templates/yoga/contact.blade.php`

- [ ] **Step 1: Audit and label all editable image usages in the template views**

Create a quick mapping in working notes from existing images/components to slot ids.

- [ ] **Step 2: Update one template family first and run its targeted render tests**

Start with `functional`.

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteTemplateRenderingTest.php --filter functional
```

Expected:
- FAIL until the slot data is wired through

- [ ] **Step 3: Implement slot-based image usage across all template views**

Requirements:
- every editable page image comes from the resolved website media payload
- preserve aspect ratios and object-cover handling
- preserve local asset policy

- [ ] **Step 4: Run full tenant rendering tests**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/TenantWebsiteTemplateRenderingTest.php
```

Expected:
- PASS

- [ ] **Step 5: Commit**

```bash
git add resources/views/tenant/templates tests/Feature/TenantWebsiteTemplateRenderingTest.php
git commit -m "feat: wire tenant templates to slot-based website media"
```

---

## Chunk 7: Settings UI Media Studio

### Task 7: Replace the simple image upload section with a media studio UI

**Files:**
- Modify: `resources/views/settings/website.blade.php`
- Create: `resources/js/settings/website-media-studio.js`
- Modify: `resources/js/app.js`
- Test: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Test: `tests/Feature/SettingsWebsiteMediaStudioTest.php`

- [ ] **Step 1: Write or extend a failing settings page test for media studio structure**

Cover:
- slot navigator appears
- drawer tabs appear: `Recommended`, `Premade Library`, `Your Library`, `Upload`
- hidden fields or JSON state targets exist for assignments
- existing save button remains the final commit point

- [ ] **Step 2: Run the UI-oriented feature tests to verify failure**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/SettingsWebsiteMediaStudioTest.php
```

Expected:
- FAIL because the form still shows page hero upload inputs only

- [ ] **Step 3: Implement the Blade + Alpine media studio**

Implementation requirements:
- page/slot navigator on the left
- live preview center panel
- right-side media drawer tabs
- recommended assets first
- filtered premade catalog view
- reusable gym library view
- upload tab with immediate staged upload
- dirty-state tracking without autosave

- [ ] **Step 4: Re-run the UI feature tests**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/SettingsWebsiteMediaStudioTest.php
```

Expected:
- PASS

- [ ] **Step 5: Build frontend assets**

Run:
```bash
npm run build
```

Expected:
- PASS

- [ ] **Step 6: Commit**

```bash
git add resources/views/settings/website.blade.php resources/js/settings/website-media-studio.js resources/js/app.js tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/SettingsWebsiteMediaStudioTest.php
git commit -m "feat: add website media studio to settings"
```

---

## Chunk 8: Final Verification And Live Checks

### Task 8: Verify the end-to-end workflow and public rendering

**Files:**
- Verify: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Verify: `tests/Feature/SettingsWebsiteMediaStudioTest.php`
- Verify: `tests/Feature/TenantWebsiteAssetPolicyTest.php`
- Verify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Run the targeted website test suite**

Run:
```bash
vendor\bin\phpunit --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/SettingsWebsiteMediaStudioTest.php tests/Feature/TenantWebsiteAssetPolicyTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Unit/WebsiteImageSlotRegistryTest.php tests/Unit/WebsiteImageCatalogTest.php
```

Expected:
- PASS

- [ ] **Step 2: Run frontend build**

Run:
```bash
npm run build
```

Expected:
- PASS

- [ ] **Step 3: Browser verify owner workflow manually**

Check in browser:
- `/settings/website` shows the media studio on desktop
- choosing a premade image updates preview immediately
- uploading a custom image adds it to `Your Library` immediately
- switching slots preserves unsaved selection
- final save persists selections
- returning to the page shows saved assignments

- [ ] **Step 4: Browser verify public tenant rendering manually**

Check representative tenant pages:
- `/`
- `/classes`
- `/memberships`
- `/contact`

Verify:
- slot overrides render correctly
- no broken images
- no external hotlinked URLs
- correct image contrast/layout remains intact

- [ ] **Step 5: Final commit if verification changes were needed**

```bash
git add -A
git commit -m "test: finalize website media gallery verification"
```

---

Plan complete and saved to `docs/superpowers/plans/2026-03-13-website-media-gallery.md`. Ready to execute?
