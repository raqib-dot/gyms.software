# Website Settings Full Template Copy Coverage Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the remaining template-authored marketing copy editable from `/settings/website`, including site-chrome text, hero chip lists, remaining section labels/highlights, and an obvious save action.

**Architecture:** Extend the existing `website.content` tree with a small `site` branch and array-backed page chrome fields, then wire those values through the settings Blade form, validation, and public tenant templates. Reuse the current page-tab editor instead of introducing a second editing surface.

**Tech Stack:** Laravel 11, Blade, Alpine.js, PHPUnit, Vite

---

## Chunk 1: Settings Coverage Tests

### Task 1: Add failing settings coverage for site chrome, hero chips, and header save action

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing test**
  - Assert the settings page renders:
    - `name="content[site][nav][label]"`
    - `name="content[site][footer][tagline]"`
    - representative chip inputs such as `name="content[home][hero][chips][0]"`
    - a stable header save selector such as `data-website-save-action="header"`

- [ ] **Step 2: Run the focused test and verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php --filter full_template_copy|save_action|hero_chip
```

Expected:
- FAIL because the current settings page does not render those fields yet.

## Chunk 2: Settings Form And Validation

### Task 2: Expose site chrome and page chrome fields in the website editor

**Files:**
- Modify: `resources/views/settings/partials/website-workspace-header.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-overview.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-content.blade.php`
- Modify: `resources/views/settings/website.blade.php`
- Modify: `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
- Modify: `app/Http/Controllers/SettingsController.php`

- [ ] **Step 1: Make the header save action explicit**
  - Add a stable `data-website-save-action="header"` attribute.
  - Remove the responsive hiding that makes the button disappear on desktop.

- [ ] **Step 2: Add global site-chrome inputs to the settings page**
  - Render inputs for:
    - `content[site][nav][label]`
    - `content[site][footer][tagline]`

- [ ] **Step 3: Extend each page editor with hero chip inputs**
  - Add three short text inputs per page under the hero section.

- [ ] **Step 4: Add the remaining section label/highlight inputs**
  - Add eyebrow inputs and short bullet-list inputs for the authored copy still hardcoded in the templates.

- [ ] **Step 5: Expand validation for the new nested arrays**
  - Accept `site` strings and `chips[]`/`points[]` arrays.
  - Keep chips and bullet items on shorter max lengths than long-form paragraphs.

- [ ] **Step 6: Normalize and persist the new nested arrays without disturbing existing content fields**

- [ ] **Step 7: Re-run the focused settings test and confirm it passes**

## Chunk 3: Public Rendering Test

### Task 3: Add a failing rendering test for public site chrome and chip overrides

**Files:**
- Modify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Write the failing test**
  - Use a Yoga tenant and save overrides for:
    - `content.site.nav.label`
    - `content.site.footer.tagline`
    - `content.home.hero.chips`
  - Assert the public homepage shows those saved values.

- [ ] **Step 2: Run the focused test and verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\TenantWebsiteTemplateRenderingTest.php --filter chrome_and_chip_overrides
```

Expected:
- FAIL because nav/footer/chips are still hardcoded or template-backed.

## Chunk 4: Public Rendering Implementation

### Task 4: Wire shared components and remaining template-authored copy to saved overrides

**Files:**
- Modify: `app/Support/Website/WebsiteViewModelBuilder.php`
- Modify: `resources/views/components/tenant/website/nav.blade.php`
- Modify: `resources/views/components/tenant/website/footer.blade.php`
- Modify: representative template views under `resources/views/tenant/templates/`

- [ ] **Step 1: Extend the website view model defaults**
  - Add default values for `site.nav.label`, `site.footer.tagline`, and page hero chips.

- [ ] **Step 2: Update the shared nav/footer components**
  - Use saved overrides with sensible fallbacks.

- [ ] **Step 3: Replace hardcoded hero chip arrays with content-backed arrays**
  - Start with Yoga, then extend the same pattern across all template families.

- [ ] **Step 4: Replace the remaining hardcoded section eyebrows and bullet arrays**
  - Only convert template-authored marketing copy.
  - Do not touch dynamic plan/class/gym-profile data.

- [ ] **Step 5: Re-run the focused public rendering test and confirm it passes**

## Chunk 5: Full Verification

### Task 5: Verify the complete change set

**Files:**
- Verify only

- [ ] **Step 1: Run website feature coverage**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\SettingsWebsiteMediaStudioTest.php tests\Feature\TenantWebsiteTemplateContentOverridesTest.php tests\Feature\TenantWebsiteTemplateRenderingTest.php
```

Expected:
- PASS

- [ ] **Step 2: Run Blade cache and frontend build**

Run:
```powershell
php artisan view:cache
npm run build
git diff --check
```

Expected:
- all pass

- [ ] **Step 3: Commit implementation**

```powershell
git add app/Http/Controllers/SettingsController.php app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php app/Support/Website/WebsiteViewModelBuilder.php resources/views/settings resources/views/components/tenant/website resources/views/tenant/templates tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php docs/superpowers/specs/2026-03-14-website-settings-full-template-copy-coverage-design.md docs/superpowers/plans/2026-03-14-website-settings-full-template-copy-coverage-plan.md
git commit -m "feat: expand website settings copy coverage"
```
