# Member GoCardless Billing Design

**Date:** 2026-03-11

**Sub-project:** Member-facing GoCardless billing foundation for public checkout, member portal, and owner operations

**Goal:** Replace the current kiosk/POS-only renewal path with a real customer-facing recurring billing system built around per-gym GoCardless accounts, hosted mandate setup, Instant Bank Pay for upfront collections when money is due, and recurring Direct Debit subscriptions that are visible in both the member portal and the gym-owner app.

## Scope

This spec covers:

- per-gym GoCardless account connection using the partner/OAuth model
- customer-facing GoCardless flows for:
  - brand-new public membership purchases
  - member-portal renewals
  - existing-member switching to Direct Debit
  - staff/owner-created memberships that should use GoCardless
- mandate-only setup when a member is already paid up
- Instant Bank Pay plus mandate setup when a balance is due
- recurring subscription creation and reconciliation after mandate setup
- a shared billing orchestration layer reused by public, member, and owner/staff surfaces
- webhook and hosted-callback handling for billing requests, payments, mandates, and subscriptions
- owner/staff GoCardless billing screens showing GoCardless members and next billing dates
- sandbox support for gym testing

## Out Of Scope

This spec does not include:

- Stripe replacement for gym-software platform billing
- member-to-gym messaging
- refunds/disputes operations beyond preserving existing payment refund hooks
- accounting exports or invoices beyond the existing payment ledger
- a mobile app API redesign
- non-GoCardless recurring payment providers

## Approved Product Rules

The following rules are approved:

- Each gym connects its own GoCardless account. Member payments settle directly to that gym.
- Gyms.Software should use the GoCardless partner integration model rather than requiring raw shared platform credentials.
- Existing members can switch to GoCardless.
- If a balance is due when the member switches, they should be offered an Open Banking initial payment flow.
- If no balance is due when the member switches, they should be able to set up a mandate without an immediate payment.
- Brand-new public membership purchases should support GoCardless when the gym enables it as a payment method.
- Member billing actions must appear in the member portal.
- Gym owners and authorized staff need a dedicated GoCardless members view showing billing status and next billing date.
- Gyms must be able to test the integration with GoCardless sandbox accounts.

## External Provider Constraints

The current GoCardless docs materially shape the design:

- Partner integrations are designed around Gyms.Software acting as a partner app and connecting merchant accounts through GoCardless account linking.
- Hosted Billing Requests / Billing Request Flows are the correct entry point for mandate-only setup and for Instant Bank Pay plus mandate setup.
- Recurring collections should be created as GoCardless subscriptions against the resulting mandate.

Primary references:

- Partner introduction: https://developer.gocardless.com/partners/introduction/
- Billing Requests overview: https://developer.gocardless.com/billing-requests/overview
- Setting up a Direct Debit mandate: https://developer.gocardless.com/billing-requests/setting-up-a-dd-mandate/
- Taking an instant first payment with Direct Debit mandate creation: https://developer.gocardless.com/billing-requests/taking-an-instant-first-payment-with-direct-debit-mandate-creation/
- Subscriptions API: https://developer.gocardless.com/api-reference/#subscriptions-create-a-subscription

## Current Codebase Baseline

The repo already contains partial recurring-billing groundwork, but it is not production-ready for customer-facing payments:

- `app/Services/GoCardlessService.php`
  - uses an older redirect-flow-oriented model
  - expects a GoCardless SDK that is not currently installed in `composer.json`
  - mixes gym-level settings, member state, and payment operations into one service
- `app/Services/MembershipService.php`
  - can create `mandate_setup_url` values for direct-debit memberships
  - still treats member setup as a back-office flow and does not power a public/member hosted checkout
- `app/Http/Controllers/MembershipController.php`
  - renewal currently redirects to kiosk POS
- `app/Services/PaymentService.php`
  - can create GoCardless-backed payment rows, but assumes mandate state already exists
- `app/Jobs/ProcessBilling.php`
  - creates pending recurring payment records and attempts GoCardless collection, but does not own the full customer-facing lifecycle
- `app/Http/Controllers/Webhooks/GoCardlessWebhookController.php`
  - exists, but contains mismatched field assumptions and does not yet reconcile the full hosted-flow lifecycle

There is also a schema consistency issue:

- newer code uses normalized provider fields such as `provider_payment_id` and `provider_mandate_id`
- older code and migrations still reference `gocardless_*` columns directly
- some services reference GoCardless identifiers on `User`, but the current `users` model/migrations do not define a clean, authoritative billing state there

This phase should fix the billing model rather than layering more UI on top of the current inconsistencies.

## Architecture

### Shared Billing Core

The right boundary is a shared GoCardless billing core that every surface calls into.

That core should own:

- gym account connection state
- member billing profile state
- hosted billing intent creation
- mandate-only vs payment-plus-mandate decisioning
- subscription creation/update/cancellation
- callback/webhook reconciliation
- payment ledger updates

Public website checkout, member-portal billing actions, and staff/owner billing actions must all use the same orchestration layer. This avoids three separate payment implementations and keeps billing state consistent.

### Surface-Specific Adapters

The UI surfaces should remain thin:

- public website checkout pages start a billing intent and redirect the member into the hosted GoCardless flow
- member portal billing pages show current billing state and allow renew/switch actions
- owner/staff pages manage gym-level connection state and inspect member billing state

Those surfaces should never talk to GoCardless directly. They should call the shared billing application layer.

## Data Model

### Gym Payment Connection

Introduce a dedicated per-gym payment-connection record for merchant connectivity.

Recommended responsibilities:

- provider identifier (`gocardless`)
- gym ownership
- environment (`sandbox` or `live`)
- partner OAuth connection metadata
- external organisation / creditor ids
- connection status
- last verified / synced timestamps
- encrypted tokens or token handles required for API access

This becomes the source of truth for whether a gym can offer GoCardless.

### Member Billing Profile

Introduce a dedicated member billing profile rather than scattering payment state across `users`, `memberships`, and `payments`.

Recommended responsibilities:

- gym id
- user id
- active payment provider and payment mode
- GoCardless customer id
- mandate id and mandate status
- subscription id and subscription status
- next billing date
- last successful payment date
- last failed payment date / failure summary
- action-needed flags such as cancelled mandate or failed collection

Memberships may still cache mandate/subscription ids for convenience, but the member billing profile should be the authoritative recurring-billing state.

### Billing Intent

Introduce a local hosted-flow record for every customer-facing GoCardless entry flow.

Recommended responsibilities:

- gym id, user id, membership id, plan id
- flow type:
  - `mandate_only`
  - `initial_payment_and_mandate`
  - `renewal_payment_and_mandate`
  - `new_member_purchase`
- amount due
- local state (`pending`, `redirected`, `completed`, `failed`, `expired`, `cancelled`)
- GoCardless billing request id
- GoCardless billing request flow id
- correlation metadata for callback and webhook reconciliation
- host/canonical-domain context for safe return URLs
- expiry timestamp

This gives the app a stable local object to reason about while the member is away in a hosted provider flow.

### Payments Ledger

Continue using `payments` as the accounting ledger, but normalize new code on the provider-agnostic columns:

- `payment_provider`
- `provider_payment_id`
- `provider_customer_id`
- `provider_mandate_id`

Older `gocardless_*` payment fields should not be the primary interface for new code paths.

## Billing Decision Rules

The orchestration layer should decide the flow from local business state:

### Existing Member Switching To GoCardless

- if the member is paid up and no balance is due:
  - start a mandate-only Billing Request Flow
  - do not charge immediately
  - update billing profile on success
  - if the membership is recurring, create or attach the subscription after mandate completion
- if the member owes money for the current or next renewal period:
  - start an Instant Bank Pay plus mandate Billing Request Flow
  - only mark the renewal successful after the initial payment succeeds
  - create the recurring subscription after the mandate is live

### Member Renewal In Portal

- if a recurring Direct Debit subscription already exists and is healthy, the page should show status rather than trying to re-purchase
- if a balance is due and the member does not have a healthy mandate/subscription, start the hosted payment-plus-mandate flow
- successful completion should record the payment, extend or reactivate the membership, and set up recurring billing

### Brand-New Public Membership Purchase

- when the gym has GoCardless enabled and the member chooses it:
  - create a hosted payment-plus-mandate intent
  - only activate or create the membership after the initial payment succeeds
  - create the subscription if the plan is recurring

### Staff/Owner Membership Creation

- staff should be able to start the same hosted flow from the gym-side app
- the resulting membership and billing state should be created through the same orchestration layer as public checkout

## Route And Surface Design

### Gym Owner / Staff

Add gym-side billing operations under the `/gym/*` surface:

- gym GoCardless connect / disconnect / reconnect
- GoCardless members listing
- per-member GoCardless billing detail/actions

The GoCardless members view should show:

- member name
- membership plan
- payment method
- mandate status
- subscription status
- last successful payment
- next billing date
- action-needed state such as failed collection, cancelled mandate, or incomplete setup

### Member Portal

Extend `/member/billing` into a live billing surface:

- current billing method
- mandate/subscription state
- next billing date
- recent GoCardless payments
- switch-to-GoCardless action
- renew action when a balance is due

Hosted-return endpoints should preserve tenant/custom-domain canonical behavior.

### Public Website

The public website should support GoCardless on membership checkout pages when enabled by the gym:

- plan checkout
- hosted redirect start
- hosted return/callback
- post-success activation/confirmation

## Callback And Webhook Responsibilities

### Hosted Callback

The hosted callback is responsible for:

- locating the local billing intent
- confirming the Billing Request Flow completion
- short-circuiting obvious cancelled/expired states
- handing reconciliation off to the billing core
- redirecting the user back to the correct canonical host and surface

### Webhooks

GoCardless webhooks should be the durable source for:

- payment confirmation / failure
- mandate activation / cancellation / failure
- subscription creation / update / cancellation

Webhook handling should update:

- billing intents
- member billing profiles
- payments ledger rows
- memberships when billing state changes should affect access

## Membership State Effects

Successful billing events should:

- activate a pending new membership
- renew or reactivate an existing membership
- record `last_payment_date`
- refresh `next_billing_date`
- keep the member portal and owner views in sync

Failed or cancelled billing events should:

- mark the payment failure locally
- surface action-needed state in the owner/staff GoCardless members view
- surface a clear billing problem in the member portal
- stop pretending the membership has a healthy recurring setup

This phase should not silently leave memberships in an inconsistent “active but uncollectable” state.

## UI Direction

### Member Experience

The member-facing flow should feel like a first-class checkout, not a staff handoff:

- clear branded confirmation before redirecting to GoCardless
- clear success/failure return states
- understandable language around Direct Debit setup, first payment, and next billing date
- no kiosk/POS language in the member portal

### Owner / Staff Experience

The gym-side GoCardless screens should feel operational rather than marketing-oriented:

- clear connection health
- clear billing-status badges
- clear action-needed lists
- easy filtering for setup incomplete, mandate cancelled, and failed-payment members

## Security And Data Handling

- store provider secrets/tokens encrypted at rest
- scope provider actions through the gym’s own connected account
- validate every callback and webhook against a local billing intent or known provider object
- preserve idempotency on billing-intent completion and webhook handling
- never trust hosted-return query parameters without local correlation checks
- keep sandbox/live environments isolated per gym connection

## Testing Boundary

This phase should be considered complete only when the following are covered:

- gym owner can connect a sandbox GoCardless account
- paid-up existing member can switch to mandate-only Direct Debit setup
- overdue or unpaid existing member can complete payment-plus-mandate setup
- brand-new public membership purchase activates only after successful payment completion
- recurring subscription creation stores the right next billing date
- mandate cancellation or failed collection updates both owner and member surfaces correctly
- owner/staff GoCardless members view shows correct next billing dates and action-needed flags
- canonical custom-domain behavior is preserved for hosted callbacks and member billing routes

## Follow-On Work

This billing foundation should make the next phases straightforward:

- member self-service cancellation / payment-method replacement
- richer owner-side retry/resend tooling
- invoices/receipts if needed
- member billing notifications
- later support for additional customer-facing payment providers
