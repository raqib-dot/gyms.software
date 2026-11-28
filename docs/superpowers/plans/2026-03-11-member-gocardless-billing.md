# Member GoCardless Billing Implementation Plan

> **For agentic workers:** REQUIRED: Use superpowers:subagent-driven-development (if subagents available) or superpowers:executing-plans to implement this plan. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build a production-ready member-facing GoCardless billing system so gyms can connect their own GoCardless accounts, sell new memberships online, let existing members switch to Direct Debit or renew through the member portal, and let gym staff monitor GoCardless billing state.

**Architecture:** Introduce a shared billing core built around three local records: `GymPaymentConnection`, `MemberBillingProfile`, and `BillingIntent`. All GoCardless flows should pass through one orchestration layer that uses hosted Billing Requests / Billing Request Flows for mandate-only and Instant Bank Pay plus mandate setup, then creates recurring subscriptions against the resulting mandate. Public checkout, member portal, and owner/staff pages become thin adapters over that billing core.

**Tech Stack:** Laravel 12, Blade, PHPUnit, existing tenant/custom-domain routing, official GoCardless Pro PHP SDK (`gocardless/gocardless-pro`), existing `Membership`, `Payment`, `MembershipPlan`, `User`, and tenant website/member-portal surfaces

---

## Scope Check

This plan stays inside one coherent subsystem: member billing and recurring payments with GoCardless. It intentionally does not include member messaging or broader billing-provider abstractions beyond what this GoCardless rollout requires.

## File Structure

### Create

- `database/migrations/2026_03_11_170000_create_gym_payment_connections_table.php`
  Stores per-gym GoCardless account connectivity and partner/OAuth metadata.

- `database/migrations/2026_03_11_171000_create_member_billing_profiles_table.php`
  Stores member recurring-billing state independently of memberships and payments.

- `database/migrations/2026_03_11_172000_create_billing_intents_table.php`
  Stores hosted flow state for mandate-only and payment-plus-mandate journeys.

- `app/Models/GymPaymentConnection.php`
- `app/Models/MemberBillingProfile.php`
- `app/Models/BillingIntent.php`
  Billing domain models.

- `app/Services/GoCardlessClientFactory.php`
  Creates the correct GoCardless client for a gym connection.

- `app/Services/GoCardlessPartnerService.php`
  Owns gym account linking, connection verification, and disconnect/reconnect flows.

- `app/Services/GoCardlessBillingService.php`
  Owns billing-intent creation, mandate-only vs payment-plus-mandate decisions, callback completion, and subscription creation.

- `app/Services/GoCardlessWebhookService.php`
  Reconciles payment, mandate, and subscription events into local billing records.

- `app/Http/Controllers/Settings/GoCardlessConnectionController.php`
  Owner/staff connection UI entry points.

- `app/Http/Controllers/MemberPortal/MemberBillingController.php`
  Member portal billing surface and switch/renew entry points.

- `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
  Public hosted checkout entry/callback for GoCardless membership purchases.

- `app/Http/Controllers/Gym/GoCardlessMembersController.php`
  Owner/staff GoCardless members listing and member detail page.

- `app/Http/Requests/Settings/ConnectGoCardlessRequest.php`
- `app/Http/Requests/MemberPortal/StartBillingIntentRequest.php`
- `app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php`
  Focused validation objects.

- `resources/views/settings/integrations/gocardless-connect.blade.php`
  Gym GoCardless connection card or dedicated section.

- `resources/views/member-portal/billing-setup.blade.php`
- `resources/views/member-portal/billing-return.blade.php`
  Member billing setup and return states.

- `resources/views/tenant/templates/membership-checkout.blade.php`
- `resources/views/tenant/templates/membership-checkout-return.blade.php`
  Public GoCardless-enabled membership purchase flow.

- `resources/views/gym/payments/gocardless-members/index.blade.php`
- `resources/views/gym/payments/gocardless-members/show.blade.php`
  Owner/staff GoCardless billing operations UI.

- `tests/Feature/Settings/GoCardlessConnectionTest.php`
- `tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php`
- `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- `tests/Feature/Gym/GoCardlessMembersConsoleTest.php`
- `tests/Feature/Webhooks/GoCardlessBillingWebhookTest.php`
- `tests/Unit/GoCardlessBillingServiceTest.php`
- `tests/Unit/GoCardlessWebhookServiceTest.php`
  Coverage for connection, hosted flows, recurring billing, and owner operations.

### Modify

- `composer.json`
  Add the official GoCardless Pro PHP SDK.

- `config/services.php`
  Add partner-app-level config needed for GoCardless partner/OAuth flows and webhook parsing defaults.

- `routes/web.php`
  Add `/gym/*`, `/member/*`, and public hosted-flow routes.

- `routes/api.php`
  Add or adjust webhook routes only if the current path should stay API-mounted.

- `app/Http/Controllers/Webhooks/GoCardlessWebhookController.php`
  Replace the mismatched current handler with the normalized billing webhook service.

- `app/Http/Controllers/SettingsController.php`
  Remove raw per-gym token editing from the main settings flow or demote it behind the new connection layer.

- `app/Services/GoCardlessService.php`
  Either narrow it to low-level client wrappers or retire it in favor of the new billing services.

- `app/Services/MembershipService.php`
  Route new-member and renewal logic into the shared GoCardless billing core instead of legacy mandate URL behavior.

- `app/Services/PaymentService.php`
  Normalize GoCardless payment creation against the billing profile / provider fields instead of direct legacy assumptions.

- `app/Http/Controllers/MembershipController.php`
  Replace kiosk/POS-only renewal redirects for GoCardless-capable flows.

- `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
  Add live billing setup state and next billing date to `/member/billing`.

- `resources/views/member-portal/billing.blade.php`
  Turn the read-only billing page into a live Direct Debit state page.

- `resources/views/settings/integrations.blade.php`
  Link into the new gym GoCardless connection flow or new connection card.

- `resources/views/settings/index.blade.php`
  Add discoverability for gym billing/GoCardless operations if needed.

- `app/Jobs/ProcessBilling.php`
  Make recurring billing read from billing profiles/subscriptions rather than partial legacy state.

- `app/Jobs/RetryFailedPayment.php`
  Align failed-payment retries with the new billing profile state and GoCardless service contract.

### Notes

- Prefer the official GoCardless hosted flow and webhook helpers over hand-rolled signature parsing where possible.
- New code should standardize on `provider_payment_id`, `provider_customer_id`, and `provider_mandate_id`.
- Do not expand the existing member portal beyond billing in this phase.

## Chunk 1: Billing Domain Foundation

### Task 1: Install the GoCardless SDK and add the billing domain schema

**Files:**
- Modify: `composer.json`
- Create: `database/migrations/2026_03_11_170000_create_gym_payment_connections_table.php`
- Create: `database/migrations/2026_03_11_171000_create_member_billing_profiles_table.php`
- Create: `database/migrations/2026_03_11_172000_create_billing_intents_table.php`
- Create: `app/Models/GymPaymentConnection.php`
- Create: `app/Models/MemberBillingProfile.php`
- Create: `app/Models/BillingIntent.php`
- Test: `tests/Unit/GoCardlessBillingServiceTest.php`

- [ ] **Step 1: Write the failing model/schema tests**

```php
public function test_billing_intent_tracks_flow_type_and_provider_ids(): void
{
    $intent = BillingIntent::factory()->create([
        'flow_type' => 'mandate_only',
        'provider' => 'gocardless',
        'status' => 'pending',
    ]);

    $this->assertSame('mandate_only', $intent->flow_type);
    $this->assertSame('gocardless', $intent->provider);
}
```

Also add tests that prove:
- a gym can have one active GoCardless connection
- a member billing profile stores mandate/subscription state separately from memberships
- billing intents can target a user, membership, and plan at once

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\GoCardlessBillingServiceTest.php`

Expected: FAIL because the domain tables and models do not yet exist.

- [ ] **Step 3: Add the SDK and create the schema/models**

```bash
composer require gocardless/gocardless-pro
```

Schema checklist:
- `gym_payment_connections`
  - `gym_id`, `provider`, `environment`, `status`
  - partner account ids / creditor ids
  - encrypted access token or refreshable token payload
  - `connected_at`, `last_verified_at`, `last_sync_at`
- `member_billing_profiles`
  - `gym_id`, `user_id`, `provider`, `payment_mode`
  - `provider_customer_id`, `provider_mandate_id`, `provider_subscription_id`
  - mandate/subscription status and next billing date
  - `action_required`, `action_reason`, `last_successful_payment_at`
- `billing_intents`
  - `gym_id`, `user_id`, `membership_id`, `membership_plan_id`
  - `provider`, `flow_type`, `status`, `amount`, `currency`
  - `provider_billing_request_id`, `provider_flow_id`
  - `return_host`, `expires_at`, `metadata`

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\GoCardlessBillingServiceTest.php`

Expected: PASS with the domain tables and models in place.

- [ ] **Step 5: Commit**

```bash
git add composer.json composer.lock database/migrations/2026_03_11_170000_create_gym_payment_connections_table.php database/migrations/2026_03_11_171000_create_member_billing_profiles_table.php database/migrations/2026_03_11_172000_create_billing_intents_table.php app/Models/GymPaymentConnection.php app/Models/MemberBillingProfile.php app/Models/BillingIntent.php tests/Unit/GoCardlessBillingServiceTest.php
git commit -m "feat: add member GoCardless billing domain models"
```

### Task 2: Build the GoCardless client and partner connection layer

**Files:**
- Create: `app/Services/GoCardlessClientFactory.php`
- Create: `app/Services/GoCardlessPartnerService.php`
- Create: `app/Http/Controllers/Settings/GoCardlessConnectionController.php`
- Create: `app/Http/Requests/Settings/ConnectGoCardlessRequest.php`
- Create: `tests/Feature/Settings/GoCardlessConnectionTest.php`
- Modify: `config/services.php`
- Modify: `routes/web.php`
- Modify: `resources/views/settings/integrations.blade.php`
- Modify: `resources/views/settings/index.blade.php`

- [ ] **Step 1: Write the failing connection tests**

```php
public function test_gym_owner_can_start_gocardless_connect_flow(): void
{
    $response = $this->actingAs($owner)
        ->post(route('settings.integrations.gocardless.connect.start'));

    $response->assertRedirect('https://connect.gocardless.com/...');
}
```

Also add:
- callback persists a connected `GymPaymentConnection`
- staff without permission cannot connect/disconnect
- sandbox/live state is preserved on the gym connection

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\GoCardlessConnectionTest.php`

Expected: FAIL because the connect flow, connection model usage, and routes do not exist.

- [ ] **Step 3: Implement partner connection services and UI entry points**

Implementation checklist:
- add partner-app config keys to `config/services.php`
- centralize GoCardless client creation in `GoCardlessClientFactory`
- build `GoCardlessPartnerService` methods for:
  - start connect flow
  - handle callback
  - verify connection
  - disconnect / reconnect
- add owner/staff routes under `/gym/settings` or existing settings paths
- replace raw token editing as the primary UI with a connect/disconnect status card

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Settings\\GoCardlessConnectionTest.php`

Expected: PASS for connect start, callback persistence, permission checks, and sandbox support.

- [ ] **Step 5: Commit**

```bash
git add config/services.php app/Services/GoCardlessClientFactory.php app/Services/GoCardlessPartnerService.php app/Http/Controllers/Settings/GoCardlessConnectionController.php app/Http/Requests/Settings/ConnectGoCardlessRequest.php routes/web.php resources/views/settings/integrations.blade.php resources/views/settings/index.blade.php tests/Feature/Settings/GoCardlessConnectionTest.php
git commit -m "feat: add gym GoCardless connection flow"
```

## Chunk 2: Shared Billing Core And Reconciliation

### Task 3: Build the shared GoCardless billing orchestrator

**Files:**
- Create: `app/Services/GoCardlessBillingService.php`
- Modify: `app/Models/BillingIntent.php`
- Modify: `app/Models/MemberBillingProfile.php`
- Create: `tests/Unit/GoCardlessBillingServiceTest.php`

- [ ] **Step 1: Write the failing orchestrator tests**

```php
public function test_paid_up_member_starts_mandate_only_intent(): void
{
    $intent = app(GoCardlessBillingService::class)->startMemberSwitchToDirectDebit($membership);

    $this->assertSame('mandate_only', $intent->flow_type);
}

public function test_overdue_member_starts_payment_plus_mandate_intent(): void
{
    $intent = app(GoCardlessBillingService::class)->startMemberRenewal($membership);

    $this->assertSame('renewal_payment_and_mandate', $intent->flow_type);
}
```

Also add:
- new public membership purchase starts `new_member_purchase`
- recurring plan completion creates a subscription request after mandate success
- non-recurring plan does not create a subscription

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\GoCardlessBillingServiceTest.php`

Expected: FAIL because the orchestrator does not yet exist.

- [ ] **Step 3: Implement the orchestrator**

Implementation checklist:
- choose flow type from local membership/payment state
- create local `BillingIntent`
- create GoCardless Billing Request / Billing Request Flow through the client factory
- persist provider ids and return host
- on completion:
  - update/create `MemberBillingProfile`
  - record the initial `Payment` row when money was collected
  - create a GoCardless subscription when the plan is recurring
  - activate or renew the membership only after successful completion

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Unit\\GoCardlessBillingServiceTest.php`

Expected: PASS for mandate-only, payment-plus-mandate, and subscription-creation rules.

- [ ] **Step 5: Commit**

```bash
git add app/Services/GoCardlessBillingService.php app/Models/BillingIntent.php app/Models/MemberBillingProfile.php tests/Unit/GoCardlessBillingServiceTest.php
git commit -m "feat: add GoCardless billing orchestrator"
```

### Task 4: Replace the current webhook/callback mismatch with normalized reconciliation

**Files:**
- Create: `app/Services/GoCardlessWebhookService.php`
- Create: `tests/Feature/Webhooks/GoCardlessBillingWebhookTest.php`
- Create: `tests/Unit/GoCardlessWebhookServiceTest.php`
- Modify: `app/Http/Controllers/Webhooks/GoCardlessWebhookController.php`
- Modify: `routes/api.php`
- Modify: `routes/web.php`

- [ ] **Step 1: Write the failing callback and webhook tests**

```php
public function test_completed_billing_request_flow_updates_intent_and_membership(): void
{
    $response = $this->get(route('billing.gocardless.return', ['intent' => $intent->uuid]));

    $response->assertRedirect(route('member.billing'));
    $this->assertSame('completed', $intent->fresh()->status);
}
```

Also add webhook tests for:
- payment confirmed marks the payment as succeeded
- mandate cancelled marks the billing profile as action-required
- subscription cancelled removes healthy recurring status
- duplicate events are ignored idempotently

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Webhooks\\GoCardlessBillingWebhookTest.php tests\\Unit\\GoCardlessWebhookServiceTest.php`

Expected: FAIL because the current callback and webhook path do not reconcile the new billing domain.

- [ ] **Step 3: Implement the callback and webhook reconciliation**

Implementation checklist:
- use the official webhook parsing/signature verification path if supported by the SDK
- route hosted return into `GoCardlessBillingService::completeIntent(...)`
- route webhook events into `GoCardlessWebhookService`
- update `BillingIntent`, `MemberBillingProfile`, `Payment`, and `Membership` in one consistent place
- preserve dedupe on webhook events

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Webhooks\\GoCardlessBillingWebhookTest.php tests\\Unit\\GoCardlessWebhookServiceTest.php`

Expected: PASS for callback completion, payment/mandate/subscription updates, and duplicate event handling.

- [ ] **Step 5: Commit**

```bash
git add app/Services/GoCardlessWebhookService.php app/Http/Controllers/Webhooks/GoCardlessWebhookController.php routes/api.php routes/web.php tests/Feature/Webhooks/GoCardlessBillingWebhookTest.php tests/Unit/GoCardlessWebhookServiceTest.php
git commit -m "feat: add GoCardless billing reconciliation"
```

## Chunk 3: Member Portal And Public Checkout

### Task 5: Turn `/member/billing` into a live GoCardless billing surface

**Files:**
- Create: `app/Http/Controllers/MemberPortal/MemberBillingController.php`
- Create: `app/Http/Requests/MemberPortal/StartBillingIntentRequest.php`
- Create: `resources/views/member-portal/billing-setup.blade.php`
- Create: `resources/views/member-portal/billing-return.blade.php`
- Create: `tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php`
- Modify: `routes/web.php`
- Modify: `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
- Modify: `resources/views/member-portal/billing.blade.php`

- [ ] **Step 1: Write the failing member billing tests**

```php
public function test_paid_up_member_can_start_mandate_only_switch_flow(): void
{
    $response = $this->actingAs($member)
        ->post(route('member.billing.setup.start'));

    $response->assertRedirect('https://pay.gocardless.com/flow/...');
}
```

Also add:
- overdue member starts payment-plus-mandate flow
- `/member/billing` shows next billing date from the billing profile
- members on manual billing see a switch-to-GoCardless call to action
- canonical custom-domain behavior is preserved on return routes

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortal\\MemberGoCardlessBillingTest.php`

Expected: FAIL because the member portal billing page is read-only today.

- [ ] **Step 3: Implement the member portal billing controller and views**

Implementation checklist:
- add `/member/billing/setup`
- add POST action to start the correct billing intent
- add hosted return page that reuses the billing core
- enrich the member portal view model with:
  - current payment method
  - mandate status
  - subscription status
  - next billing date
  - action-needed messaging

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\MemberPortal\\MemberGoCardlessBillingTest.php tests\\Feature\\MemberPortalHistoryPagesTest.php`

Expected: PASS for live GoCardless actions and no regression to existing member billing history rendering.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/MemberPortal/MemberBillingController.php app/Http/Requests/MemberPortal/StartBillingIntentRequest.php app/Support/MemberPortal/MemberPortalViewModelBuilder.php resources/views/member-portal/billing.blade.php resources/views/member-portal/billing-setup.blade.php resources/views/member-portal/billing-return.blade.php routes/web.php tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php
git commit -m "feat: add member portal GoCardless billing flows"
```

### Task 6: Add public website GoCardless membership checkout

**Files:**
- Create: `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
- Create: `app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php`
- Create: `resources/views/tenant/templates/membership-checkout.blade.php`
- Create: `resources/views/tenant/templates/membership-checkout-return.blade.php`
- Create: `tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php`
- Modify: `routes/web.php`
- Modify: tenant template views and template view-model data as needed
- Modify: `app/Services/MembershipService.php`

- [ ] **Step 1: Write the failing public checkout tests**

```php
public function test_public_checkout_can_start_gocardless_when_enabled(): void
{
    $response = $this->post('https://flexfitness.example/memberships/checkout', [
        'plan_id' => $plan->id,
        'payment_method' => 'direct_debit',
        'email' => 'member@example.com',
    ]);

    $response->assertRedirect('https://pay.gocardless.com/flow/...');
}
```

Also add:
- gyms without GoCardless enabled do not show the method
- membership is only activated after successful return/webhook reconciliation
- non-recurring plans do not create subscriptions

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsite\\PublicMembershipGoCardlessCheckoutTest.php`

Expected: FAIL because the public site does not yet have a GoCardless checkout path.

- [ ] **Step 3: Implement public GoCardless checkout**

Implementation checklist:
- expose GoCardless as a public payment option only when the gym connection is healthy and the method is enabled
- create or locate the member record as part of the public purchase journey
- route the public checkout through the shared billing core
- create/activate the membership only after successful hosted completion
- preserve tenant/custom-domain canonical returns

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\TenantWebsite\\PublicMembershipGoCardlessCheckoutTest.php tests\\Feature\\TenantWebsiteTemplateRenderingTest.php`

Expected: PASS for GoCardless-enabled public checkout and no regression to the tenant website pages.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php app/Http/Requests/TenantWebsite/StartWebsiteMembershipCheckoutRequest.php resources/views/tenant/templates/membership-checkout.blade.php resources/views/tenant/templates/membership-checkout-return.blade.php routes/web.php app/Services/MembershipService.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php
git commit -m "feat: add public GoCardless membership checkout"
```

## Chunk 4: Gym Operations And Billing Jobs

### Task 7: Add the owner/staff GoCardless members console

**Files:**
- Create: `app/Http/Controllers/Gym/GoCardlessMembersController.php`
- Create: `resources/views/gym/payments/gocardless-members/index.blade.php`
- Create: `resources/views/gym/payments/gocardless-members/show.blade.php`
- Create: `tests/Feature/Gym/GoCardlessMembersConsoleTest.php`
- Modify: `routes/web.php`
- Modify: relevant settings or payments navigation views

- [ ] **Step 1: Write the failing console tests**

```php
public function test_owner_can_view_gocardless_members_with_next_billing_dates(): void
{
    $response = $this->actingAs($owner)
        ->get(route('gym.payments.gocardless-members.index'));

    $response->assertOk()
        ->assertSee('Next billing')
        ->assertSee('Flex Monthly');
}
```

Also add:
- authorized staff can view the console
- unauthorized staff cannot
- filters for action-needed and mandate-cancelled state

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Gym\\GoCardlessMembersConsoleTest.php`

Expected: FAIL because the console routes, controller, and views do not exist.

- [ ] **Step 3: Implement the console**

Implementation checklist:
- add a filterable list query over `MemberBillingProfile`
- show next billing date, last payment date, mandate/subscription status, and action-needed flags
- add member detail page with membership and payment timeline context
- add navigation from settings/payments to the new console

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\Gym\\GoCardlessMembersConsoleTest.php`

Expected: PASS for owner/staff access and operational billing visibility.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/Gym/GoCardlessMembersController.php resources/views/gym/payments/gocardless-members/index.blade.php resources/views/gym/payments/gocardless-members/show.blade.php routes/web.php tests/Feature/Gym/GoCardlessMembersConsoleTest.php
git commit -m "feat: add GoCardless members console"
```

### Task 8: Align recurring billing jobs and legacy payment paths with the new billing core

**Files:**
- Modify: `app/Jobs/ProcessBilling.php`
- Modify: `app/Jobs/RetryFailedPayment.php`
- Modify: `app/Services/PaymentService.php`
- Modify: `app/Http/Controllers/MembershipController.php`
- Modify: `app/Services/MembershipService.php`
- Modify: `tests/Feature/BillingJobsTest.php`
- Modify: `tests/Feature/KioskCheckInRenewalPaymentFlowTest.php`
- Modify: any targeted membership-renewal tests affected by the new behavior

- [ ] **Step 1: Write or update the failing regression tests**

```php
public function test_process_billing_uses_member_billing_profile_subscription_state(): void
{
    $this->artisan('schedule:run');

    $this->assertDatabaseHas('payments', [
        'membership_id' => $membership->id,
        'payment_provider' => 'gocardless',
    ]);
}
```

Also add/update:
- GoCardless renewals no longer redirect to kiosk POS when customer-facing billing is available
- failed payments mark the billing profile action-required state
- legacy kiosk/card flows continue to work for non-GoCardless payment methods

- [ ] **Step 2: Run the targeted tests to verify they fail**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\BillingJobsTest.php tests\\Feature\\KioskCheckInRenewalPaymentFlowTest.php`

Expected: FAIL because the jobs and legacy renewal controller still point at partial or kiosk-only logic.

- [ ] **Step 3: Align the jobs and legacy paths**

Implementation checklist:
- make `ProcessBilling` read healthy recurring state from `MemberBillingProfile`
- make `RetryFailedPayment` operate on the normalized provider ids and billing status
- make `MembershipController::renew()` start GoCardless customer-facing billing when available instead of always sending the member to POS
- keep kiosk/POS renewals for card/cash/manual contexts

- [ ] **Step 4: Run the targeted tests to verify they pass**

Run: `vendor\\bin\\phpunit --no-coverage tests\\Feature\\BillingJobsTest.php tests\\Feature\\KioskCheckInRenewalPaymentFlowTest.php tests\\Feature\\MemberPortal\\MemberGoCardlessBillingTest.php tests\\Feature\\TenantWebsite\\PublicMembershipGoCardlessCheckoutTest.php tests\\Feature\\Gym\\GoCardlessMembersConsoleTest.php`

Expected: PASS for recurring-billing jobs, GoCardless renewals, and no regression to kiosk renewals that should remain.

- [ ] **Step 5: Commit**

```bash
git add app/Jobs/ProcessBilling.php app/Jobs/RetryFailedPayment.php app/Services/PaymentService.php app/Http/Controllers/MembershipController.php app/Services/MembershipService.php tests/Feature/BillingJobsTest.php tests/Feature/KioskCheckInRenewalPaymentFlowTest.php tests/Feature/MemberPortal/MemberGoCardlessBillingTest.php tests/Feature/TenantWebsite/PublicMembershipGoCardlessCheckoutTest.php tests/Feature/Gym/GoCardlessMembersConsoleTest.php
git commit -m "feat: align recurring billing with GoCardless billing core"
```

## Final Verification

- [ ] **Step 1: Run the focused GoCardless/member billing suite**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\Settings\GoCardlessConnectionTest.php tests\Feature\MemberPortal\MemberGoCardlessBillingTest.php tests\Feature\TenantWebsite\PublicMembershipGoCardlessCheckoutTest.php tests\Feature\Gym\GoCardlessMembersConsoleTest.php tests\Feature\Webhooks\GoCardlessBillingWebhookTest.php tests\Feature\BillingJobsTest.php tests\Unit\GoCardlessBillingServiceTest.php tests\Unit\GoCardlessWebhookServiceTest.php
```

Expected: PASS

- [ ] **Step 2: Run the regression routes and portal tests**

Run:

```bash
vendor\bin\phpunit --no-coverage tests\Feature\TenantAuthSurfaceRoutingTest.php tests\Feature\TenantHostRoutingTest.php tests\Feature\MemberPortalAccessTest.php tests\Feature\MemberPortalDashboardTest.php tests\Feature\MemberPortalHistoryPagesTest.php
```

Expected: PASS

- [ ] **Step 3: Verify route registration**

Run:

```bash
php artisan route:list --path=gocardless
php artisan route:list --path=member/billing
php artisan route:list --path=memberships/checkout
```

Expected:
- gym connection routes exist
- member billing routes exist
- public GoCardless checkout routes exist

- [ ] **Step 4: Commit any final cleanup**

```bash
git add .
git commit -m "test: finalize GoCardless member billing coverage"
```
