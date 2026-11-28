# Email Consent Split Design

## Goal
Capture separate consent for required transactional/service emails and optional marketing emails anywhere the platform collects an email address for a user, member, gym signup, kiosk registration, public checkout, or enquiry.

## Design
Transactional consent is explicit and required for account, membership, booking, billing, OTP, password reset, and enquiry follow-up flows. Marketing consent is separate, optional, and unchecked by default.

The platform will store consent in `users.notification_preferences` to avoid schema churn and preserve the existing `marketing_opt_in` behavior:

```json
{
  "transactional_opt_in": true,
  "marketing_opt_in": false,
  "email_consent_collected_at": "2026-05-04T00:00:00Z",
  "email_consent_source": "website_checkout"
}
```

Contact/enquiry flows that do not create users should still display the same consent split. The transactional checkbox confirms the sender agrees to be contacted about the enquiry. Marketing consent remains optional and can be carried into future lead/contact storage when available.

## Validation
Forms that create accounts or memberships must require `transactional_consent` to be accepted. Marketing consent must remain nullable/boolean and default false.

## Implementation Notes
Use a shared helper/service to merge consent values into `notification_preferences`, then wire public checkout, kiosk registration, gym owner signup, admin user/member creation, and contact forms to use the same field names.
