# Stripe Partner Connect (Recurring + One-Off) Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver Stripe gym-owner partner OAuth connect (admin-owned config, strict node ownership, no fallbacks) and enable gym-owner recurring + one-off member payments through connected Stripe accounts.

**Architecture:** Mirror the GoCardless partner-connect pattern: canonical admin Stripe partner config synchronized to nodes; per-gym Stripe connection rows in `gym_payment_connections`; strict node gate checks on connect/test/disconnect/runtime; connected-account-based checkout and webhook reconciliation; admin diagnostics and gym-owner UX aligned with GoCardless.

**Tech Stack:** Laravel 12, Blade, Stripe PHP SDK + HTTP client, internal cluster API routes (`/api/internal/*`), queue-backed node sync (`ClusterSyncJobService`), PHPUnit feature/unit coverage

---

## Scope Check

This plan covers one subsystem family: Stripe partner-connect for gym-owner member billing and related admin/node orchestration. It does not replace platform Stripe billing for gyms.software subscription charging.

## File Structure

## Create

- `app/Services/StripePartnerService.php`  
  Stripe partner configuration resolver, OAuth URL builder, token exchange, connection persistence, readiness/verification summary.

- `app/Http/Requests/Settings/ConnectStripeRequest.php`  
  Gym-owner connect request validator (`environment`).

- `app/Http/Controllers/Settings/StripeConnectionController.php`  
  Start/callback/disconnect actions with strict node ownership checks.

- `resources/views/settings/integrations/stripe-connect.blade.php`  
  Stripe connect card partial for gym-owner integrations page.

- `database/migrations/2026_04_04_120000_add_unique_provider_account_to_gym_payment_connections.php`  
  Unique mapping constraint for provider account IDs.

- `tests/Feature/Settings/StripeConnectionTest.php`  
  Connect lifecycle, callback redirects, strict node gate behavior.

- `tests/Feature/InternalStripeConnectSettingsSyncTest.php`  
  Admin/client internal config serving + sync endpoint boundaries.

- `tests/Feature/AdminStripeConnectIntegrationOverviewTest.php`  
  Admin Stripe partner overview and remote node connection summary behavior.

## Modify

- `routes/web.php`
- `routes/internal.php`
- `app/Http/Controllers/SettingsController.php`
- `app/Http/Controllers/Internal/ClusterController.php`
- `app/Http/Controllers/Admin/AdminBillingController.php`
- `resources/views/settings/integrations.blade.php`
- `resources/views/admin/billing/index.blade.php`
- `resources/views/admin/billing/payments.blade.php` (if needed for navigation cohesion)
- `resources/views/layouts/partials/sidebar.blade.php`
- `app/Support/Payments/PaymentMethodAvailabilityService.php`
- `app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php`
- `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
- `app/Http/Controllers/KioskController.php`
- `app/Http/Controllers/Webhooks/StripeWebhookController.php`
- `app/Models/GymPaymentConnection.php` (if helper methods/constants required)
- `config/services.php` (Stripe connect keys)
- `.env.master.example.2`
- `.env.slave.example.2`
- `README.md`
- `node_notes.md`
- `DEPLOYMENT.md`

## Existing Tests To Update

- `tests/Feature/Settings/PaymentIntegrationTestActionsTest.php`
- `tests/Unit/PaymentMethodAvailabilityServiceTest.php`
- `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`
- `tests/Feature/AdminSettingsIntegrationTestButtonsTest.php` (if admin settings integration tests assume old Stripe shape)

## Notes

- Do not add fallback-to-admin/master behavior for gym payment runtime.
- Any node discrepancy must return explicit blocking errors.
- Keep existing platform Stripe billing (`StripeBillingConfigService`) intact for gyms.software subscription charging unless explicitly targeted in a task below.
- Queue-backed sync behavior for admin->client config propagation must remain first-class.

## Chunk 1: Stripe Partner Config Foundation

### Task 1: Add Stripe partner service and canonical config model

**Files:**
- Create: `app/Services/StripePartnerService.php`
- Modify: `config/services.php`
- Test: `tests/Feature/InternalStripeConnectSettingsSyncTest.php`

- [ ] **Step 1: Write the failing tests for config status behavior**

Add tests that prove:
- required partner keys are surfaced as missing when absent,
- client-node runtime does not silently fallback to env-only values when DB config rows are missing,
- settings normalization handles sandbox/live endpoint pairs and encrypted secrets.

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\InternalStripeConnectSettingsSyncTest.php`

Expected: FAIL because `StripePartnerService` and Stripe connect config contracts do not exist.

- [ ] **Step 3: Implement minimal partner service**

Implementation checklist:
- add `configurationStatus()` and `isConnectReady()` methods,
- add strict config read helper from `Setting` rows,
- add optional admin-pull sync strategy only through explicit internal endpoint contracts (no implicit fallback to unrelated config),
- define canonical key list and encrypted key list.

- [ ] **Step 4: Run test to verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\InternalStripeConnectSettingsSyncTest.php`

Expected: PASS for config status and strict read behavior.

- [ ] **Step 5: Commit**

```bash
git add app/Services/StripePartnerService.php config/services.php tests/Feature/InternalStripeConnectSettingsSyncTest.php
git commit -m "feat: add stripe partner config service and strict settings model"
```

### Task 2: Add internal admin/client Stripe partner config endpoints

**Files:**
- Modify: `routes/internal.php`
- Modify: `app/Http/Controllers/Internal/ClusterController.php`
- Test: `tests/Feature/InternalStripeConnectSettingsSyncTest.php`

- [ ] **Step 1: Write failing endpoint contract tests**

Add tests for:
- admin-only `GET /api/internal/config/stripe-connect`,
- client-only `POST /api/internal/config/stripe-connect/sync`,
- payload persistence in `settings`,
- explicit 403/400 role boundary failures.

- [ ] **Step 2: Run targeted tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\InternalStripeConnectSettingsSyncTest.php`

Expected: FAIL because routes/methods are missing.

- [ ] **Step 3: Implement internal endpoint wiring**

Implementation checklist:
- add internal routes for stripe-connect config get/sync,
- implement controller methods mirroring GoCardless sync style,
- validate and persist settings with encrypted handling for secrets,
- return structured success/error payloads.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\InternalStripeConnectSettingsSyncTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add routes/internal.php app/Http/Controllers/Internal/ClusterController.php tests/Feature/InternalStripeConnectSettingsSyncTest.php
git commit -m "feat: add internal stripe connect config sync endpoints"
```

## Chunk 2: Gym-Owner Stripe Connect Lifecycle

### Task 3: Implement gym-owner Stripe OAuth connect controller

**Files:**
- Create: `app/Http/Requests/Settings/ConnectStripeRequest.php`
- Create: `app/Http/Controllers/Settings/StripeConnectionController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Settings/StripeConnectionTest.php`

- [ ] **Step 1: Write failing lifecycle tests**

Add tests for:
- start connect redirects to Stripe authorize URL with state + environment,
- callback persists `gym_payment_connections` row (`provider='stripe'`),
- disconnect clears tokens and marks disconnected,
- callback error paths return actionable messages.

- [ ] **Step 2: Run test and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\StripeConnectionTest.php`

Expected: FAIL because request/controller/routes do not exist.

- [ ] **Step 3: Implement lifecycle and strict node checks**

Implementation checklist:
- mirror GoCardless controller behavior for:
  - state/session/cache tracking,
  - host-aware callback redirect,
  - strict node ownership checks (`server_node_id` + current node registry row),
  - storage readiness handling,
  - callback result query-to-flash forwarding pattern.
- use `StripePartnerService` for authorize URL, token exchange, and connection persistence.

- [ ] **Step 4: Run tests to verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\StripeConnectionTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Requests/Settings/ConnectStripeRequest.php app/Http/Controllers/Settings/StripeConnectionController.php routes/web.php tests/Feature/Settings/StripeConnectionTest.php
git commit -m "feat: add gym owner stripe oauth connect lifecycle"
```

### Task 4: Replace gym-owner Stripe manual fields with Stripe Connect UI

**Files:**
- Create: `resources/views/settings/integrations/stripe-connect.blade.php`
- Modify: `resources/views/settings/integrations.blade.php`
- Modify: `app/Http/Controllers/SettingsController.php`
- Modify: `tests/Feature/Settings/PaymentIntegrationSurfaceTest.php`
- Modify: `tests/Feature/Settings/PaymentIntegrationTestActionsTest.php`

- [ ] **Step 1: Write failing UI/controller tests**

Add/update tests proving:
- Stripe card shows connect/reconnect/disconnect/test actions and status badges,
- old secret/account input fields are absent,
- integrations page view model includes Stripe connection verification summary,
- callback query result gets converted to session flash on integrations route.

- [ ] **Step 2: Run targeted tests and verify failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php tests\Feature\Settings\PaymentIntegrationTestActionsTest.php`

Expected: FAIL because page/controller still use legacy field-based Stripe config.

- [ ] **Step 3: Implement UI and view-model switch**

Implementation checklist:
- remove `updateStripeIntegration` + `testStripeIntegration` legacy secret/account behavior from the gym-owner path,
- add Stripe connection summary + readiness messaging using `StripePartnerService`,
- add connect button environment selector and test button using new route contracts,
- keep copy concise and customer-focused.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\PaymentIntegrationSurfaceTest.php tests\Feature\Settings\PaymentIntegrationTestActionsTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add resources/views/settings/integrations.blade.php resources/views/settings/integrations/stripe-connect.blade.php app/Http/Controllers/SettingsController.php tests/Feature/Settings/PaymentIntegrationSurfaceTest.php tests/Feature/Settings/PaymentIntegrationTestActionsTest.php
git commit -m "feat: switch gym stripe integration ui to partner connect"
```

## Chunk 3: Runtime Payment Paths (One-Off + Recurring)

### Task 5: Move Stripe availability logic to Stripe connection rows

**Files:**
- Modify: `app/Support/Payments/PaymentMethodAvailabilityService.php`
- Modify: `tests/Unit/PaymentMethodAvailabilityServiceTest.php`

- [ ] **Step 1: Add failing unit tests for stripe health rules**

Cover:
- Stripe health requires connected Stripe connection row and readiness metadata,
- no fallback to `integrations.stripe.secret` or `integrations.stripe.account_id`,
- unavailable reason clearly describes missing Stripe connection/setup status.

- [ ] **Step 2: Run unit tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Unit\PaymentMethodAvailabilityServiceTest.php`

Expected: FAIL against current legacy setting-based stripe health checks.

- [ ] **Step 3: Implement strict Stripe health/readiness checks**

Implementation checklist:
- add `stripeConnection()` lookup using `GymPaymentConnection::findForGym(..., 'stripe', 'connected', latest: true)`,
- evaluate readiness from Stripe connection metadata,
- remove legacy secret/account checks from runtime availability.

- [ ] **Step 4: Re-run unit tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Unit\PaymentMethodAvailabilityServiceTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Support/Payments/PaymentMethodAvailabilityService.php tests/Unit/PaymentMethodAvailabilityServiceTest.php
git commit -m "feat: resolve stripe availability from connection records"
```

### Task 6: Enable recurring Stripe in website checkout flow

**Files:**
- Modify: `app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php`
- Modify: `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
- Modify: `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`

- [ ] **Step 1: Add failing recurring Stripe checkout tests**

Add/update tests proving:
- recurring plans can start Stripe checkout (`mode=subscription`),
- one-off plans still use `mode=payment`,
- checkout uses gym connected account from Stripe connection row,
- legacy `integrations.stripe.account_id` is not required.

- [ ] **Step 2: Run targeted tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\TenantWebsite\PublicMembershipGoCardlessCheckoutTest.php`

Expected: FAIL because recurring Stripe is blocked and credential resolution uses legacy settings.

- [ ] **Step 3: Implement recurring + one-off runtime switch**

Implementation checklist:
- remove one-off-only validation message for Stripe recurring plans,
- split Stripe session payload by plan recurrence:
  - recurring -> `mode=subscription`,
  - one-off -> `mode=payment`,
- resolve Stripe credentials from partner service + Stripe gym connection row,
- enforce strict node/gym assignment checks where applicable for hosted flows.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\TenantWebsite\PublicMembershipGoCardlessCheckoutTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php
git commit -m "feat: enable recurring stripe checkout via connected accounts"
```

### Task 7: Update kiosk Stripe runtime resolution to connection records

**Files:**
- Modify: `app/Http/Controllers/KioskController.php`
- Modify: `tests/Feature/KioskRegistrationPaymentMethodControlsTest.php` (and/or existing kiosk checkout tests)

- [ ] **Step 1: Add failing kiosk runtime tests**

Cover:
- kiosk Stripe flow reads account from Stripe connection row,
- missing Stripe connection produces explicit unavailable error,
- no fallback to legacy `integrations.stripe.account_id`.

- [ ] **Step 2: Run targeted kiosk tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\KioskRegistrationPaymentMethodControlsTest.php`

Expected: FAIL with current setting-based account lookup.

- [ ] **Step 3: Implement kiosk Stripe connection resolution**

Implementation checklist:
- replace `stripeConnectedAccountIdForGym()` setting lookup with Stripe connection resolver,
- keep error messages explicit and user-facing,
- align metadata writes with connected-account source-of-truth.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\KioskRegistrationPaymentMethodControlsTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/KioskController.php tests/Feature/KioskRegistrationPaymentMethodControlsTest.php
git commit -m "feat: switch kiosk stripe routing to connection source of truth"
```

## Chunk 4: Admin Stripe Partner Console + Webhook Reconciliation

### Task 8: Add admin Stripe partner overview and node sync operations

**Files:**
- Modify: `app/Http/Controllers/Admin/AdminBillingController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/admin/billing/index.blade.php`
- Create/Modify: `resources/views/admin/billing/stripe-connect.blade.php` (or embed section into existing admin billing view)
- Modify: `resources/views/layouts/partials/sidebar.blade.php`
- Test: `tests/Feature/AdminStripeConnectIntegrationOverviewTest.php`

- [ ] **Step 1: Write failing admin overview tests**

Add tests for:
- admin can view Stripe partner config health and generated redirect/webhook URLs,
- admin can save/update Stripe partner settings,
- admin pushes partner settings to client nodes with error reporting,
- admin can view Stripe gym connection summaries (local + remote nodes),
- admin can disconnect a remote-hosted Stripe gym connection via relay.

- [ ] **Step 2: Run tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\AdminStripeConnectIntegrationOverviewTest.php`

Expected: FAIL because overview and relay methods/routes are missing.

- [ ] **Step 3: Implement admin page, actions, and sync**

Implementation checklist:
- mirror GoCardless admin orchestration:
  - config update/test,
  - node sync push + queue behavior,
  - remote summary fetch and mismatch highlighting,
  - disconnect relay.
- keep Stripe partner config separate from platform billing Stripe keys.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\AdminStripeConnectIntegrationOverviewTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Admin/AdminBillingController.php routes/web.php resources/views/admin/billing/index.blade.php resources/views/admin/billing/stripe-connect.blade.php resources/views/layouts/partials/sidebar.blade.php tests/Feature/AdminStripeConnectIntegrationOverviewTest.php
git commit -m "feat: add admin stripe partner connect console and node sync"
```

### Task 9: Harden Stripe webhook mapping to gym connection rows

**Files:**
- Modify: `app/Http/Controllers/Webhooks/StripeWebhookController.php`
- Modify/Create: Stripe webhook feature tests (e.g. `tests/Feature/StripeWebhookPaymentFailureLoggingTest.php` + new connect mapping tests)
- Modify: `tests/Feature/SubscriptionCancellationFlowTest.php` where required

- [ ] **Step 1: Add failing webhook mapping tests**

Cover:
- webhook event resolves gym by connected account mapping,
- missing or ambiguous mapping fails hard and logs diagnostics,
- valid mapping updates only the target gym records.

- [ ] **Step 2: Run targeted webhook tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\StripeWebhookPaymentFailureLoggingTest.php tests\Feature\SubscriptionCancellationFlowTest.php`

Expected: FAIL where existing webhook paths only map via `stripe_subscription_id`.

- [ ] **Step 3: Implement strict webhook mapping**

Implementation checklist:
- derive connected account context from Stripe event payload/request context,
- resolve `GymPaymentConnection` (`provider='stripe'`, `provider_account_id`),
- block on missing/duplicate mappings with clear audit details,
- keep subscription-failure logging behavior intact.

- [ ] **Step 4: Re-run tests and verify pass**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\StripeWebhookPaymentFailureLoggingTest.php tests\Feature\SubscriptionCancellationFlowTest.php`

Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Webhooks/StripeWebhookController.php tests/Feature/StripeWebhookPaymentFailureLoggingTest.php tests/Feature/SubscriptionCancellationFlowTest.php
git commit -m "feat: map stripe webhooks through gym connection accounts"
```

## Chunk 5: Migration, Documentation, and Final Verification

### Task 10: Add DB constraint + documentation + full regression run

**Files:**
- Create: `database/migrations/2026_04_04_120000_add_unique_provider_account_to_gym_payment_connections.php`
- Modify: `README.md`
- Modify: `node_notes.md`
- Modify: `DEPLOYMENT.md`
- Modify: `.env.master.example.2`
- Modify: `.env.slave.example.2`

- [ ] **Step 1: Add failing migration-level test (or feature assertion)**

Add a test ensuring duplicate Stripe `provider_account_id` cannot be linked to multiple gyms while allowing null account values before connection.

- [ ] **Step 2: Run targeted tests and confirm failure**

Run: `vendor\bin\phpunit --no-coverage tests\Feature\Settings\StripeConnectionTest.php`

Expected: FAIL before new DB constraint and enforcement checks.

- [ ] **Step 3: Implement migration and docs updates**

Implementation checklist:
- add unique index on `provider` + `provider_account_id`,
- add rollout notes for strict node behavior and no fallback runtime,
- document admin->client sync and queue retry behavior,
- document Stripe redirect URL whitelist requirements.

- [ ] **Step 4: Run focused + broad verification suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\Settings\StripeConnectionTest.php tests\Feature\InternalStripeConnectSettingsSyncTest.php tests\Feature\AdminStripeConnectIntegrationOverviewTest.php tests\Unit\PaymentMethodAvailabilityServiceTest.php tests\Feature\TenantWebsite\PublicMembershipGoCardlessCheckoutTest.php tests\Feature\Settings\PaymentIntegrationSurfaceTest.php
```

Then run:

```bash
vendor\bin\phpunit --no-coverage
```

Expected: focused suite PASS; full suite PASS (or only pre-existing known issues).

- [ ] **Step 5: Commit**

```bash
git add database/migrations/2026_04_04_120000_add_unique_provider_account_to_gym_payment_connections.php README.md node_notes.md DEPLOYMENT.md .env.master.example.2 .env.slave.example.2
git commit -m "chore: document stripe partner connect rollout and add mapping constraint"
```

## Execution Notes

- Preserve strict-node behavior and explicit errors throughout implementation.
- Do not add fallback reads from legacy Stripe integration settings once runtime cutover is in place.
- Keep platform Stripe billing paths separated from gym-owner member payment Stripe connect paths.
- If a node is unreachable during admin sync, queue the sync job and report status in admin UI.
