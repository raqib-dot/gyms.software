# Payment Surface Unification Design

**Date:** 2026-03-12

**Sub-project:** Payment method unification across integrations, kiosk registration, member portal, and public website

**Goal:** Create one coherent payment configuration model for each gym so payment methods are configured once, exposed only on valid surfaces, and rendered with clear member-facing semantics across the owner app, kiosk terminals, member portal, and public website.

## Scope

This spec covers:

- refactoring gym payment settings into a single surface-aware model
- redesigning `/settings/integrations` so payment integrations are the primary, readable configuration surface
- refactoring kiosk registration payment controls to use member-experience language instead of raw provider toggles
- introducing a shared payment availability resolver used by:
  - `/settings/integrations`
  - `/settings/kiosk/links`
  - kiosk registration and renewal APIs
  - public website membership checkout
  - member portal billing surfaces
- adding GoCardless as a kiosk phone-handoff method rather than direct kiosk execution
- preserving customer-present versus remote payment boundaries
- compatibility reads from existing `integrations.*` and kiosk settings while the new model takes over

## Out Of Scope

This spec does not include:

- live Stripe Terminal reader integration
- replacing the current kiosk card execution path with new terminal hardware logic
- a full provider plugin architecture
- accounting/reporting redesign
- member messaging or CRM changes
- gym-software platform billing for charging gym owners

## Approved Product Rules

The following rules are approved:

- `GoCardless` is a remote bank-payment method.
- `GoCardless` is valid for:
  - public website checkout
  - member portal billing
  - kiosk registration phone handoff to the member’s own device
- `GoCardless` should not run as direct payment execution on shared kiosk hardware.
- kiosk registration is a customer-present surface, so card payments there should be modeled separately from remote web checkout.
- in this phase, kiosk card payments can keep their current underlying execution path, but the settings model and UI must stop treating them as the same thing as remote web checkout.
- `PayPal` remains a remote-only method and should not be offered on kiosk registration in this phase.
- `Pay at reception` is a kiosk-only fallback, not a public website or member portal payment method.
- the gym owner should configure providers once, and surfaces should only show methods that make sense in context.
- no member-facing surface should render a payment option that cannot complete.

## Current Codebase Baseline

The current codebase splits payment availability across several unrelated places:

- `app/Http/Controllers/SettingsController.php`
  - `/settings/integrations` stores per-provider toggles under `settings.integrations.*`
  - kiosk registration payment defaults are separately handled through kiosk settings
- `resources/views/settings/integrations.blade.php`
  - payment integrations are mixed with unrelated integrations
  - the UI does not clearly communicate which surfaces each payment method affects
- `resources/views/settings/kiosk-links.blade.php`
  - kiosk registration payment methods are modeled as raw `Stripe` and `PayPal` checkboxes
  - `GoCardless` is absent
- `app/Http/Controllers/KioskController.php`
  - kiosk registration provider availability only understands `stripe` and `paypal`
  - renewal flow creation also only understands `stripe` and `paypal` at the kiosk layer
- `app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php`
  - public website checkout currently only knows about GoCardless
- `app/Support/MemberPortal/MemberPortalViewModelBuilder.php`
  - member portal billing currently centers on GoCardless setup/switch state

This produces several mismatches:

- the integrations page is not the source of truth for all member-facing payment choices
- kiosk registration shows provider choices that are really about underlying implementation rather than member experience
- GoCardless is available remotely but is invisible at the kiosk configuration layer
- `PayPal` is treated as a kiosk payment option even though it is a remote checkout style

## Architecture

### Single Payment Configuration Model

The new source of truth should live in `gym.settings.payments`.

Recommended shape:

- `providers.gocardless.enabled`
- `providers.stripe.enabled`
- `providers.paypal.enabled`
- `surfaces.public_website.methods`
- `surfaces.member_portal.methods`
- `surfaces.kiosk_registration.methods`
- `surfaces.kiosk_registration.pay_at_reception`
- `surfaces.kiosk_registration.phone_handoff.gocardless`
- `surfaces.pos.methods`

The important boundary is that this model describes product behavior, not provider plumbing. A gym owner is saying:

- which providers are globally available for this gym
- which surfaces may expose them
- whether a surface uses direct execution, customer-present payment, or phone handoff

### Shared Availability Resolver

Introduce a shared application service, for example `PaymentMethodAvailabilityService`, that answers:

- which providers are globally enabled for this gym
- which methods are valid on a requested surface
- why a method is unavailable
- what interaction mode it uses:
  - `remote`
  - `customer_present`
  - `handoff`

This service becomes the only place that knows the cross-surface rules. Controllers and Blade views should not re-implement those decisions ad hoc.

### Compatibility Layer

The codebase already stores provider flags in existing locations:

- `settings.integrations.stripe.*`
- `settings.integrations.paypal.*`
- GoCardless connection in `gym_payment_connections`
- kiosk registration methods in link settings / legacy kiosk settings

This phase should not break existing gyms. The resolver should:

- read the new `settings.payments.*` model first
- fall back to existing settings where the new model is not present
- write back normalized values when owner settings are saved

This lets the refactor land incrementally without forcing a one-shot migration of every tenant record.

## Surface Rules

### Public Website

The public website is a remote checkout surface.

Valid methods:

- `GoCardless` in this phase
- future remote web methods may be added later

Invalid methods:

- `Pay at reception`
- customer-present terminal flows

### Member Portal

The member portal is also a remote billing surface.

Valid methods:

- `GoCardless` in this phase
- future remote self-service methods if implemented later

Invalid methods:

- kiosk-specific or customer-present methods

### Kiosk Registration

The kiosk is a customer-present entry point, but not the right place to execute remote bank mandates directly.

Valid options in this phase:

- `Card payment`
  - modeled as a customer-present card path
  - execution can temporarily keep current logic
- `GoCardless phone handoff`
  - the member starts on the kiosk and completes GoCardless on their own device
- `Pay at reception`

Invalid options in this phase:

- direct GoCardless execution on shared kiosk hardware
- PayPal as a kiosk registration option

### POS / Staff Checkout

This remains the customer-present staff-operated surface.

The model should already distinguish it from remote web/member surfaces so future Stripe Terminal work can slot in without another settings redesign.

## UI Design

### `/settings/integrations`

This page should become the primary provider-configuration surface.

Recommended layout:

- summary strip:
  - `Member Payments`
  - `Customer-Present`
  - `Identity`
  - `Banking`
- payment section with compact provider cards:
  - `GoCardless`
  - `Stripe`
  - `PayPal`
- secondary integrations section:
  - biometric
  - Tide
  - placeholders/coming-soon moved out of the primary payment area

Each payment card should show:

- current status
- health/configuration issues
- where the method can be used
- how the member will experience it

Examples:

- `GoCardless`
  - remote billing for website, member portal, and kiosk phone handoff
- `Stripe`
  - card payments for kiosk/customer-present and future web/self-service card paths
- `PayPal`
  - remote checkout only

### `/settings/kiosk/links`

The registration payment block should stop exposing raw provider internals.

Instead it should present:

- `Card payment available`
- `Send GoCardless payment setup to member phone`
- `Allow pay at reception`

Each option should include disabled-state reasoning and deep links back to `/settings/integrations` when the underlying provider is not ready.

This keeps the mental model clean:

- integrations page answers “what providers do I have and where can they be used?”
- kiosk page answers “what should the member be allowed to do at this terminal?”

## Member Flow Design

### GoCardless Phone Handoff From Kiosk

The kiosk should offer a clear handoff action when:

- GoCardless is connected
- the gym has enabled GoCardless for kiosk registration handoff
- the selected plan supports that flow

Recommended behavior:

- kiosk collects the member registration details and selected plan
- kiosk creates a GoCardless billing intent / handoff token
- member is shown a QR code and short link to continue on their own device
- completion happens through the same hosted GoCardless flow used by remote surfaces
- local registration/membership state is only finalized once the hosted flow completes successfully

This uses one remote billing core while keeping the kiosk itself customer-present and low-risk.

### Card Payments At Kiosk

In this phase the execution path may remain as-is, but the UI and availability rules should model it as:

- a customer-present card method
- distinct from remote web checkout

That creates the right seam for live Stripe Terminal work later.

## Error Handling

The shared resolver should always be able to explain why a method is not available.

Example reasons:

- provider disabled in integrations
- provider not fully configured
- provider invalid for this surface
- kiosk handoff disabled for this terminal
- remote surface does not support customer-present methods

Views should consume those reasons instead of silently hiding behavior where possible.

## Testing Boundary

This phase needs end-to-end coverage for the rules, not just individual controllers.

Required coverage:

- integrations page shows accurate provider health and surface usage
- disabling a provider globally removes it from dependent surfaces
- kiosk settings can persist the new registration options
- kiosk registration can start GoCardless handoff when enabled
- kiosk registration does not expose PayPal
- public website only shows remote methods valid for that surface
- member portal only shows valid remote methods
- compatibility reads still work for gyms with legacy settings only
- no surface advertises a payment path that the backend rejects as unavailable

## Design Summary

The core design decision is to stop treating payment methods as raw provider toggles sprinkled through multiple controllers. Instead, each gym gets one payment configuration model, one shared resolver explains what each surface may do, and the owner-facing UI reflects the actual member experience.

That gives the product a stable payment vocabulary:

- remote billing
- customer-present card payment
- phone handoff
- pay at reception

This is the right foundation for both the immediate GoCardless kiosk handoff work and future Stripe Terminal integration.
