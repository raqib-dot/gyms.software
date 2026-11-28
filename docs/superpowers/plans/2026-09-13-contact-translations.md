# Contact page translations

Extend the existing, approved marketing translation approach to the contact page in all 16 supported locales. Preserve the page design, contact workflow, topic identifiers and user-entered data.

- Add a shared contact catalog for React, the no-JavaScript page, metadata and server validation.
- Translate all 15 non-English catalogs, coordinating the two paired display headings.
- Connect the React page and form states, server payload and validation, and Blade fallback to the catalog.
- Verify catalog and placeholder coverage, localized rendering and form interactions, responsive layouts, and the existing contact submission tests using an isolated database.

Browser submission checks must intercept requests; no real enquiries or emails are needed.

Completed: all 16 catalogs contain 108 strings. Browser verification passed all 16 desktop/mobile pages, 144 form-state checks, no-JavaScript fallbacks and expired-session language switches. The production build, six JavaScript tests, eight focused PHP tests (221,485 assertions), and 37 contact/enquiry/waitlist regression tests (219 assertions) passed. Database regression tests used a disposable database that was removed afterward. View references, CSP nonces, Blade localization checks and diff whitespace checks passed. Final code review found no remaining actionable issues.
