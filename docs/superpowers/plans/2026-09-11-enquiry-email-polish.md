# Enquiry email polish implementation plan

**Goal:** Give outbound waitlist confirmations, enquiry acknowledgements, and enquiry replies the existing Gyms Software branding and a professional footer.

**Design:** Use a shared 640px email layout with a navy header, the existing white logo, a small message category, a clear heading, and a spacious white content area. Separate the footer with a rule and include the platform name, existing website tagline, website/contact/privacy links, current copyright year, and the reason for the email. Use presentation tables, inline styles, solid background colours, and mobile spacing. Embed the PNG directly in outgoing messages, with an absolute image URL for standalone previews. Keep subjects, references, recipient details, escaped message content, and reply routing intact.

**Scope:** The three enquiry variants share one layout. Tenant-branded emails and Reach campaign templates have their own designs. Use assets that exist in this checkout (`public/images/logo-white.png`).

**Implementation:**

- [x] Add `tests/Feature/EnquiryEmailPresentationTest.php` covering actual embedded logo MIME parts, all enquiry variants, escaped content, footer destinations, reply routing, and no-mailer previews using unsaved fixtures and a local array transport.
- [x] Add `resources/views/emails/layouts/platform.blade.php` for the document, hidden inbox preview, branded header, content slot, and professional footer.
- [x] Move `resources/views/emails/enquiry-acknowledgement.blade.php` and `resources/views/emails/enquiry-reply.blade.php` onto the shared layout. Preserve meaningful copy and only suggest replying when a reply address is configured.
- [x] Run `php vendor/bin/phpunit tests/Feature/EnquiryEmailPresentationTest.php`, the relevant existing email tests, and Blade checks.
- [x] Render local samples, inspect at desktop and mobile widths, and run `git diff --check`.

No external email is sent during verification. Existing unrelated working changes stay intact.

**Verification results:** 13 tests / 75 assertions pass across the presentation and outgoing-image tests. View references, PHP formatting, and diff whitespace checks pass. Browser checks at 1000px, 375px, and 320px show the logo loaded and no horizontal overflow for waitlist, contact, reply, and long-content samples. Independent review found no actionable issues. Real Gmail/Outlook delivery has not been tested.

The repository-wide Blade translation check compares committed revisions and reports existing hardcoded strings from the previous waitlist commit (including `home-fallback.blade.php`); it does not inspect these uncommitted template changes.
