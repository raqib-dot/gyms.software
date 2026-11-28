# Email design and branding

Use the existing enquiry email design for application-generated transactional mail: navy header, blue accent, responsive table shell, clear action and branded footer. Use the issuing gym's logo/name for gym messages and the platform logo for platform messages. Prefer an uploaded light logo on the dark header; use a white logo surface for the standard gym logo and the gym name when none is uploaded. Keep amounts, tax, receipt numbers, dates, links, attachments and delivery controls intact. User-authored Reach HTML stays as supplied.

## Implementation

- [x] Add delivery-level regression coverage for default notifications, gym/platform branding, stale tenant context, logo embedding, plaintext and attachments.
- [x] Add `EmailBranding` and a branded notification mail channel, bound through `AppServiceProvider`, resolving the source/recipient gym per message without retaining tenant state.
- [x] Extract the enquiry layout to `emails.layouts.branded`, retaining the platform wrapper and making notification content reusable.
- [x] Migrate 23 legacy transactional Blade views and the welcome partial to the shared shell, preserving their data and actions.
- [x] Run focused PHP tests and repository Blade checks; render and inspect desktop/mobile receipt previews; review the diff.

## Validation

Non-database rendering tests ran on SQLite in memory. Existing migrations use MySQL-specific `ALTER ... MODIFY`, so database suites ran against a dedicated disposable MySQL schema with PHP's repository-standard 512 MB memory limit. The application database was not used. No external emails were sent.

- Broader receipt, branding, sender, credentials, password reset and cluster relay suites: 139 tests, 686 assertions passed.
- Final receipt, notification, transactional template, OTP and scheduled report checks after review changes: 65 tests, 359 assertions passed.
- Gym and platform previews at 900px and 375px: no horizontal overflow or broken images; desktop and mobile screenshots inspected.
- View reference check, focused Pint style checks and `git diff --check` passed.
- The existing Blade translation check flags an unrelated hardcoded alt string at `resources/views/tenant/templates/strength/contact.blade.php:265` in the committed base. This task does not modify that page.
- Independent review found a plain-text entity-escaping regression; fixed and covered. No remaining actionable findings.
