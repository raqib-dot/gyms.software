# VIP gym invitation email

The admin's Gym Invitation starter uses a centred midnight header, white Gyms Software logo, gold VIP invitation label and a large serif headline. An ivory letter body contains the personal greeting and a gold-outlined invitation card with the gym name, sign-up email, expiry and a gold acceptance button. The light footer uses the black platform logo. Copy does not promise VIP perks, scarcity or additional services.

The dedicated raw HTML resource is loaded through `ReachEmailTemplateLibrary` and remains editable in Reach. Both logo tokens are filled by the invitation sender and Reach preview/test sends. The existing subject, signed signup link, expiry, sender and unsubscribe delivery are preserved. Only platform templates named Gym Invitation with no editor state and HTML exactly matching one of the five previous shipped starters are automatically refreshed. Customised HTML, subjects and saved editor designs are preserved.

- [x] Capture previous starter versions as fixtures and cover safe automatic upgrades and custom-template preservation.
- [x] Render and embed the correct platform logo variants while preserving personalised links and account details.
- [x] Refine the VIP design and inspect desktop/mobile previews.
- [x] Run focused tests, PHP syntax, Pint and diff checks.

Delivery: commit and push directly to `origin/master`, as requested.

Gmail rendering correction: the shared image embedder dropped the closing quote when replacing an image URL, because the regex uses a backreference for that quote. The resulting CID included the next HTML attribute and Symfony emitted unrelated attachments. Preserve both attribute quotes for image sources and HTML backgrounds. Replace the diamond character, which Gmail displayed as an emoji, with a gold table rule.

Validation: 68 focused tests passed (365 assertions), including invitation upgrades, inline images, notification/enquiry emails and cluster relay, using the dedicated `gym_invitation_email_test` MySQL schema. New single/double-quoted source/background checks and actual outgoing-MIME assertions reproduced the failure before the fix. The outgoing invitation now has a `multipart/related` body and both HTML image references match their inline MIME parts. Desktop/mobile previews built from the decoded outgoing MIME were inspected at 900px and 375px, with no broken images or horizontal overflow at 900px, 375px or 320px. PHP syntax, focused Pint and diff whitespace checks passed. No real emails were sent; Gmail receipt still requires a fresh invitation after deployment.

The existing Reach importer falls back to a custom HTML block for complex layouts and does not preserve head media queries on a later editor save. Inline styles still provide a fluid layout. Changing that importer is outside this email refresh.
