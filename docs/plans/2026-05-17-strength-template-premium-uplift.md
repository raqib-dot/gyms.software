# Strength Template Premium Uplift Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make the strength and conditioning tenant website template feel like a premium performance gym brand rather than a generic membership gym.

**Architecture:** Keep the existing Blade template structure and tenant data model, but add a stronger shared visual system through focused markup, helper copy, and CSS/JS in the strength template files. Avoid hardcoding Premium Fitness-specific content; use reusable fallbacks from `$website` and `$template`.

**Tech Stack:** Laravel Blade, Tailwind utility classes, small vanilla JS enhancements, Node source tests, PHPUnit feature rendering tests, Vite build.

---

### Task 1: Premium Visual Contract Test

**Files:**
- Create: `tests/js/strength-template-premium-brand.test.mjs`

**Steps:**
1. Write source-level assertions for new strength template markers: cinematic hero, grain layer, floating metrics, mobile join bar, plan psychology labels, monthly equivalent copy, luxury facilities section, and premium footer.
2. Run `node --test tests/js/strength-template-premium-brand.test.mjs` and confirm it fails before implementation.

### Task 2: Homepage Brand Uplift

**Files:**
- Modify: `resources/views/tenant/templates/strength/home.blade.php`

**Steps:**
1. Add cinematic hero layers, grain, floating proof metrics, culture strip, stronger CTA styling, and mobile sticky join CTA.
2. Add membership psychology labels and monthly equivalent helper copy to homepage cards.
3. Extend existing reveal JS with subtle hero parallax and counter hydration where safe.

### Task 3: Membership Page Uplift

**Files:**
- Modify: `resources/views/tenant/templates/strength/memberships.blade.php`

**Steps:**
1. Add plan persona labels and monthly equivalent pricing to pricing cards.
2. Strengthen section copy and card hierarchy while preserving existing checkout links.

### Task 4: Facilities And Footer Uplift

**Files:**
- Modify: `resources/views/tenant/templates/strength/facilities.blade.php`
- Modify: `resources/views/components/tenant/website/footer.blade.php`

**Steps:**
1. Add a luxury atmosphere gallery and recovery/performance environment section to facilities.
2. Replace the basic strength footer layout with mission, access, contact, links, and mini visual feed blocks.

### Task 5: Verification

**Commands:**
- `node --test tests/js/*.test.mjs`
- `vendor/bin/phpunit --no-coverage --filter test_published_tenant_root_renders_selected_template_homepage tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- `vendor/bin/phpunit --no-coverage --filter test_published_tenant_can_render_classes_memberships_and_contact_pages tests/Feature/TenantWebsiteTemplateRenderingTest.php`
- `npm run build`
- `git diff --check`
