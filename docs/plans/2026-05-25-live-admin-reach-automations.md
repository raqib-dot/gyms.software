# Live Admin Reach Automations Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Wire the redesigned super-admin Reach > Automations React page to real Laravel automation, template, log, analytics, and activity data.

**Architecture:** Add first-class platform automation and automation log tables while preserving existing `ReachAutomationSetting`, `ReachEmailTemplate`, and `EmailLog` behavior. The admin controller returns a single JSON payload for the React page, exposes focused mutation endpoints, and keeps legacy settings synced so existing send paths continue to work.

**Tech Stack:** Laravel controllers/models/migrations/seeders, PHPUnit feature/unit tests, React JSX via Vite, axios with CSRF, existing admin Blade shell/sidebar/topbar.

---

### Task 1: Red Tests For Live Contract

**Files:**
- Create: `tests/Feature/AdminReachAutomationLiveTest.php`
- Modify: `tests/Unit/ReachAutomationsReactSourceTest.php`

**Step 1: Write failing feature tests**

Cover required route names, data payload shape, real metric aggregation from `EmailLog` and `ReachAutomationLog`, persisted toggle/template updates, create/edit, duplicate, protected system deletes, activity pagination/filtering, and analytics aggregation.

**Step 2: Write failing React source assertions**

Assert required component names exist: `AutomationMetricCards`, `AutomationFilters`, `AutomationWorkflowTable`, `AutomationStatusBadge`, `AutomationChannelBadge`, `AutomationTemplateSelect`, `AutomationRowActions`, `AutomationAnalyticsDrawer`, `AutomationCreateEditForm`, `EmptyState`, `LoadingState`, and `ErrorState`.

**Step 3: Run red tests**

Run: `vendor\bin\phpunit.bat tests\Feature\AdminReachAutomationLiveTest.php tests\Unit\ReachAutomationsReactSourceTest.php --no-coverage`

Expected: FAIL because models/routes/endpoints/components are not implemented yet.

### Task 2: Live Automation Schema And Models

**Files:**
- Create: `database/migrations/2026_05_25_120000_create_reach_automations_live_tables.php`
- Create: `app/Models/ReachAutomation.php`
- Create: `app/Models/ReachAutomationLog.php`
- Create: `app/Models/ReachSmsTemplate.php`

**Step 1: Add schema**

Create `reach_automations`, `reach_automation_logs`, and `reach_sms_templates` with the fields requested by the product spec. Keep provider credentials out of log payloads and add useful indexes for key/status/channel/date filters.

**Step 2: Add models**

Add fillable attributes, casts, soft deletes where suitable, and relationships to email template, SMS template, automation logs, gym, user, and creator/updater users.

### Task 3: Defaults And Data Mapping

**Files:**
- Create: `app/Services/ReachAutomationDefaults.php`
- Create: `database/seeders/ReachAutomationSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`

**Step 1: Define system automations**

Use the eight platform automation keys from `ReachEmailTemplateLibrary::adminAutomationTemplates()` and add channel, trigger, description, wired/not-wired, status, and delay defaults.

**Step 2: Ensure idempotent setup**

Use `updateOrCreate` by key, preserve existing custom values, link existing platform templates, and sync `ReachAutomationSetting` for system email automations.

### Task 4: Admin Controller And Routes

**Files:**
- Modify: `routes/web.php`
- Replace/update: `app/Http/Controllers/Admin/AdminReachAutomationController.php`
- Create: `resources/views/admin/reach/automations/form.blade.php`
- Create: `resources/views/admin/reach/automations/activity.blade.php`

**Step 1: Add routes**

Add the required authenticated admin routes, including data, create, store, edit, update, toggle, template update, duplicate, analytics, activity, and activity data. Keep the old POST settings shape as a backwards-compatible branch inside `store`.

**Step 2: Implement payloads and mutations**

Return the requested JSON shape, validate create/update/template actions, optimistic-safe mutation responses, real activity pagination, and analytics aggregation from `reach_automation_logs` plus existing `email_logs`.

### Task 5: React Wiring

**Files:**
- Replace/update: `resources/js/reach-automations/index.jsx`
- Modify: `resources/css/reach-automations.css`

**Step 1: Use initial payload and refreshable API data**

Render from server-provided payload first, then refresh via `/admin/reach/automations/data`. Use axios with existing CSRF defaults.

**Step 2: Wire interactions**

Persist toggle/template changes with rollback and toasts, route Templates/Campaigns/New/Edit/View Logs, duplicate custom rows, open analytics drawer, and show honest empty/loading/error states.

**Step 3: Add create/edit/activity modes**

Render `AutomationCreateEditForm` for dedicated create/edit pages and an activity table for `/admin/reach/automations/activity`.

### Task 6: Verification

**Files:**
- Test: `tests/Feature/AdminReachAutomationLiveTest.php`
- Test: `tests/Feature/ReachAutomationsReactPageTest.php`
- Test: `tests/Unit/ReachAutomationsReactSourceTest.php`

**Step 1: Run Laravel checks**

Run:
- `php artisan route:list --path=admin/reach/automations`
- `php artisan migrate`
- `php artisan db:seed --class=ReachAutomationSeeder`
- `vendor\bin\phpunit.bat tests\Feature\AdminReachAutomationLiveTest.php tests\Feature\ReachAutomationsReactPageTest.php tests\Unit\ReachAutomationsReactSourceTest.php --no-coverage`

**Step 2: Run frontend checks**

Run: `npm run build`

**Step 3: Browser verify**

Start the local app if needed and use the in-app browser for the admin page. Check no console errors, light/dark mode, create, edit, toggle, template persistence, filters, recent activity empty state, activity page, and analytics drawer.
