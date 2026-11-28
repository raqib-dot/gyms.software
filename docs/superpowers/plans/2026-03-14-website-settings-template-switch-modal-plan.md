# Website Settings Template Switch Modal Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Move template switching into a separate modal and make `/settings/website` focus on editing the currently active template.

**Architecture:** Keep the existing Blade + Alpine form, add modal-specific Alpine state for pending selection, replace the overview gallery with a current-template summary, and preserve existing content/media assignments when applying a new template.

**Tech Stack:** Laravel Blade, Alpine.js, PHPUnit

---

## Chunk 1: Render Contract

### Task 1: Add the failing modal render test

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing test**
- [ ] **Step 2: Run the focused PHPUnit test and confirm it fails on missing modal markers**
- [ ] **Step 3: Commit after implementation**

## Chunk 2: Modal Refactor

### Task 2: Move template switching into a separate modal

**Files:**
- Modify: `resources/views/settings/website.blade.php`
- Modify: `resources/views/settings/partials/website-workspace-overview.blade.php`
- Create: `resources/views/settings/partials/website-template-switch-modal.blade.php`
- Modify: `resources/views/settings/partials/website-media-studio-script.blade.php`
- Modify: `resources/js/settings/website-media-studio.js`

- [ ] **Step 1: Add modal Alpine state (`templateModalOpen`, `pendingTemplateKey`)**
- [ ] **Step 2: Replace the overview gallery with a current-template summary and `Change template` action**
- [ ] **Step 3: Add the modal gallery with explicit `Apply template` behavior**
- [ ] **Step 4: Keep the submitted `template_key` authoritative and preserve assignments**
- [ ] **Step 5: Run the focused PHPUnit test again and confirm it passes**

## Chunk 3: Verification

### Task 3: Verify and ship

**Files:**
- Verify: `tests/Feature/SettingsWebsiteConfigurationTest.php`
- Verify: `tests/Feature/SettingsWebsiteMediaStudioTest.php`
- Verify: `resources/js/settings/website-media-studio.js`

- [ ] **Step 1: Run `vendor\\bin\\phpunit --no-coverage tests\\Feature\\SettingsWebsiteConfigurationTest.php tests\\Feature\\SettingsWebsiteMediaStudioTest.php`**
- [ ] **Step 2: Run `npm run build`**
- [ ] **Step 3: Commit only the website settings files**
