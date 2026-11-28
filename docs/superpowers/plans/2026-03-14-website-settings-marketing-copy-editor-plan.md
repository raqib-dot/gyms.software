# Website Settings Marketing Copy Editor Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make all template-authored marketing copy editable per page, surface page-local image changes inside each page editor, and move `Change theme` into the website settings header.

**Architecture:** Introduce a registry that defines editable marketing-copy fields by page and template family, use that registry to drive both the settings form and public website rendering, and reuse the existing media studio for page-local image selection rather than building a second gallery system.

**Tech Stack:** Laravel 11, Blade, Alpine.js, PHPUnit, Vite

---

## File Structure

### New Files

- `app/Support/Website/WebsiteTemplateCopyRegistry.php`
  - Defines editable marketing-copy fields, defaults, field types, and template applicability.
- `tests/Unit/WebsiteTemplateCopyRegistryTest.php`
  - Verifies registry shape and representative field coverage.

### Modified Files

- `app/Http/Controllers/SettingsController.php`
  - Pass copy registry metadata and page-local image slot groupings into the website settings view.
- `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
  - Validate registry-backed content fields.
- `app/Support/Website/WebsiteViewModelBuilder.php`
  - Resolve template-authored marketing copy from saved overrides or registry defaults.
- `resources/views/settings/website.blade.php`
  - Build page editor metadata, expose registry-backed content config to Blade, and keep page editors aligned with enabled states.
- `resources/views/settings/partials/website-workspace-header.blade.php`
  - Move the `Change theme` action into the header.
- `resources/views/settings/partials/website-workspace-content.blade.php`
  - Expand each page editor to render registry-backed copy fields and page-local image controls.
- `resources/views/settings/partials/website-workspace-overview.blade.php`
  - Remove the remaining theme-switch trigger from the overview body.
- `tests/Feature/SettingsWebsiteConfigurationTest.php`
  - Add render and persistence coverage for registry-backed content fields and header theme switching.
- `tests/Feature/TenantWebsiteTemplateContentOverridesTest.php`
  - Verify saved marketing-copy overrides render live on representative template pages.

### Likely Template Touch Points

- Representative template views under `resources/views/tenant/templates/`
  - Replace hardcoded template-authored marketing copy with registry-backed values from `$website['content'][...]`.
  - Start with at least one shared template and one template-family page so the path is proven.

---

## Chunk 1: Registry Contract

### Task 1: Define the editable marketing-copy registry

**Files:**
- Create: `app/Support/Website/WebsiteTemplateCopyRegistry.php`
- Create: `tests/Unit/WebsiteTemplateCopyRegistryTest.php`

- [ ] **Step 1: Write the failing unit test**
  - Assert the registry returns page-grouped editable fields for `home`, `classes`, `memberships`, and `contact`.
  - Assert representative keys like `home.story.title`, `classes.editorial.title`, `memberships.editorial.copy`, and `contact.editorial.title` exist.

- [ ] **Step 2: Run the focused test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\WebsiteTemplateCopyRegistryTest.php
```

Expected:
- FAIL because the registry file and contract do not exist yet.

- [ ] **Step 3: Implement the minimal registry**
  - Return a deterministic array or collection describing:
    - page
    - section
    - field key
    - label
    - field type
    - templates it applies to
    - default copy

- [ ] **Step 4: Re-run the unit test and confirm it passes**

- [ ] **Step 5: Commit**

```powershell
git add app/Support/Website/WebsiteTemplateCopyRegistry.php tests/Unit/WebsiteTemplateCopyRegistryTest.php
git commit -m "feat: add website template copy registry"
```

## Chunk 2: Settings Render Contract

### Task 2: Expose registry-backed page editors and header theme switching

**Files:**
- Modify: `resources/views/settings/website.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-header.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-content.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-overview.blade.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing feature test**
  - Add assertions that:
    - the header contains the `Change theme` trigger
    - the overview no longer contains the old trigger
    - content page panels render additional registry-backed fields
    - page-local image controls are present in the content editor

- [ ] **Step 2: Run the focused test and verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php --filter "theme|content"
```

Expected:
- FAIL because the new header trigger and registry-backed fields are not rendered yet.

- [ ] **Step 3: Pass registry metadata and page slot groupings from the controller into the view**

- [ ] **Step 4: Move `Change theme` into the header and remove the overview trigger**

- [ ] **Step 5: Render registry-backed copy fields inside each page editor**
  - Prefill inputs from saved overrides when present.
  - Otherwise prefill from registry defaults instead of leaving the form empty.

- [ ] **Step 6: Add page-local image controls**
  - Show each page’s relevant hero/support image slots inside the page editor.
  - Wire those controls to the existing media drawer rather than a separate upload flow.

- [ ] **Step 7: Re-run the focused feature test and confirm it passes**

- [ ] **Step 8: Commit**

```powershell
git add app/Http/Controllers/SettingsController.php resources/views/settings/website.blade.php resources/views/settings/partials/website-workspace-header.blade.php resources/views/settings/partials/website-workspace-content.blade.php resources/views/settings/partials/website-workspace-overview.blade.php tests/Feature/SettingsWebsiteConfigurationTest.php
git commit -m "feat: expand website page editors"
```

## Chunk 3: Persistence And Validation

### Task 3: Persist registry-backed copy overrides safely

**Files:**
- Modify: `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing persistence test**
  - Submit additional registry-backed fields and assert they are saved under `website.content`.

- [ ] **Step 2: Run the focused test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php --filter persist
```

Expected:
- FAIL because the new nested content fields are not accepted or normalized yet.

- [ ] **Step 3: Expand validation for registry-backed content fields**
  - Keep field limits aligned to registry field types.
  - Do not loosen image or media validation paths.

- [ ] **Step 4: Normalize and persist the expanded content tree**

- [ ] **Step 5: Re-run the focused persistence test and confirm it passes**

- [ ] **Step 6: Commit**

```powershell
git add app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php app/Http/Controllers/SettingsController.php tests/Feature/SettingsWebsiteConfigurationTest.php
git commit -m "feat: persist website marketing copy overrides"
```

## Chunk 4: Public Template Rendering

### Task 4: Resolve registry-backed marketing copy on live pages

**Files:**
- Modify: `app/Support/Website/WebsiteViewModelBuilder.php`
- Modify: representative template views under `resources/views/tenant/templates/`
- Modify: `tests/Feature/TenantWebsiteTemplateContentOverridesTest.php`

- [ ] **Step 1: Write the failing tenant rendering test**
  - Assert representative template-authored copy now uses saved overrides on the live page.

- [ ] **Step 2: Run the focused tenant test and verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\TenantWebsiteTemplateContentOverridesTest.php
```

Expected:
- FAIL because template-authored copy is still hardcoded in template views.

- [ ] **Step 3: Teach the view model to resolve registry-backed copy defaults and overrides**

- [ ] **Step 4: Replace hardcoded template-authored marketing copy in representative templates with view-model values**
  - Start with pages that prove the full path:
    - home editorial section
    - classes editorial section
    - memberships editorial section
    - contact editorial section

- [ ] **Step 5: Re-run the tenant test and confirm it passes**

- [ ] **Step 6: Commit**

```powershell
git add app/Support/Website/WebsiteViewModelBuilder.php resources/views/tenant/templates tests/Feature/TenantWebsiteTemplateContentOverridesTest.php
git commit -m "feat: render website marketing copy overrides"
```

## Chunk 5: Full Verification

### Task 5: Verify the complete change set

**Files:**
- Verify only

- [ ] **Step 1: Run unit and feature coverage**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Unit\WebsiteTemplateCopyRegistryTest.php tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\TenantWebsiteTemplateContentOverridesTest.php tests\Feature\SettingsWebsiteMediaStudioTest.php
```

Expected:
- PASS

- [ ] **Step 2: Run production build**

Run:
```powershell
npm run build
```

Expected:
- PASS

- [ ] **Step 3: Commit final integration**

```powershell
git add app/Http/Controllers/SettingsController.php app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php app/Support/Website resources/views/settings resources/views/tenant/templates tests/Unit/WebsiteTemplateCopyRegistryTest.php tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateContentOverridesTest.php
git commit -m "feat: add editable website marketing copy"
```
