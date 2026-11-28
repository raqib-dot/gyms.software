# GoCardless Operations Runbook

## Scope

This runbook covers the current GoCardless implementation in this repo:
- partner/OAuth setup on the admin node
- gym-owner account connection
- advanced platform flow toggles
- outbound payments operations
- webhook verification and diagnostics

## Operator Surfaces

- Gym owner integration settings: `/settings/integrations`
- Admin partner settings and diagnostics: `/admin/billing/gocardless`
- Admin webhook diagnostics: `/admin/billing/gocardless/webhooks`
- Owner/staff member operations: `/payments/gocardless-members`
- Payment ledger detail/refund actions: `/payments`

## Partner Configuration (Admin)

Configure these on `/admin/billing/gocardless`:
- Partner OAuth client ID / secret
- Authorize/token base URLs for sandbox and live
- Webhook signing secret(s)

These settings are stored in `settings` and synced to client nodes through the internal GoCardless settings sync endpoints.

## Advanced Product Flows (Admin)

The admin page now supports:
- App fees
  - `services.gocardless.app_fees_enabled`
  - `services.gocardless.app_fee_percent`
  - `services.gocardless.app_fee_fixed_minor`
  - `services.gocardless.app_fee_max_minor`
- Success+
  - `services.gocardless.success_plus_enabled`
- Protect+
  - `services.gocardless.protect_plus_enabled`
  - `services.gocardless.protect_plus_mandate_verify` (`minimum` or `recommended`)
- Outbound Payments
  - `services.gocardless.outbound_payments_enabled`

Behavior:
- App fees are applied on payment/subscription payload creation when enabled and configured.
- Success+ sets retry preference (`retry_if_possible=true`) on supported creation payloads.
- Protect+ sets `mandate_request.verify` on hosted billing requests.
- Outbound Payments console can create/approve/cancel provider outbound payments when enabled.

## OAuth Redirect URI Requirements

GoCardless validates redirect URI exact match for each OAuth client.

Whitelist every active node origin with:
- `<node-origin>/settings/integrations/gocardless/connect/callback`

Example:
- `https://gyms.software/settings/integrations/gocardless/connect/callback`
- `https://europe-01.gyms.software/settings/integrations/gocardless/connect/callback`

If this is not whitelisted, connect fails with:
- `HTTP 400`
- `The provided redirect_uri does not match the one for the client_id`

## Webhook Verification

Webhook endpoint:
- `/api/webhooks/gocardless`

A `401 Invalid signature` means the webhook secret configured in the app does not match the environment delivering the webhook.

Check:
1. sandbox/live secret values in admin partner settings
2. node settings sync succeeded
3. webhook diagnostics page for recent verification failures

## Refund and Ledger Behavior

- Owner and gym-admin users can refund from the GoCardless member operations screen and payment ledger.
- Provider refund IDs are saved on the original payment.
- Refund entries are recorded back to the local payment ledger for reconciliation/audit.
- A refund made from the gym's GoCardless dashboard is booked when its webhook arrives: the payment shows the refund and a negative ledger row is written, dated on the day GoCardless made the refund. If GoCardless reports more than the payment has left, only what is left is booked and a warning is logged ("Provider refund is more than the payment has left").
- Dashboard refunds from before this was added only left a status on the payment. Book them with `php artisan payments:book-gocardless-refunds` (optionally `--gym=<id>`). Run it with `--dry-run` first: it lists each refund's amount and date without booking anything. Every refund it looks at is listed, including any it did not book and the reason (GoCardless did not give the amount, GoCardless says it belongs to a different payment, or the payment has nothing left to refund), and the last lines count them.
- **Before running it for real, tell the gym:** each refund is dated on the day GoCardless made it, so the refund totals of past report periods can change, including periods the gym has already closed. It is safe to run more than once; a refund already booked is skipped.

## Pause and Resume

- Pausing a member cancels their GoCardless subscription. The mandate stays.
- Resuming asks GoCardless for a new subscription from the member's next due date. If GoCardless does not answer, the nightly billing run asks again once a night, and does not charge the mandate on top while it waits.
- Before asking again, the run lists the mandate's subscriptions. A subscription made for the membership that we have no record of (an earlier request that timed out) is taken as the member's, or cancelled if the member has since cancelled, stopped renewing or been paused again.
- A restart still failing on its second night, or on the member's due date, sets "Follow up" on the member's row with the reason "Direct Debit did not restart after the pause." It clears itself when the subscription starts.
- A member who owed a period when they came back is restarted only after it is paid. Periods from then until today are charged from the mandate first, one a night, and the subscription starts from the next due date after that.

After deploying the change that added the listing, check once by hand:
1. Search the logs for `Dropped a GoCardless subscription restart after a pause` with `earlier_attempts` above 0, written before the deploy.
2. For each, open the member's mandate in GoCardless. Cancel any active subscription for that member that the app does not show.

## Contracts That End at Their Term

- GoCardless collects on the 28th at the latest. A member who joined on the 29th, 30th or 31st is collected on the 28th.
- The app counts each collection on the member's own billing day. A 12-month contract started on 31 January gets 11 collections after the sign-up payment, the last on 28 December.
- Subscriptions made before this change asked GoCardless for 12. GoCardless cannot change the number of payments on a subscription.
- So when the last payment a contract owes is confirmed, the app cancels the member's subscription. GoCardless then cancels the 13th payment too, as long as it has not been sent to the bank yet. The app does not cancel while a payment the contract still owes is waiting to be collected. The log says `Subscription stopped after the last payment a contract owes`.
- A 13th payment that was already sent to the bank is still taken. Once it has been recorded, the member can use the month it pays for. Their membership ends when that month is over, not on the contract end date.
- A member switched to Direct Debit in the last days of a contract, whose first collection would fall on the contract end date, gets no subscription. The contract ends on its date. The same goes for a member back from a pause with no collection left to take.

To find the members with a 13th payment, run this on each node once after deploying, then once a month until it lists nothing:

`php artisan gocardless:contract-extra-collections` (add `--gym=ID` for one gym)

It changes nothing. For each row the gym can:
- let the payment be taken, and the member uses the extra month,
- cancel the payment in GoCardless before it is submitted to the bank. The app then ends the contract on its date, or
- refund the payment in GoCardless after it is paid, then end the membership in the app.

### A subscription that will not stop at the contract end

- The nightly run ends a contract only once the member's GoCardless or Stripe subscription has stopped. If GoCardless or Stripe will not cancel it (a timeout, the gym's account is disconnected, or the subscription is in the gym's old account), the membership stays active and the membership history says what the gym can do. The stop is tried again on later runs while the membership is due, and after each payment that is recorded.
- While it waits, the membership keeps auto-renew on and staff cannot cancel it, the same as a cancel or pause that GoCardless or Stripe refuses. The member is still refused at the door once their paid time runs out.
- When the gym's account is not connected, no payments are recorded and nothing can be stopped from the app. The gym cancels the subscription in its GoCardless or Stripe account, then support runs `php artisan members:mark-billing-stopped <user id>` (list first, then `--apply`). The next nightly run ends the contract.

Before 27 Sep 2026 the nightly run ended these contracts anyway, and the member kept paying every month while being refused at the door. To stop those subscriptions, run this once after deploying, on the admin node and then on each client node:

1. `php artisan memberships:stop-collection-after-ended-contracts --dry-run` lists each membership, the provider still collecting and the payments taken since the contract ended. It changes nothing.
2. `php artisan memberships:stop-collection-after-ended-contracts` (add `--gym=ID` for one gym) cancels them at GoCardless or Stripe.

Each membership gets one history entry. It says whether the subscription was stopped now, had already been cancelled at GoCardless or Stripe (only our records were behind), or could not be stopped. It lists the payments taken on or after the day the contract ended, for the gym to refund. The last line counts each outcome. Running it again does nothing more for a subscription it stopped.

## Outbound Payments Console

Admin route actions:
- `POST /admin/billing/gocardless/outbound-payments`
- `POST /admin/billing/gocardless/outbound-payments/approve`
- `POST /admin/billing/gocardless/outbound-payments/cancel`

Each action writes an audit log row (`event = gocardless_outbound_payment`) with gym, action, outbound payment ID, and status.

## Node and Migration Notes

- GoCardless partner + advanced settings are part of migration/sync payloads.
- After node migration or launch, run node repair checks if diagnostics show runtime mismatch:
  - `bash ./cluster-fix-local-node.sh --dry-run`
  - `bash ./cluster-fix-local-node.sh`

Strict-node policy applies:
- no fallback to admin/master node for missing node assignment
- missing node assignment must be fixed, not bypassed
