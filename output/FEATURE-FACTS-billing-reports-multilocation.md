# Feature Fact Sheets — Billing & Payments, Reports, Multi Location
Collected from gym-software codebase (branch master). Every fact cites file:line.

## 1. BILLING & PAYMENTS

### Exact product terminology (verified strings)
- Settings page: "Billing & Payments" page at `/settings/payments` — app/Support/Settings/GymBillingOptions.php:6
- Owner ledger: page title "Payments", subtitle "Membership billing, card payments and Direct Debit collections in one ledger." — app/Services/PaymentsLedgerPayload.php:121-122; route `/payments` — docs/gocardless-operations.md:18
- Direct Debit ops screen: `/payments/gocardless-members` — docs/gocardless-operations.md:17; stats labels "Active mandates", "Action needed", "Failed collections", "Next 7 days billing", "Success rate" — app/Services/GoCardlessMembersPayload.php:321-357
- Payment method labels: "Stripe", "GoCardless", "PayPal", "Cash at the till" — app/Support/Settings/GymBillingOptions.php:96-101
- Member portal billing page: "Billing" (`member_portal.billing.title_short`) with statuses "Paid / Failed / Refunded / Cancelled / Processing" — app/Services/MemberBillingPayload.php:45-50, 540-544
10. Saved cards charged off-session for membership renewals (off-session PaymentIntents on the gym's connected account) — app/Services/StripeMemberBillingService.php:16-27; gym toggle "Save cards for next time" — resources/js/settings-billing/components/BillingPreferencesCard.jsx:82-88
11. Card-present / POS payments via Stripe Terminal: gyms register physical card readers by pairing code, readers sync/archive against Stripe, kiosk/POS take in-person payments — app/Services/StripeTerminalService.php:15-24, 78-101; app/Services/StripeTerminalPaymentService.php:37-65; PaymentSurface::POS — app/Support/Payments/PaymentSurface.php:12
12. Refunds from the payment ledger detail and GoCardless member screen; provider refund IDs saved, refunds recorded back to local ledger for reconciliation — docs/gocardless-operations.md:79-82; app/Http/Controllers/PaymentController.php:272-294; app/Http/Controllers/Gym/GoCardlessMembersController.php:187
13. Staff can retry failed payments manually from the ledger ("Retry" action) — app/Http/Controllers/PaymentController.php:220; app/Services/GoCardlessMembersPayload.php:673
14. GoCardless member operations: pause/resume subscription, cancel mandate, refund — app/Http/Controllers/Gym/GoCardlessMembersController.php:142-187
15. Outbound Payments console (admin): create/approve/cancel provider outbound payments with audit log rows (`gocardless_outbound_payment`) — docs/gocardless-operations.md:84-91
16. Per-gym tax & invoicing: tax % (default 20%, label default "VAT"), invoice/receipt prefixes (default "INV"/"RCP"), sequential numbering, tax-inclusive pricing toggle, PDF receipts attached to receipt emails — app/Support/Settings/GymBillingOptions.php:121-130; resources/js/settings-billing/components/TaxInvoicingCard.jsx:104-118
17. Platform bills gyms with branded PDF invoices (Dompdf with native-PDF fallback), invoice branding editable in System Settings > Billing — app/Services/BillingInvoicePdfService.php:12-24, 157-170; resources/views/billing/invoice-pdf.blade.php
18. Gyms on platform-created Stripe accounts can have their platform subscription billed out of their Stripe balance instead of a card — app/Services/StripeBalanceSubscriptionService.php:16-27
19. Per-surface payment method availability engine: methods gated per surface (public website, member portal, kiosk registration, kiosk handoff, kiosk renewal, POS) with provider health checks and human-readable block reasons — app/Support/Payments/PaymentSurface.php:5-27; app/Support/Payments/PaymentMethodAvailabilityService.php:44-118
20. Direct Debit pre-notification ("Warn members before collecting", 2/3/5/10 days, floor of 2 working days per scheme rules) and collection schedule (0/1/3/5/7 days after due date) — app/Support/Settings/GymBillingOptions.php:36-59; resources/js/settings-billing/components/DirectDebitCard.jsx:14-40
21. Webhook-driven reconciliation: `/api/webhooks/gocardless` handles mandate/payment events incl. failed, charged_back, late_failure_settled; cancelled treated as non-decline — app/Services/GoCardlessWebhookService.php:47, 115-140; signature verification + admin diagnostics page — docs/gocardless-operations.md:66-76
22. "Recovery rate" KPI in the payments ledger: "%d of %d retried payments went through" month-over-month — app/Services/PaymentsLedgerPayload.php:324-335
23. Member-facing "Pay a missed membership payment now" flow via Stripe Checkout payment mode — app/Http/Controllers/MemberPortal/MemberBillingController.php:127-129
24. Public tenant-website membership checkout supporting Direct Debit (GoCardless), Stripe Checkout, PayPal (one-off only), and cash, incl. secure kiosk handoff — app/Http/Controllers/TenantWebsite/WebsiteMembershipCheckoutController.php:84-183
25. PayPal integrated as a payment method (one-off checkout; not offered on kiosk terminals) — app/Support/Settings/GymBillingOptions.php:99; app/Http/Controllers/KioskController.php:1411
26. Billing preferences: default payment method, auto-select for recurring memberships, part payments toggle, billing-address capture, automatic email receipts — resources/js/settings-billing/components/BillingPreferencesCard.jsx:29-88

### Integrations
- Stripe Connect (OAuth connected accounts; platform-managed accounts supported — app/Services/StripeMemberBillingService.php:44), Stripe Terminal (card readers), Stripe Checkout (setup + payment modes)
- GoCardless (partner OAuth, hosted billing requests, subscriptions, Success+, Protect+, Outbound Payments, webhooks)
- PayPal (one-off payments); Cloudflare CF-IPCountry for billing-currency detection — app/Services/BillingCurrencyResolver.php:152-161

### Numbers / limits
- Platform billing currencies: GBP, USD, EUR only (SUPPORTED) — app/Support/Billing/PlatformCurrency.php:33; USD is the only currency new prices are entered in; Stripe adaptive pricing localises at checkout — PlatformCurrency.php:186-198
- Member-facing currency: 57 currencies selectable (pinned: GBP, EUR, USD, AUD, CAD) — app/Support/Geo/CountryLocales.php (CURRENCIES), app/Support/Settings/GymGeneralOptions.php:41, 185-200
- App fee cap: 50% of payment; percent clamped 0-50 — app/Services/GoCardlessAdvancedFeaturesService.php:92, 102-103
- Trial: "Start the 14-day trial for £9.99" — resources/views/marketing/resources.blade.php:87, 298
- Refund policy text shown to members, max 1000 chars — resources/js/settings-billing/components/DirectDebitCard.jsx:75-89
- Price-list regions: "United Kingdom" / "United States & rest of world" / "Europe" — PlatformCurrency.php:173-181

### Notable workflows
- Failed Direct Debit: webhook marks failed -> gym retry rule (up to 4 attempts over 14 days) -> grace-period kiosk access control -> auto-cancel rule after grace/retries — app/Support/Settings/GymBillingOptions.php:21-88
- Member missed payment: "Action needed" status in portal -> pays outstanding by saved card or new card -> card saved for next renewal — app/Services/MemberBillingPayload.php:112, 331; MemberBillingController.php:227-233
- Payout/health: live provider insights (pending payouts, chargebacks) read from Stripe/GoCardless/PayPal APIs, cached — app/Services/PaymentProviderInsightsService.php:43-105

### Screenshots (exact paths)
- public/images/iron-paradise/payments-failed-recovery.jpg
- public/images/kiosk-pos-screenshot.png
- public/images/iron-paradise/pos-retail-inventory.jpg
- public/images/iron-paradise/dashboard-main.jpg

---

## 2. REPORTS

### Exact product terminology
- Owner reports hub: "Reports & Analytics" — resources/views/reports/index.blade.php:3; app/Services/ReportsOverviewPayload.php:56 ("Track your gym's performance, attendance, memberships, and classes in one place.")
- Sub-reports: "Revenue Report" / "Membership Report" ("Memberships, plans & churn") / "Attendance Report" / "Classes Report" / "Trainer Performance" / "Payment Summary" — app/Services/ReportsOverviewPayload.php:681-717
- Subtitles: Revenue "Track revenue, payments, refunds and sales performance across your gym." (RevenueReportPayload.php:61); Membership "Track active memberships, churn, renewals and plan performance across your gym." (MembershipReportPayload.php:68-69); Attendance "Track member visits, check-ins, traffic patterns, and visit behavior across your gym." (AttendanceReportPayload.php:58); Classes "Track class bookings, attendance, capacity, and instructor performance." (ClassReportPayload.php:60-61)
- Platform-level: "Super Admin Dashboard" — resources/js/admin-dashboard/adminDashboardData.js:15; KPI "At-risk gyms" — app/Services/Reports/GymReportBuilder.php:579-585

### Concrete capabilities
1. Five owner report pages (overview, revenue, memberships, attendance, classes)
   React front ends with server-built payloads plus JSON data endpoints
   for date-range and filter changes (ReportController.php:36-156)
3. MRR tracking: 'Monthly Recurring Revenue' KPI with delta, plus churn-rate KPI from cancellations vs prior active base - app/Services/MembershipReportPayload.php:300-348
2. KPI cards with period-over-period deltas and sparklines: Revenue, Check-ins, Active Memberships, Class Bookings, Average Attendance Rate, Membership Renewals Due - app/Services/ReportsOverviewPayload.php:249-292
4. Retention metric computed per period with delta - app/Services/MembershipReportPayload.php:649-684, 715
5. Churn prediction engine: 0-100 risk score from 7 weighted factors (attendance frequency 0.25, days since last check-in 0.20, membership age 0.15, payment failures 0.15, dormant status 0.10, plan changes 0.10, cancellation history 0.05); thresholds low<30/medium<60/high>=80; auto-generated intervention recommendations - app/Services/ChurnPredictionService.php:24-46, 297-324
