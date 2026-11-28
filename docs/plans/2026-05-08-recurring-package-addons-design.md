# Recurring Package Add-ons Design

## Goal

Add recurring package add-ons for kiosk capacity, POS access, advanced kiosk access methods, and branded mobile apps while keeping add-on billing on the same monthly Stripe subscription as the gym's main package.

## Approved Rules

- Extra kiosks are billed at GBP 29 per month per additional kiosk.
- POS is a GBP 99 per month add-on for Basic and Starter only.
- POS is included with Growth, Scale, Business, and Pro.
- PIN access comes with every package that has kiosk access.
- QR, Fingerprint, and RFID should be offered together as an advanced access methods add-on when they are not already included.
- Branded Android + iOS App is a GBP 149 per month add-on.
- Add-ons must recur every month with the package on the same Stripe subscription and invoice.

## Architecture

Packages remain the source of included entitlements. The existing `GymPackage` JSON fields continue to define included features and included kiosk license pools, so package management stays compatible with the current admin package editor and package catalog sync.

Paid add-ons should be represented separately from package JSON because they are gym-specific subscription items. This mirrors the existing SMS add-on billing pattern: a gym can have active add-on rows that store the add-on key, quantity, recurring amount, Stripe price ID, Stripe subscription item ID, and status.

Effective access is calculated as:

1. Base package entitlement.
2. Plus active recurring add-ons.
3. Minus any package-tier exclusions.

That means POS entitlement returns true for Growth and above by package, or for Basic and Starter only when the POS add-on is active. Kiosk license limits return the included package limit plus any active extra-kiosk quantity. Advanced methods return true when included by package or when the advanced access add-on is active.

## Components

### Add-on Configuration

Admin billing settings should expose Stripe Price ID fields and display prices for:

- Extra kiosk monthly price: GBP 29, quantity-based.
- POS monthly add-on price: GBP 99, Basic and Starter only.
- Advanced Access Methods monthly price: configurable Stripe price ID and amount.
- Branded Android + iOS App monthly price: GBP 149, one item per gym.

The app should fail clearly if a gym tries to enable a paid add-on before the required Stripe price is configured.

### Gym Add-on State

Add a generic gym package add-ons table rather than adding one-off columns to gyms. Each row stores one add-on for one gym, including quantity and Stripe subscription item metadata.

Suggested add-on keys:

- `extra_kiosk`
- `pos`
- `advanced_access_methods`
- `branded_app`

Only `extra_kiosk` uses quantity greater than 1.

### Billing Flow

When a gym enables an add-on, the platform creates or updates a Stripe subscription item on the gym's existing Stripe subscription. The add-on item uses the configured recurring Stripe Price ID and quantity. Stripe should bill it as part of the same subscription cycle as the package.

For mid-cycle changes, use Stripe proration so the add-on is charged now and then renews normally with the monthly package invoice.

When a gym disables an add-on, the Stripe subscription item should be removed or quantity reduced, and the local add-on row should become inactive after Stripe confirms the update.

### Entitlement Flow

Kiosk issuing and package usage should read effective entitlements instead of raw package limits alone. This affects:

- Billing usage metrics.
- Kiosk license issuing.
- POS terminal availability.
- Kiosk method availability.
- Public/package presentation labels where add-ons are shown.

PIN remains available with kiosk access. QR, Fingerprint, and RFID should be gated behind either package inclusion or the advanced methods add-on.

### Package-Tier Rules

POS add-on eligibility is package-code based:

- Eligible for add-on: `basic`, `starter`.
- Included by package: `growth`, `scale`, `business`, `pro`.

If a gym upgrades from Basic or Starter with the POS add-on to Growth or higher, the POS add-on should be removed from billing because POS becomes included.

## Data Flow

1. Admin configures Stripe price IDs for add-ons.
2. Gym selects or changes a package.
3. Billing page shows package included limits plus available add-ons.
4. Gym enables an add-on.
5. Stripe subscription item is created or updated on the existing package subscription.
6. Local add-on state is stored with Stripe item ID and active status.
7. Entitlement helpers include active add-ons when calculating access.
8. Kiosk/POS screens and license issuing use the effective entitlement result.

## Error Handling

If Stripe billing is unavailable, add-on enable buttons should be disabled with a clear message.

If the gym has no active Stripe subscription, add-ons cannot be enabled.

If Stripe item creation fails, the local add-on row should not grant access.

If a package upgrade makes an add-on included, the package switch flow should attempt to remove the now-redundant add-on item. If Stripe removal fails, the plan switch should report the billing error instead of silently leaving the customer double-billed.

## Testing

Add tests for:

- Effective kiosk limits include extra kiosk add-on quantity.
- Basic and Starter require POS add-on for POS access.
- Growth, Scale, Business, and Pro include POS without a paid POS add-on.
- PIN is included with kiosk access.
- QR, Fingerprint, and RFID are available through the advanced access add-on.
- Stripe subscription items are created with recurring prices and correct quantities.
- Package upgrade from Starter POS add-on to Growth removes the paid POS item.
- Billing UI shows only eligible add-ons for the current package.
