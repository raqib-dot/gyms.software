# Cluster Platform Integrations Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Make the admin node the source of truth for platform Stripe billing and Twilio settings, with child nodes fetching and caching those settings locally, while keeping Stripe on the existing admin billing screen and adding Twilio to a new admin settings integrations page.

**Architecture:** Stripe continues to use the existing billing UI but saves to `Setting` rows instead of `.env`. Twilio gets a new admin integrations UI backed by `Setting` rows. Child nodes resolve both integrations through cluster-aware services that fetch from the admin node first, cache into local `Setting` rows, and then apply runtime config in memory.

**Tech Stack:** Laravel, Eloquent `Setting` model, internal cluster API routes, Stripe SDK, Twilio SDK, PHPUnit feature tests.

---

### Task 1: Add failing route and page tests for admin integrations

**Files:**
- Modify: `routes/web.php`
- Test: `tests/Feature/Admin/AdminTwilioIntegrationsPageTest.php`

**Step 1: Write the failing test**

Create `tests/Feature/Admin/AdminTwilioIntegrationsPageTest.php` with coverage for:
- software admin can open `GET /admin/settings/integrations`
- non-admin gets `403`
- page contains Twilio fields and test action

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioIntegrationsPageTest.php
```
Expected: FAIL because the route/view does not exist yet.

**Step 3: Write minimal implementation**

Add routes in `routes/web.php` inside the admin settings group:
```php
Route::get('/integrations', [AdminSettingsController::class, 'integrations'])->name('integrations');
Route::put('/integrations/twilio', [AdminSettingsController::class, 'updateTwilio'])->name('integrations.twilio.update');
Route::post('/integrations/twilio/test', [AdminSettingsController::class, 'testTwilio'])->name('integrations.twilio.test');
```

Add placeholder controller methods in `app/Http/Controllers/Admin/AdminSettingsController.php` returning a simple view.

Create `resources/views/admin/settings/integrations.blade.php` with a simple Twilio section header and fields.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioIntegrationsPageTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add routes/web.php app/Http/Controllers/Admin/AdminSettingsController.php resources/views/admin/settings/integrations.blade.php tests/Feature/Admin/AdminTwilioIntegrationsPageTest.php
git commit -m "feat: add admin twilio integrations page"
```

### Task 2: Add failing tests for Twilio settings persistence rules

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminSettingsController.php`
- Test: `tests/Feature/Admin/AdminTwilioSettingsPersistenceTest.php`

**Step 1: Write the failing test**

Create tests for:
- save Twilio `account_sid` and `webhook_base_url` into `Setting`
- save `auth_token` encrypted into `Setting`
- blank `auth_token` keeps the existing token
- explicit clear removes the existing token

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioSettingsPersistenceTest.php
```
Expected: FAIL because update logic is missing.

**Step 3: Write minimal implementation**

In `app/Http/Controllers/Admin/AdminSettingsController.php`:
- add validation for:
```php
'account_sid' => 'nullable|string|max:255',
'auth_token' => 'nullable|string|max:5000',
'auth_token_clear' => 'nullable|boolean',
'webhook_base_url' => 'nullable|url|max:255',
```
- persist with:
```php
Setting::set('services.twilio.account_sid', trim((string) $validated['account_sid']), 'string');
Setting::set('services.twilio.webhook_base_url', trim((string) $validated['webhook_base_url']), 'string');
Setting::set('services.twilio.auth_token', trim((string) $validated['auth_token']), 'encrypted');
```
- implement keep-existing and clear-token behavior.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioSettingsPersistenceTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Http/Controllers/Admin/AdminSettingsController.php tests/Feature/Admin/AdminTwilioSettingsPersistenceTest.php
git commit -m "feat: persist admin twilio settings in database"
```

### Task 3: Add failing tests for Twilio integration connectivity check

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminSettingsController.php`
- Test: `tests/Feature/Admin/AdminTwilioSettingsTestActionTest.php`

**Step 1: Write the failing test**

Create tests for `POST /admin/settings/integrations/twilio/test` covering:
- missing credentials returns validation/config error
- submitted credentials are used for the test call
- successful response returns a success flash/message
- API failure returns a helpful failure flash/message

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioSettingsTestActionTest.php
```
Expected: FAIL because the test action does not exist.

**Step 3: Write minimal implementation**

In `AdminSettingsController` add `testTwilio()` that:
- resolves submitted values first, stored values second
- fails if `account_sid` or `auth_token` is missing
- uses `Twilio\Rest\Client` to fetch the account or a lightweight list call
- returns redirect with `success` or `error`

Keep the implementation local to the controller first; refactor to a helper later if needed.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioSettingsTestActionTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Http/Controllers/Admin/AdminSettingsController.php tests/Feature/Admin/AdminTwilioSettingsTestActionTest.php
git commit -m "feat: add admin twilio integration test action"
```

### Task 4: Add failing tests for cluster-served Twilio config

**Files:**
- Modify: `routes/internal.php`
- Modify: `app/Http/Controllers/Internal/ClusterController.php`
- Test: `tests/Feature/Cluster/TwilioConfigClusterApiTest.php`

**Step 1: Write the failing test**

Create tests for:
- admin node serves `GET /api/internal/config/twilio`
- child node gets `403` for that route
- payload includes `account_sid`, `auth_token`, and `webhook_base_url`
- payload reads from `Setting` first and env fallback second

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\TwilioConfigClusterApiTest.php
```
Expected: FAIL because the endpoint does not exist.

**Step 3: Write minimal implementation**

Add to `routes/internal.php`:
```php
Route::get('/config/twilio', [ClusterController::class, 'twilioConfig']);
```

Add to `ClusterController`:
- `public function twilioConfig(): JsonResponse`
- helper method that resolves admin Twilio settings from `Setting` with env fallback

Response shape:
```php
return response()->json([
    'success' => true,
    'twilio' => [
        'account_sid' => $accountSid,
        'auth_token' => $authToken,
        'webhook_base_url' => $webhookBaseUrl,
    ],
]);
```

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\TwilioConfigClusterApiTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add routes/internal.php app/Http/Controllers/Internal/ClusterController.php tests/Feature/Cluster/TwilioConfigClusterApiTest.php
git commit -m "feat: expose twilio config over cluster api"
```

### Task 5: Add failing tests for Twilio runtime resolution and child-node cache

**Files:**
- Create: `app/Services/TwilioConfigService.php`
- Modify: `app/Services/TwilioService.php`
- Test: `tests/Feature/Cluster/TwilioConfigServiceTest.php`

**Step 1: Write the failing test**

Create tests for `TwilioConfigService` covering:
- admin node resolves from `Setting` first, env fallback second
- child node fetches admin config through `ServerConnector`
- successful child fetch caches values in local `Setting` rows
- failed child fetch falls back to cached local values
- runtime `config('services.twilio.*')` is updated after resolution

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\TwilioConfigServiceTest.php
```
Expected: FAIL because the service does not exist.

**Step 3: Write minimal implementation**

Create `app/Services/TwilioConfigService.php` with methods shaped like:
```php
public function resolveConfig(): array
private function localConfig(): array
private function adminSettingsConfig(): array
private function persistCachedConfig(array $config): void
private function applyRuntimeConfig(array $config): void
```

In `app/Services/TwilioService.php` inject or resolve `TwilioConfigService` before creating the SDK client so the Twilio SDK uses resolved runtime config.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\TwilioConfigServiceTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Services/TwilioConfigService.php app/Services/TwilioService.php tests/Feature/Cluster/TwilioConfigServiceTest.php
git commit -m "feat: resolve twilio config from admin with child cache"
```

### Task 6: Add failing tests for Stripe database-backed admin billing config

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminBillingController.php`
- Modify: `app/Services/StripeBillingConfigService.php`
- Test: `tests/Feature/Billing/AdminStripeBillingSettingsStorageTest.php`

**Step 1: Write the failing test**

Create tests for:
- admin billing update writes to `Setting` rows instead of `.env`
- admin billing page reads `Setting` values first
- env values still act as fallback on admin when settings are absent
- child resolution still works with existing billing flows

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Billing\AdminStripeBillingSettingsStorageTest.php
```
Expected: FAIL because the controller still writes `.env`.

**Step 3: Write minimal implementation**

In `AdminBillingController`:
- replace `updateEnvFile()` usage for platform Stripe billing with `Setting::set(...)`
- read values for the billing form from `Setting::get(...)` with config/env fallback

In `StripeBillingConfigService`:
- read admin-node config from `Setting` first, env fallback second
- replace `persistEnvConfig()` with `persistCachedConfig()` that writes local child cache to `Setting`
- keep `applyRuntimeConfig()` so existing consumers continue using `config('services.stripe.*')`

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Billing\AdminStripeBillingSettingsStorageTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Http/Controllers/Admin/AdminBillingController.php app/Services/StripeBillingConfigService.php tests/Feature/Billing/AdminStripeBillingSettingsStorageTest.php
git commit -m "refactor: store stripe billing config in settings"
```

### Task 7: Add failing tests for child-node Stripe cache behavior

**Files:**
- Modify: `app/Services/StripeBillingConfigService.php`
- Test: `tests/Feature/Cluster/StripeBillingConfigCacheTest.php`

**Step 1: Write the failing test**

Create tests for:
- child fetches Stripe config from `/api/internal/config/stripe`
- child saves fetched values into local `Setting` rows
- child uses cached settings if the admin node is unavailable
- child does not write fetched values into `.env`

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\StripeBillingConfigCacheTest.php
```
Expected: FAIL because env persistence still exists.

**Step 3: Write minimal implementation**

Update `StripeBillingConfigService`:
- remove `persistEnvConfig()` call from child resolution path
- add `persistCachedConfig()` using `Setting::set`
- keep config application identical

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Cluster\StripeBillingConfigCacheTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Services/StripeBillingConfigService.php tests/Feature/Cluster/StripeBillingConfigCacheTest.php
git commit -m "refactor: cache stripe config in database on child nodes"
```

### Task 8: Add failing regression tests for SMS flows with resolved Twilio config

**Files:**
- Modify: `app/Services/SmsBillingService.php`
- Modify: `app/Services/SmsAddonService.php`
- Modify: `app/Services/TwilioService.php`
- Test: `tests/Feature/Sms/TwilioResolvedConfigSmsRegressionTest.php`
- Test: `tests/Feature/Sms/WebhookSignatureResolvedConfigTest.php`

**Step 1: Write the failing test**

Create regression tests for:
- SMS send path still works when Twilio credentials come from `Setting`/resolved config instead of env
- webhook signature validation still works with resolved Twilio auth token
- number search and purchase paths still use resolved Twilio config

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Sms\TwilioResolvedConfigSmsRegressionTest.php tests\Feature\Sms\WebhookSignatureResolvedConfigTest.php
```
Expected: FAIL until Twilio resolution is wired through the service stack.

**Step 3: Write minimal implementation**

Adjust only what is necessary so SMS code paths call the updated `TwilioService` without directly depending on env-populated config.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Sms\TwilioResolvedConfigSmsRegressionTest.php tests\Feature\Sms\WebhookSignatureResolvedConfigTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add app/Services/TwilioService.php app/Services/SmsBillingService.php app/Services/SmsAddonService.php tests/Feature/Sms/TwilioResolvedConfigSmsRegressionTest.php tests/Feature/Sms/WebhookSignatureResolvedConfigTest.php
git commit -m "test: cover sms flows with resolved twilio config"
```

### Task 9: Add admin navigation and page polish

**Files:**
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Modify: `resources/views/admin/settings/index.blade.php`
- Modify: `resources/views/admin/settings/integrations.blade.php`
- Test: `tests/Feature/Admin/AdminSettingsNavigationTest.php`

**Step 1: Write the failing test**

Create tests for:
- admin sidebar shows integrations destination
- integrations page highlights active nav state
- billing page remains the Stripe home for platform billing

**Step 2: Run test to verify it fails**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminSettingsNavigationTest.php
```
Expected: FAIL because the nav target does not exist or is not linked.

**Step 3: Write minimal implementation**

Add an admin nav entry for the integrations page and keep the existing billing entry for Stripe.

Keep the integrations page focused on Twilio and other non-billing platform API settings.

**Step 4: Run test to verify it passes**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminSettingsNavigationTest.php
```
Expected: PASS.

**Step 5: Commit**

```bash
git add resources/views/layouts/partials/sidebar.blade.php resources/views/admin/settings/index.blade.php resources/views/admin/settings/integrations.blade.php tests/Feature/Admin/AdminSettingsNavigationTest.php
git commit -m "feat: add admin integrations navigation"
```

### Task 10: Run full verification and update operator docs

**Files:**
- Modify: `.env.master.example`
- Modify: `.env.slave.example`
- Modify: `docs/plans/2026-04-18-cluster-platform-integrations-design.md`
- Modify: `docs/plans/2026-04-18-cluster-platform-integrations.md`

**Step 1: Write the failing test or checklist**

Create a short rollout checklist in the design doc stating:
- admin node enters Stripe via billing UI
- admin node enters Twilio via integrations UI
- child env `TWILIO_*` values are deprecated
- admin env fallback remains temporary for rollout only

**Step 2: Run targeted verification commands**

Run:
```powershell
vendor\bin\phpunit --no-coverage tests\Feature\Admin\AdminTwilioIntegrationsPageTest.php tests\Feature\Admin\AdminTwilioSettingsPersistenceTest.php tests\Feature\Admin\AdminTwilioSettingsTestActionTest.php tests\Feature\Cluster\TwilioConfigClusterApiTest.php tests\Feature\Cluster\TwilioConfigServiceTest.php tests\Feature\Billing\AdminStripeBillingSettingsStorageTest.php tests\Feature\Cluster\StripeBillingConfigCacheTest.php tests\Feature\Sms\TwilioResolvedConfigSmsRegressionTest.php tests\Feature\Sms\WebhookSignatureResolvedConfigTest.php tests\Feature\Admin\AdminSettingsNavigationTest.php
```
Expected: PASS.

Run:
```powershell
php artisan route:list | Select-String 'admin/settings/integrations|api/internal/config/twilio|api/internal/config/stripe'
```
Expected: the new admin integrations routes and internal config routes are present.

**Step 3: Update env examples minimally**

Keep admin env fallback notes but mark child `TWILIO_*` values as deprecated fallback only.

**Step 4: Commit**

```bash
git add .env.master.example .env.slave.example docs/plans/2026-04-18-cluster-platform-integrations-design.md docs/plans/2026-04-18-cluster-platform-integrations.md
git commit -m "docs: document cluster-managed platform integrations"
```
