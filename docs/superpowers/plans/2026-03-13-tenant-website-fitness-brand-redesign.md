# Tenant Website Fitness Brand Redesign Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver a premium redesign of the tenant public website system with six distinct template families, a shared quiet-luxury holding page, structured owner-side content/image overrides, locally hosted Pexels imagery, and a memberships page that shows every website-visible plan.

**Architecture:** Keep the existing Laravel tenant website pipeline, but expand the website registry and view model into a richer manifest-driven system. Move the public presentation layer onto modular Blade components and Tailwind-first styling, then give each template its own `home`, `classes`, `memberships`, and `contact` compositions while preserving shared data contracts and graceful fallbacks.

**Tech Stack:** Laravel 12, Blade, existing tenant routing, `gyms.settings.website.*`, Tailwind 4 via Vite, Alpine.js for light interactions, PHPUnit/Laravel feature tests, locally stored template assets under `public/images/website-templates`

---

## File Structure

### Create

- `resources/views/components/tenant/website/nav.blade.php`
- `resources/views/components/tenant/website/footer.blade.php`
- `resources/views/components/tenant/website/hero.blade.php`
- `resources/views/components/tenant/website/section-heading.blade.php`
- `resources/views/components/tenant/website/membership-card.blade.php`
- `resources/views/components/tenant/website/schedule-board.blade.php`
- `resources/views/components/tenant/website/media-card.blade.php`
- `resources/views/components/tenant/website/stacked-metrics.blade.php`
- `resources/views/tenant/templates/boutique/classes.blade.php`
- `resources/views/tenant/templates/boutique/memberships.blade.php`
- `resources/views/tenant/templates/boutique/contact.blade.php`
- `resources/views/tenant/templates/combat/classes.blade.php`
- `resources/views/tenant/templates/combat/memberships.blade.php`
- `resources/views/tenant/templates/combat/contact.blade.php`
- `resources/views/tenant/templates/functional/classes.blade.php`
- `resources/views/tenant/templates/functional/memberships.blade.php`
- `resources/views/tenant/templates/functional/contact.blade.php`
- `resources/views/tenant/templates/strength/classes.blade.php`
- `resources/views/tenant/templates/strength/memberships.blade.php`
- `resources/views/tenant/templates/strength/contact.blade.php`
- `resources/views/tenant/templates/wellness/classes.blade.php`
- `resources/views/tenant/templates/wellness/memberships.blade.php`
- `resources/views/tenant/templates/wellness/contact.blade.php`
- `resources/views/tenant/templates/yoga/classes.blade.php`
- `resources/views/tenant/templates/yoga/memberships.blade.php`
- `resources/views/tenant/templates/yoga/contact.blade.php`
- `tests/Feature/TenantWebsiteTemplateContentOverridesTest.php`

### Modify

- `app/Support/Website/WebsiteTemplateRegistry.php`
- `app/Support/Website/WebsiteViewModelBuilder.php`
- `app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php`
- `app/Http\Controllers/SettingsController.php`
- `resources/views/settings/website.blade.php`
- `resources/views/tenant/holding.blade.php`
- `resources/views/tenant/templates/layout.blade.php`
- `resources/views/tenant/templates/home.blade.php`
- `resources/views/tenant/templates/classes.blade.php`
- `resources/views/tenant/templates/memberships.blade.php`
- `resources/views/tenant/templates/contact.blade.php`
- `resources/views/tenant/templates/boutique/home.blade.php`
- `resources/views/tenant/templates/combat/home.blade.php`
- `resources/views/tenant/templates/functional/home.blade.php`
- `resources/views/tenant/templates/strength/home.blade.php`
- `resources/views/tenant/templates/wellness/home.blade.php`
- `resources/views/tenant/templates/yoga/home.blade.php`
- `resources/css/app.css`
- `docs/website-assets/pexels-manifest.json`
- `tests/Feature/SettingsWebsiteConfigurationTest.php`
- `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- `tests/Feature/TenantWebsiteAssetPolicyTest.php`
- `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- `tests/Feature/TenantHostRoutingTest.php`
- `public/images/website-templates/*`

## Chunk 1: Data Contract And Settings Expansion

### Task 1: Expand tests for structured content, image overrides, and all visible website plans

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Modify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- Modify: `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- Create: `tests/Feature/TenantWebsiteTemplateContentOverridesTest.php`

- [ ] **Step 1: Write the failing settings and rendering tests**

Add cases for:
- structured page content overrides beyond the hero
- brand color token persistence
- image slot persistence keys
- memberships page rendering every plan marked visible on the website
- homepage still using a smaller curated plan preview if needed

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsiteTemplateContentOverridesTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

Expected:
- failing assertions around missing content keys, missing image overrides, and the memberships-page plan count

- [ ] **Step 3: Implement the minimal data-contract changes**

Implementation checklist:
- expand website settings validation for content, image slots, and brand color variables
- expand the view model to resolve normalized page content and image fallbacks
- stop capping the dedicated memberships page to three plans

- [ ] **Step 4: Re-run the targeted tests to verify they pass**

Run:
`php artisan test tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsiteTemplateContentOverridesTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

Expected:
- PASS for structured overrides, brand tokens, image slot resolution, and full website-visible membership rendering

## Chunk 2: Shared Public Shell And Holding Page

### Task 2: Rebuild the shared public shell with Tailwind-first tokens and modular Blade components

**Files:**
- Modify: `resources/views/tenant/templates/layout.blade.php`
- Modify: `resources/css/app.css`
- Create: `resources/views/components/tenant/website/nav.blade.php`
- Create: `resources/views/components/tenant/website/footer.blade.php`
- Create: `resources/views/components/tenant/website/hero.blade.php`
- Create: `resources/views/components/tenant/website/section-heading.blade.php`
- Create: `resources/views/components/tenant/website/media-card.blade.php`
- Create: `resources/views/components/tenant/website/stacked-metrics.blade.php`

- [ ] **Step 1: Write the failing rendering expectations**

Extend `tests/Feature/TenantWebsiteTemplateRenderingTest.php` with assertions for:
- CSS variable output for public brand tokens
- component-driven nav/footer rendering
- template-specific identity markers on inner pages

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 3: Implement the shared shell and components**

Implementation checklist:
- move the public layout toward Tailwind utility classes and CSS variables
- add Alpine-powered hover/reveal hooks where needed
- preserve route/page visibility logic

- [ ] **Step 4: Re-run the targeted tests**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 5: Build frontend assets**

Run:
`npm run build`

Expected:
- Vite build succeeds with the updated shared public styling

### Task 3: Redesign the holding page as the shared quiet-luxury launch screen

**Files:**
- Modify: `resources/views/tenant/holding.blade.php`
- Modify: `tests/Feature/TenantHostRoutingTest.php`

- [ ] **Step 1: Write the failing holding-page tests**

Add assertions for:
- new heading copy: `The new home of {gym name}`
- centered premium layout markers
- absence of the older “future home” copy

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/TenantHostRoutingTest.php`

- [ ] **Step 3: Implement the holding-page redesign**

Implementation checklist:
- use `grid-rows-[auto_1fr_auto]`
- keep crisp logo treatment and narrow central content block
- keep a shared palette independent of template selection

- [ ] **Step 4: Re-run the targeted tests**

Run:
`php artisan test tests/Feature/TenantHostRoutingTest.php`

## Chunk 3: Template-Specific Public Pages

### Task 4: Rebuild homepage compositions for the six template families

**Files:**
- Modify: `resources/views/tenant/templates/boutique/home.blade.php`
- Modify: `resources/views/tenant/templates/combat/home.blade.php`
- Modify: `resources/views/tenant/templates/functional/home.blade.php`
- Modify: `resources/views/tenant/templates/strength/home.blade.php`
- Modify: `resources/views/tenant/templates/wellness/home.blade.php`
- Modify: `resources/views/tenant/templates/yoga/home.blade.php`
- Modify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Write the failing homepage-identity assertions**

Add assertions that each homepage exposes its new brand-specific markers and no longer relies on the generic shared home fallback.

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php --filter=identity`

- [ ] **Step 3: Implement the template-specific homepages**

Implementation checklist:
- boutique hotel gyms: hospitality/editorial framing
- combat: poster-like contrast and discipline-led sections
- functional: schedule/community/metrics rhythm
- strength: heavy industrial hierarchy and stat emphasis
- wellness: quiet-luxury restraint
- yoga: airy ritual-led composition

- [ ] **Step 4: Re-run the targeted tests**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php`

### Task 5: Build template-specific classes, memberships, and contact pages

**Files:**
- Create: `resources/views/tenant/templates/*/{classes,memberships,contact}.blade.php`
- Modify: `app/Support/Website/WebsiteTemplateRegistry.php`
- Modify: `tests/Feature/TenantWebsiteTemplateRenderingTest.php`

- [ ] **Step 1: Write the failing inner-page tests**

Add assertions for:
- template-specific view markers on `classes`, `memberships`, and `contact`
- mobile/desktop schedule structure markers
- highlighted recommended plan treatment marker
- full website-visible memberships list

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

- [ ] **Step 3: Implement the inner-page templates**

Implementation checklist:
- classes page gets horizontal-scroll day rail on mobile and dense grid on desktop
- memberships page gets reusable premium card component and highlighted featured plan
- contact page becomes template-aware rather than generic
- registry maps each template to its own inner-page views

- [ ] **Step 4: Re-run the targeted tests**

Run:
`php artisan test tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

## Chunk 4: Asset Refresh And Final Verification

### Task 6: Replace the current stock imagery with local Pexels assets and update the manifest

**Files:**
- Modify: `docs/website-assets/pexels-manifest.json`
- Modify/Create: `public/images/website-templates/*`
- Modify: `tests/Feature/TenantWebsiteAssetPolicyTest.php`

- [ ] **Step 1: Write the failing asset-policy assertions**

Add checks that:
- each template has refreshed local hero and preview assets
- manifest entries cover the new files
- no rendered output includes remote Pexels URLs

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run:
`php artisan test tests/Feature/TenantWebsiteAssetPolicyTest.php`

- [ ] **Step 3: Download and wire the local assets**

Implementation checklist:
- curate relevant Pexels images for each template
- store local hero/preview assets under `public/images/website-templates`
- update manifest metadata with source page URLs and attribution fields

- [ ] **Step 4: Re-run the targeted tests**

Run:
`php artisan test tests/Feature/TenantWebsiteAssetPolicyTest.php`

### Task 7: Full verification pass

**Files:**
- Modify as needed based on verification results

- [ ] **Step 1: Run the focused website test suite**

Run:
`php artisan test tests/Unit/WebsiteTemplateRegistryTest.php tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateContentOverridesTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsiteAssetPolicyTest.php tests/Feature/TenantHostRoutingTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

- [ ] **Step 2: Run the frontend build**

Run:
`npm run build`

- [ ] **Step 3: Manual browser verification**

Verify:
- each template on desktop and mobile
- shared holding page
- classes mobile scroll and desktop grid
- memberships recommended-plan emphasis
- no broken local image links

- [ ] **Step 4: Commit implementation work**

```bash
git add app/Support/Website app/Http/Requests/Settings/UpdateWebsiteSettingsRequest.php app/Http/Controllers/SettingsController.php resources/views/components/tenant/website resources/views/tenant resources/css/app.css docs/website-assets/pexels-manifest.json public/images/website-templates tests/Feature/SettingsWebsiteConfigurationTest.php tests/Feature/TenantWebsiteTemplateContentOverridesTest.php tests/Feature/TenantWebsiteTemplateRenderingTest.php tests/Feature/TenantWebsiteAssetPolicyTest.php tests/Feature/TenantHostRoutingTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php
git commit -m "feat: redesign tenant website templates"
```
