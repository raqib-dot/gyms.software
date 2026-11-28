# Website Settings Compact Admin Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Refactor `/settings/website` into a compact tabbed desktop workspace and stacked accordion mobile workflow without changing the underlying website settings data model.

**Architecture:** Keep the current single Blade form and Alpine root, but split the page into focused partials and add UI state for desktop tabs, mobile accordions, content sub-pages, and compact media slot selection. Preserve the existing media drawer and persistence flow.

**Tech Stack:** Laravel Blade, Alpine.js, PHPUnit, Tailwind CSS, existing website media studio helpers

---

## File Map

- Modify: `resources/views/settings/website.blade.php`
  - convert the large page shell into a compact workspace and include section partials
- Create: `resources/views/settings/partials/website-workspace-header.blade.php`
  - sticky page header and save controls
- Create: `resources/views/settings/partials/website-workspace-tabs.blade.php`
  - desktop tab row and mobile accordion headers
- Create: `resources/views/settings/partials/website-workspace-overview.blade.php`
  - compact template picker, brand controls, and summary cards
- Create: `resources/views/settings/partials/website-workspace-content.blade.php`
  - content editing tab with page sub-tabs / mobile collapses
- Create: `resources/views/settings/partials/website-workspace-media.blade.php`
  - compact media slot workspace
- Create: `resources/views/settings/partials/website-workspace-pages.blade.php`
  - page visibility controls
- Create: `resources/views/settings/partials/website-workspace-publish.blade.php`
  - publication controls and current state summary
- Modify: `resources/views/settings/partials/website-media-studio-script.blade.php`
  - extend Alpine state with UI workspace helpers
- Modify: `resources/js/settings/website-media-studio.js`
  - keep the bundled version aligned with the inline fallback
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`
  - add render assertions for tabs/accordions and compact workspace markers

## Chunk 1: Red-Green Tests

### Task 1: Add render tests for the new workspace

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Write the failing tests**

Add tests that assert the settings page contains:
- desktop tab labels:
  - `Overview`
  - `Content`
  - `Media`
  - `Pages`
  - `Publish`
- compact workspace markers such as:
  - `data-website-workspace-root="1"`
  - `data-website-workspace-tab="overview"`
- mobile accordion section markers

- [ ] **Step 2: Run the focused test file to verify failure**

Run:
```bash
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3306'; $env:DB_DATABASE='<temp_db>'; $env:DB_USERNAME='root'; $env:DB_PASSWORD=''; vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php
```

Expected:
- failures for missing tab/accordion markers

## Chunk 2: Compact Workspace Refactor

### Task 2: Add workspace state to the media studio root

**Files:**
- Modify: `resources/views/settings/partials/website-media-studio-script.blade.php`
- Modify: `resources/js/settings/website-media-studio.js`

- [ ] **Step 1: Add new UI state**

Add Alpine state for:
- `activeDesktopTab`
- `mobileOpenSection`
- `activeContentPage`

Add helpers for:
- switching desktop tabs
- toggling mobile sections
- computing whether a section is active/open

- [ ] **Step 2: Keep existing media behavior intact**

Ensure current methods still work:
- slot selection
- preview updates
- hidden assignment generation
- drawer open/close

- [ ] **Step 3: Run the settings/media tests**

Run:
```bash
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3306'; $env:DB_DATABASE='<temp_db>'; $env:DB_USERNAME='root'; $env:DB_PASSWORD=''; vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\SettingsWebsiteMediaStudioTest.php
```

Expected:
- tests still pass or fail only for new missing view markup

### Task 3: Split the giant Blade into focused partials

**Files:**
- Modify: `resources/views/settings/website.blade.php`
- Create: `resources/views/settings/partials/website-workspace-header.blade.php`
- Create: `resources/views/settings/partials/website-workspace-tabs.blade.php`
- Create: `resources/views/settings/partials/website-workspace-overview.blade.php`
- Create: `resources/views/settings/partials/website-workspace-content.blade.php`
- Create: `resources/views/settings/partials/website-workspace-media.blade.php`
- Create: `resources/views/settings/partials/website-workspace-pages.blade.php`
- Create: `resources/views/settings/partials/website-workspace-publish.blade.php`

- [ ] **Step 1: Build the outer workspace shell**

Create:
- sticky compact header
- sticky desktop tabs
- mobile accordion wrappers
- `data-website-workspace-root="1"`

- [ ] **Step 2: Move overview controls into the overview partial**

Include:
- compact template picker
- brand colors
- quick summary cards

- [ ] **Step 3: Move content controls into the content partial**

Include:
- page sub-tabs on desktop
- collapsible page cards on mobile
- existing copy fields only

- [ ] **Step 4: Move image controls into the media partial**

Include:
- grouped compact slot list
- active slot summary pane
- existing media drawer trigger behavior

- [ ] **Step 5: Move page visibility and publish controls into their own partials**

Keep the same form field names and backend contract.

## Chunk 3: Green Verification

### Task 4: Verify the compact workspace and asset build

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

- [ ] **Step 1: Run the full focused settings suite**

Run:
```bash
$env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3306'; $env:DB_DATABASE='<temp_db>'; $env:DB_USERNAME='root'; $env:DB_PASSWORD=''; vendor\bin\phpunit --no-coverage tests\Feature\SettingsWebsiteConfigurationTest.php tests\Feature\SettingsWebsiteMediaStudioTest.php
```

Expected:
- all tests pass

- [ ] **Step 2: Build frontend assets**

Run:
```bash
npm run build
```

Expected:
- Vite build passes

- [ ] **Step 3: Commit only the relevant files**

Run:
```bash
git add docs/superpowers/specs/2026-03-14-website-settings-compact-admin-design.md docs/superpowers/plans/2026-03-14-website-settings-compact-admin-plan.md resources/views/settings/website.blade.php resources/views/settings/partials/website-media-studio-script.blade.php resources/views/settings/partials/website-workspace-header.blade.php resources/views/settings/partials/website-workspace-tabs.blade.php resources/views/settings/partials/website-workspace-overview.blade.php resources/views/settings/partials/website-workspace-content.blade.php resources/views/settings/partials/website-workspace-media.blade.php resources/views/settings/partials/website-workspace-pages.blade.php resources/views/settings/partials/website-workspace-publish.blade.php resources/js/settings/website-media-studio.js tests/Feature/SettingsWebsiteConfigurationTest.php
git commit -m "feat: compact website settings workspace"
```

- [ ] **Step 4: Push master**

Run:
```bash
git push origin master
```
