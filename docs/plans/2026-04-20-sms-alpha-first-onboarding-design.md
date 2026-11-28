# SMS Alpha-First Onboarding Design

**Goal:** Make SMS onboarding default to alphanumeric sender ID for gyms in supported alpha-sender regions when Reach is enabled, while keeping phone-number purchase available only for gyms in unsupported regions.

## Product Rule

- If a gym is in an alpha-sender-supported region and `Reach` is enabled, the SMS addon should default to alpha sender setup.
- If a gym is outside supported alpha-sender regions, the SMS addon should continue to show the `Buy a number` card.
- The `Buy a number` card should only be visible to unsupported regions.

## Current State

- The SMS addon page currently sends gyms without an addon straight into `Buy a number`.
- Alpha sender controls only appear after an SMS addon already exists.
- A Twilio Messaging Service is only created when a number is purchased.
- Outbound SMS can already send through `messagingServiceSid`, but the send services still require the addon to have a real phone number.
- Inbound SMS and `STOP` handling are tied to a purchased Twilio number.

## Problem

The current flow assumes every SMS addon begins with a purchased number. That blocks the desired alpha-first experience because supported Reach gyms cannot configure or use alpha sender IDs until after they have already bought a number.

## Chosen Approach

Use a true alpha-first onboarding path for supported Reach gyms.

That means:

- create an SMS addon and Twilio Messaging Service without buying a phone number
- hide the `Buy a number` card for supported Reach gyms
- keep the existing number-purchase flow for unsupported regions
- treat alpha-first gyms as outbound-only unless they later add a real number

This matches the product rule directly and avoids charging number fees where the gym should primarily use alphanumeric sender IDs.

## Region And Feature Detection

The onboarding decision should be based on two inputs:

1. `gym->hasFeature('reach')`
2. the gym country, normalized to a 2-letter ISO code

### Country normalization

The app already stores `gym->country`, but it is inconsistent across flows:

- some records use ISO codes such as `GB`
- others use country names such as `United Kingdom`

The alpha onboarding logic should normalize both formats before checking the alpha sender catalog. Reuse the same label-normalization strategy already present in `SmsAlphaSenderCatalog` so we do not build two incompatible country maps.

### Decision matrix

- `Reach enabled` + `alpha supported country`: show alpha-first onboarding
- `Reach enabled` + `alpha unsupported country`: show `Buy a number`
- `Reach disabled` + any country: keep current number-purchase-first behavior

This keeps the rule easy to reason about and prevents Reach-disabled gyms from entering a flow they cannot fully use.

## UX Design

### 1. No addon yet

For gyms with no SMS addon:

- Supported Reach region:
  - show a new alpha-first onboarding card
  - explain that outbound SMS will use a branded sender ID through Twilio Messaging Services
  - explain that replies and inbound `STOP` handling require a real number and are unavailable until a number is added later
  - provide a primary action to provision the alpha-ready SMS addon
- Unsupported region:
  - show the existing `Buy a number` card

### 2. Addon active with no number

For gyms provisioned through the alpha-first flow:

- show the addon as active even though no phone number exists
- change the active summary card so it does not assume there is always a line number
- present the Messaging Service-backed alpha sender configuration as the main action area
- show a clear note that inbound messaging is unavailable without a purchased number

### 3. Addon active with number

For gyms that later add a number:

- keep the current number details visible
- preserve alpha sender configuration
- allow Twilio to use alpha sender IDs where supported and the real number where unsupported

## Provisioning Model

Add a new owner action that provisions an alpha-ready SMS addon without purchasing a number.

### Required behavior

- create or update `gym_sms_addons`
- create a Twilio Messaging Service
- store the `twilio_messaging_service_sid`
- mark the addon active and provisioned
- do not create a Stripe number subscription item
- do not populate `twilio_phone_number` or `twilio_phone_number_sid`

This is separate from the current `purchaseNumber()` flow because number purchase carries billing and inbound-number assumptions that do not apply to alpha-first onboarding.

## Send Behavior Changes

The send path must stop assuming a real number is always required.

### Outbound member SMS

Allow outbound SMS when:

- the addon is active
- the addon has a Messaging Service SID
- sufficient credit exists

When a Messaging Service SID exists, send through `messagingServiceSid` even if there is no purchased number.

### OTP / phone verification SMS

Use the same rule as outbound member SMS:

- permit Messaging Service-only addons
- record message activity normally

### Inbound SMS and STOP

Keep inbound behavior tied to real Twilio numbers.

If the addon has no number:

- inbound webhooks cannot match that gym
- reply handling remains unavailable
- `STOP` can only work through carrier-side handling, not app-side inbound processing

This is an acceptable trade-off for the alpha-first flow and should be made explicit in the UI.

## UI And Model Adjustments

### Controller data

The SMS addon page should compute:

- normalized gym country ISO
- whether the gym is in an alpha-supported region
- whether Reach is enabled
- whether the page should show alpha-first onboarding or number purchase

### View updates

Likely view changes:

- replace the current one-size-fits-all `no-number` partial behavior
- add a dedicated alpha onboarding partial
- update the active addon partial so it handles `no phone number` gracefully

### Model semantics

`GymSmsAddon::canSend()` and related checks should be updated so send eligibility is based on a Messaging Service or number, not on number presence alone.

## Risks And Trade-Offs

### Primary trade-off

Alpha-first gyms become outbound-only until a number is added later.

That affects:

- inbound replies
- app-side `STOP` ingestion
- any UI copy that currently assumes every addon has a phone number

### Operational risk

If the gym country is stored in an unexpected format and normalization fails, the app could show the wrong onboarding path. The controller should fail safe to the existing number-purchase flow when country support cannot be resolved confidently.

## Testing Strategy

Add focused tests for:

- supported Reach region shows alpha-first onboarding and hides `Buy a number`
- unsupported region shows `Buy a number`
- supported region without Reach still shows `Buy a number`
- alpha-first provisioning creates an active addon with a Messaging Service SID and no number
- outbound SMS works for Messaging Service-only addons
- OTP SMS works for Messaging Service-only addons
- active addon UI renders cleanly when no phone number exists

## Out Of Scope

- changing Twilio inbound webhook behavior for alpha-only senders
- auto-buying fallback numbers for supported regions
- showing the `Buy a number` card to supported Reach gyms

## Summary

This design makes alphanumeric sender ID the default onboarding path for supported Reach gyms by removing the hidden dependency on number purchase. Unsupported regions keep the current number-purchase flow. The main cost of this simpler product rule is that alpha-first gyms are outbound-only until they later add a real number.
