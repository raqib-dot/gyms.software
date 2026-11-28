# GoCardless Partner App Review: demo walkthrough

What to show in the review video (15 minutes at most, sections are fine) and where each checklist
item lives in the app. Record everything in **sandbox**, logged in as the owner of a second test gym
acting as "a mutual customer".

## Before recording

1. **Admin node → Billing → GoCardless** (`/admin/billing/gocardless`)
   - Partner client ID and secret are set for sandbox, and the webhook secret is set.
   - The GoCardless webhook endpoint points at `/api/webhooks/gocardless` (the URL is shown on that page).
   - Advanced flows: switch on **Success+**, **Protect+** (verification level *Recommended* or
     *When available*) and **Outbound Payments**. They are off by default.
2. Email the partnerships team the address of the sandbox GoCardless account, so they can switch on
   refunds in sandbox.
3. Have a membership plan priced in GBP that renews monthly, and a one-off plan (for example a 10-class pack).

## 1. OAuth (mandatory)

Go to **Settings → Integrations → GoCardless** (`/settings/integrations`).

| Checklist item | What to show |
|---|---|
| Sign-in view | **Sign in to GoCardless** opens GoCardless on its sign-in screen (`initial_view=login`). |
| Sign-up view | **Create a GoCardless account** opens the sign-up screen (`initial_view=signup`). |
| Pre-filling (recommended) | Both screens arrive filled in with the owner's email, first and last name, the gym's name and its country. |
| Account connected (mandatory) | After returning, the panel shows **GoCardless account: Connected**, the organisation and creditor IDs, and **Disconnect**. |
| Account status (mandatory) | **Account status: Verified / In review / Action required**, read from the creditor. A stale status is re-read from GoCardless on page load and on `creditors` webhooks. *In review* links to GoCardless verification, and *Action required* has **Complete setup in GoCardless**. |

Also worth showing: disconnecting the app from the GoCardless dashboard flips the panel to
**Access revoked** with a prompt to sign in again.

## 2. Mandates (mandatory)

We use **GoCardless hosted payment pages** (Billing Requests + Billing Request Flows); there are no
custom bank-detail pages, so no compliance review of custom pages is needed.

Show it from the public website checkout, the member portal (**Billing → Switch to Direct Debit**), or
staff adding a member with Direct Debit.

- **Customer details pre-filled**: name, email, address, city, postcode and country arrive filled in.
- **Bank details pre-filled**: a returning member's existing GoCardless customer is linked, so
  GoCardless offers their bank account. For USD (ACH) the account type is pre-filled. Account numbers
  are never sent by us.
- The scheme follows the currency: Bacs (GBP), SEPA Core (EUR), ACH, PAD, BECS, BECS NZ, Autogiro,
  Betalingsservice.
- Protect+: with it on, the mandate request carries `verify` at the chosen level.

## 3. Payments (mandatory)

| Endpoint / feature | Where |
|---|---|
| **Payments** | Renewals and retries charge the mandate with `POST /payments` (nightly billing, or **Retry** on a failed payment in the ledger). |
| **Subscriptions** | A weekly, monthly or yearly auto-renew plan creates a GoCardless subscription when checkout completes. Pause, resume and cancel are on the member's GoCardless page. |
| **Instalments** | **Payments → GoCardless → a member → Set up instalment plan**: total, number of instalments (2–24), weekly or monthly, start date. Uses `POST /instalment_schedules`, and the plan can be cancelled there. |
| **Open Banking (Instant Bank Pay)** | Buying a one-off plan takes the payment by Instant Bank Pay (Faster Payments for GBP, SEPA credit transfer for EUR). |
| **Open Banking + Direct Debit combined** | Buying a recurring plan pays the first period instantly **and** sets up the mandate in one flow (`payment_request` + `mandate_request`, with fallback to Direct Debit). |
| **Success+** | With it on, payments, subscriptions and instalments are sent with `retry_if_possible`. A failure with `will_attempt_retry` stays pending and shows **Retrying with Success+**. Our own retry schedule does not charge again. |
| **Protect+** | See Mandates. |
| **Outbound Payments** | On a member's GoCardless page, **Send money** pays the bank account behind their mandate. The status (awaiting approval, scheduled, executed and so on) is shown and kept up to date by webhooks. Platform-level withdrawals are also on the admin GoCardless page. |

## 4. Refunds (mandatory)

**Payments → a GoCardless payment → Refund** (full or partial), or the refund button on the member's
GoCardless page. The refund is sent with `total_amount_confirmation` and an idempotency key. Its
status (created, paid, settled) is shown on the payment. If GoCardless reports it failed or returned,
the payment gets its value back and the refund line is voided.

## 5. Reconciliation (mandatory)

- **Mandate status** is shown on **Payments → GoCardless** (list page badge and filter) and on each
  member's page: pending submission, submitted, active, cancelled, failed, expired, blocked, used up,
  suspended by payer. A replaced mandate carries on under the new mandate ID. A reinstated mandate is
  charged again.
- **Payment status** is shown on every payment row ("GoCardless: submitted to the bank / confirmed /
  paid out / failed / charged back") and on the payment page under **At GoCardless**, with the payout ID.
- **Payment confirmed**: a payment stays *pending* until the `payments.confirmed` webhook arrives. Only
  then is it marked **succeeded** and the membership moved on. `paid_out` adds the payout. Late
  failures and chargebacks mark it failed again. This includes the first payment taken in checkout.
- Checkouts also complete from the `billing_requests.fulfilled` webhook if the member never comes back
  from GoCardless.

To show it live: take a sandbox payment, open the member's page, then use the GoCardless sandbox
scenario simulator ("payment confirmed", "payment paid out", "payment failed") and refresh.

## Code map

- OAuth: `app/Http/Controllers/Settings/GoCardlessConnectionController.php`, `app/Services/GoCardlessPartnerService.php`
- Hosted pages and checkout: `app/Services/GoCardlessBillingService.php`
- Payments, refunds, outbound payments: `app/Services/GoCardlessService.php`
- Instalments: `app/Services/GoCardlessInstalmentScheduleService.php`
- Send money: `app/Services/GoCardlessMemberOutboundPaymentService.php`
- Webhooks: `app/Services/GoCardlessWebhookService.php`
- Status labels: `app/Services/GoCardlessStatusLabels.php`
