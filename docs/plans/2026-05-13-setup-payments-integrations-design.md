# Setup Payments From Integrations

## Context

Gym owners need a clear place to choose which member payment methods their gym accepts. This should not live in owner onboarding. Onboarding should stay focused on launch basics, while payment setup belongs with the existing payment provider cards in Settings > Integrations.

The app already has normalized payment settings under `payments.providers` and `payments.surfaces`, payment availability checks, Stripe and GoCardless integration cards, kiosk pay-at-reception support, and a POS pending-recall flow that finalizes cash membership payments at the counter.

Provider availability should be based on the gym address country collected during onboarding and stored on the gym record.

## Goals

- Add a clear Setup Payments entry point in Settings > Integrations.
- Use the gym country/address to show only country-supported online providers.
- Always offer a cash-only operations method for reception/counter payment.
- Reuse the existing kiosk pay-at-reception and POS pending-recall membership flow.
- Save choices into the current normalized payment settings instead of adding a parallel configuration model.

## Non-Goals

- Do not ask for payment methods during owner onboarding.
- Do not require Stripe or GoCardless connection before a gym can enable cash at reception.
- Do not build a new cash membership engine separate from POS.
- Do not add PayPal to the setup flow unless it is explicitly reintroduced later.

## UX Design

Settings > Integrations should include a prominent Setup Payments button near the Payment Methods section. The setup screen or panel should show a concise status summary and selectable methods:

- Stripe card payments, when the gym country is supported by Stripe.
- GoCardless Direct Debit, when the gym country is supported by GoCardless collection schemes.
- Cash at reception, always available and enabled by default for cash-only operations.

If Stripe or GoCardless is not supported for the gym country, hide or disable the option with a short reason. If the country is missing, prompt the owner to update the gym address before enabling online providers while keeping cash available.

## Data Flow

Payment setup saves to the existing gym settings structure:

- `payments.providers.stripe.enabled`
- `payments.providers.gocardless.enabled`
- `payments.surfaces.public_website.methods`
- `payments.surfaces.member_portal.methods`
- `payments.surfaces.kiosk_registration.methods`
- `payments.surfaces.kiosk_registration.phone_handoff.gocardless`
- `payments.surfaces.kiosk_registration.pay_at_reception`

Stripe should map to remote checkout surfaces and card-present kiosk/POS availability where the existing availability service already supports it. GoCardless should map to remote checkout surfaces and kiosk phone handoff. Cash at reception should map to `pay_at_reception` only and should not be treated as a provider.

## Country Eligibility

Create a small country eligibility helper for payment setup. It should normalize two-letter country codes from the gym address and answer whether Stripe and GoCardless can be offered. The country lists should be explicit and covered by tests. The initial source of truth is the published Stripe global availability list and GoCardless supported collection countries/schemes as checked on 2026-05-13.

## Cash Membership Flow

When cash at reception is enabled, members can choose pay-at-reception during kiosk/customer registration. The membership remains `awaiting_reception_payment`, check-in is blocked with the existing reason, and staff finalize the pending recall from POS with `payment_method = cash`. Once paid, the existing flow activates or renews the membership and records the payment.

## Error Handling

- Missing country: allow cash, block online provider toggles, and show an address update prompt.
- Unsupported country: allow cash, explain that the provider is not available for the gym country.
- Provider enabled but not connected: keep current integration readiness checks and setup prompts.
- All online methods disabled: still allow cash-only operations if cash at reception is enabled.

## Testing

Add feature tests for the integrations Setup Payments entry point, setup save behavior, country filtering, and cash-only settings. Add unit tests for country eligibility normalization. Keep existing POS pending-recall tests as the regression coverage for the customer cash-at-counter flow, with an additional assertion if needed that payment setup enables the kiosk pay-at-reception setting used by that path.
