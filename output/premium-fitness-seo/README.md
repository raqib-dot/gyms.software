# Premium Fitness SEO assets

Applied to the Premium Fitness BYOD site at https://premiumfitness.one/ on 22 September 2026 (Europe/London).

- `premium-fitness-birmingham-og-20260922.jpg`: final 1200 × 630 JPEG, 187,218 bytes.
- `premium-fitness-og-source.png`: original built-in ImageGen output.
- `metadata.json`: homepage title, description and keywords, plus the shared image and alt text.
- `image-prompt.txt`: complete prompt used with built-in ImageGen.
- `live-verification.json`: public page and image verification results.
- `verify-seo.py`: repeatable read-only public verification.

The image matches the site's black, white and lime palette and uses its existing “Serious Training. Real Results.” headline. Equipment imagery is AI-generated, not a photograph of the actual venue.

The owning node is UK London, UUID `44a55648-036b-46ea-8236-baeb35311ded`. Changes were applied only to `website.seo` for Premium Fitness, UUID `784089a2-0018-463e-84ab-753226fae0b8`, local gym ID 2. The existing template already supports these settings; no application source changes were needed. Homepage copy is stored in `website.seo.pages.home`; the image and alt text are shared by the gym's public template pages. Unrelated gym settings were checked and preserved.

The previous SEO values are backed up in the owning node's private directory:
`/home/uklondon1/webapps/gym-node-uk-london-1/storage/app/private/premium-seo-20260922-01a0c63e/seo-before.json`.

Verification passed for the root redirect, English homepage, facilities, memberships and contact pages. Open Graph and Twitter tags use the expected image, and homepage title, description and keywords match the saved metadata. The public JPEG returned HTTP 200 and matched the local SHA-256 `549ea966e8202c996718060da1d3b9e1284ba4c1d78585485168da3eb0f52a1e`. Image requests with browser, Facebook and Twitter user agents returned HTTP 200. The default Python user agent received HTTP 403, so verification uses a browser user agent; server security settings were unchanged.

Public image: https://premiumfitness.one/storage/website/2/seo/premium-fitness-birmingham-og-20260922.jpg
