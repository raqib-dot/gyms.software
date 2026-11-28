# Private Trial Deferred Billing Design

## Context

Gyms Software needs a way to privately grant a gym access to an existing paid package before launch, without creating a special six month trial package. The admin should be able to pick the real package, defer the first billing date by six months, and let Stripe generate monthly invoices after that point.

This is platform billing for the gym's Gyms Software package. It is separate from the gym's own member payment methods and separate from the "Setup Payments" integrations work.

## Decisions

- Admins select an existing `GymPackage`.
- The selected package becomes effective immediately for feature and limit checks.
- The first paid billing date is set to six months in the future by default.
- The gym stays in a trial state until that billing start date.
- Stripe owns the recurring monthly invoice generation.
- If a saved card/payment method exists, the Stripe subscription uses automatic collection so the invoice is charged when generated.
- If no saved card/payment method exists, the Stripe subscription uses manual invoice collection.
- Manual invoices are due seven days after generation.
- No dedicated "six month trial" package is created.

## Admin Flow

1. Software admin opens a gym in the admin area.
2. Admin chooses an existing package and starts a private trial/deferred billing setup.
3. The billing start date defaults to `now() + 6 months`.
4. The system creates or updates the gym's Stripe subscription.
5. The gym record is updated with the package, trial end, subscription end, Stripe subscription id, and a private trial audit snapshot.

## Stripe Behavior

For a gym with a saved card/payment method:

- Create or update a subscription for the selected package's `stripe_price_id`.
- Set `trial_end` to the deferred billing start timestamp.
- Set `collection_method` to `charge_automatically`.
- Set `default_payment_method` to the stored payment method.

For a gym without a saved card/payment method:

- Create or update a subscription for the selected package's `stripe_price_id`.
- Set `trial_end` to the deferred billing start timestamp.
- Set `collection_method` to `send_invoice`.
- Set `days_until_due` to `7`.

Stripe will generate the first invoice when the trial ends. Automatic collection charges the saved method; manual collection gives the gym seven days to pay.

## Local State

The gym should be persisted with:

- `gym_package_id`: selected existing package id.
- `subscription_status`: `trial`.
- `trial_ends_at`: deferred billing start date.
- `subscription_ends_at`: deferred billing start date.
- `stripe_customer_id`: existing or newly created customer id.
- `stripe_subscription_id`: created or updated subscription id.
- `settings.billing.private_trial`: audit snapshot including package id, billing start, invoice due days, collection method, Stripe subscription id, admin user id, and granted timestamp.

## Error Handling

- Reject packages that do not have a Stripe recurring price id.
- Reject billing start dates that are not in the future.
- Surface Stripe failures back to the admin without changing local package state.
- Log Stripe errors with gym id, package id, and customer/subscription identifiers where available.

## Out Of Scope

- No public signup change.
- No new package type.
- No member billing or kiosk membership payment changes.
- No automated switching between manual and automatic collection after the setup if the gym later adds or removes card details.
