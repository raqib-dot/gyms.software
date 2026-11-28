# Onboarding Two-Step Flow Design

## Goal

Remove POS activation and domain/email setup from the owner onboarding wizard so launch onboarding only asks for address and plan confirmation.

## Current Behavior

Owner onboarding is rendered as four steps: address, plans, POS activation, and subdomain/email setup. Completion is blocked until all four wizard flags are complete. The domain/email step also reconciles existing provisioning state on page render.

## Design

The owner onboarding wizard should become a two-step flow:

- `1. Gym Address & Location`
- `2. Verify Membership Plans`

The progress indicator and completion button should use those two required steps only. A gym owner should be able to complete onboarding once address and plans are saved, even if `pos.completed` and `domain_email.completed` are absent.

The POS and domain/email controller branches should remain available for now so old links, tests, or admin-triggered internal workflows do not break. They should not be rendered in the onboarding wizard, and domain/email provisioning should not auto-complete from the onboarding page render anymore.

## Testing

Tests should prove that:

- the onboarding page renders a 2-step flow and does not show POS or domain/email fields
- a custom-domain gym is not asked for a catch-all inbox during onboarding
- completing onboarding requires only address and plans
- the direct domain/email provisioning action still works when posted explicitly
