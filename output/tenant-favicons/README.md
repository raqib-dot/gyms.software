# Gym website favicons

Published on 25 September 2026 for https://flexfitnessgym.uk and https://premiumfitness.one.

Both sites now use their existing gym logos for browser and Apple touch icons. Each has 16, 32, 180, 192 and 512 px PNGs plus its own web manifest. Artwork was preserved, with transparent margins trimmed and proportional resizing/padding onto the site's black background using ImageMagick. No AI-generated replacement logo was used.

Source logos:
- Flex: `https://flexfitnessgym.uk/gyms/flex-fitness-gym-qxfx0wjy/public-logo-light?v=1790108903`
- Premium: `https://premiumfitness.one/gyms/premium-fitness-qjuqsgw5/public-logo-light?v=1790038979`

Tenant configuration: `website.seo.favicon_path` points to `/storage/website/1/branding/20260925` on Flex's owning node and `/storage/website/2/branding/20260925` on Premium's owning node. The shared SEO component and tenant layout support this optional directory; absent/blank settings retain platform defaults.

Private backups of both Blade views and each tenant's previous favicon setting are under `storage/app/private/favicons-20260925` on each owning app:
- `/home/manflexfitness/webapps/gym-node-man-flexfitness`
- `/home/uklondon1/webapps/gym-node-uk-london-1`

Validation: 8 SEO regression tests / 188 assertions passed in the dedicated `gym_favicons_test` database. Public verification passed for root, English homepage, facilities, memberships and contact on each domain. Every advertised icon and manifest returned HTTP 200 and matched the local SHA-256; PNG dimensions and manifest branding were verified. Shared platform favicon bytes remain unchanged. See `live-verification.json` for the full record.

`build-assets.ps1` rebuilds local icon bundles. `verify-live.py` performs repeatable, read-only verification. Deployment scripts retain one-time backup and destination guards and will intentionally refuse reapplication to these paths.
