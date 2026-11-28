# Setup Payments Kiosk Overrides Design

## Context

Gym owners now configure accepted payment methods through Setup Payments in Integrations. Kiosk terminals still have older payment-method settings, and those settings can currently mask or re-enable methods at registration time.

The requested behavior is that Setup Payments controls the payment methods available to both kiosk experiences:

- the legacy Blade/JavaScript kiosk registration flow
- the React kiosk registration flow

Provider availability is still determined from the gym's country and payment-provider setup, with cash/pay-at-reception always represented as an operations method when enabled in Setup Payments.

## Decision

Setup Payments is the runtime source of truth for kiosk registration payment methods whenever normalized payment settings exist at `payments.surfaces.kiosk_registration`.

The kiosk terminal settings remain available for non-payment behavior, such as whether registration is enabled, whether a photo is required, and other terminal-specific options. Legacy terminal payment settings remain as a fallback only for gyms that have not yet saved normalized Setup Payments.

## Runtime Flow

1. Resolve payment availability from the gym settings and connected providers.
2. Prefer `payments.surfaces.kiosk_registration.methods` for card and GoCardless handoff availability.
3. Prefer `payments.surfaces.kiosk_registration.pay_at_reception` for cash/pay-at-reception availability.
4. Send the resulting `registrationPaymentOptions` to both the Blade kiosk and React kiosk payload.
5. Have React use `paymentOptions.registration` when deciding whether to show or submit payment choices.
6. Keep backend API endpoints enforcing the same resolved availability, so UI and server behavior agree.

## Out Of Scope

This change does not rebuild the full Setup Payments UI and does not remove older terminal payment settings from storage. A later settings-page refinement can hide those legacy controls or replace them with a link back to Setup Payments.
