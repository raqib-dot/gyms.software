# React Admin Add-ons Design

## Goal

Replace the software admin package add-ons page at `/admin/addons` with a React page that follows the supplied light and dark mockups while keeping the existing add-on settings as the source of truth.

## Chosen Approach

Use a React island mounted inside `resources/views/admin/addons/index.blade.php`, mirroring the existing admin packages page pattern. Laravel will continue to authorize software admins, resolve add-on config through `PackageAddonConfigService`, and persist settings through the existing `PUT /admin/addons` route.

This is the lowest-risk option because it changes the presentation layer without changing the billing settings contract used by registration checkout, owner billing add-ons, and package add-on provisioning.

## Data Flow

`AdminPackageAddonController::index()` will pass a normalized `adminAddonsPayload` to Blade. The payload will include the six recurring add-ons, field names, current Stripe Price IDs, current unit amounts, display metadata, routes, CSRF token, and dashboard-style supporting panels.

The React entry reads `admin-addons-props`, renders the mockup UI, and keeps add-on edits in local state. Save Changes submits a standard form payload to `admin.addons.update` with `_method=PUT`, `_token`, and the existing field names:

- `extra_kiosk_stripe_price_id`
- `extra_kiosk_unit_amount_pence`
- `pos_stripe_price_id`
- `pos_unit_amount_pence`
- `qr_access_stripe_price_id`
- `qr_access_unit_amount_pence`
- `fingerprint_access_stripe_price_id`
- `fingerprint_access_unit_amount_pence`
- `rfid_access_stripe_price_id`
- `rfid_access_unit_amount_pence`
- `branded_app_stripe_price_id`
- `branded_app_unit_amount_pence`

## UI Scope

The page should match the mockups as the source of truth:

- Header with status/action controls.
- Four metric cards with icon chips and sparklines.
- Add-ons table with category badges, billing type, Stripe Price ID copy control, GBP price, usage count, status toggle, edit action, and overflow action.
- Right rail with popular bundles, checkout preview, eligibility rules, and recent Stripe events.
- Sticky save bar showing autosave/status context and Save Changes.
- Light and dark themes from the existing `html.dark` class.

The controls that are not backed by current backend behavior, such as Create Add-on, Preview Checkout, Sync Stripe, bundle management, and eligibility editing, will dispatch local UI notices or act as non-destructive placeholders. The settings save path remains real.

## Testing

Start with feature tests proving the React mount, payload, and existing setting fields are present. Add a source-level test that checks the React entry and scoped CSS contain the expected table/panel/save-bar primitives. Then run targeted PHP tests and `npm run build`.

Browser verification should cover `/admin/addons` in light and dark mode after the Vite build succeeds.
