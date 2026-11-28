# React Admin Gym Edit Design

## Context

The all-gyms admin page already mounts a React surface from `resources/js/admin-gyms/index.jsx`. The gym edit page at `/admin/gyms/{gym}/edit` is still a large Blade form with Alpine behavior for public login routing. The goal is to replace the edit page body with a React-coded interface matching the provided light and dark mockups while preserving the existing Laravel routes and persistence behavior.

## Recommended Approach

Create a dedicated React edit page under `resources/js/admin-gym-edit/` and mount it from `resources/views/admin/gyms/edit.blade.php`. The controller should continue to collect the existing gym, package, network, domain, tunnel, and billing data, but it should serialize a purpose-built payload for React. React will render the form, cards, tabs, toggles, and action controls; standard HTML form submission will continue to post to the existing Laravel endpoints.

This keeps backend behavior stable, removes the Blade/Alpine editing UI, and lets the page mirror the current React admin styling conventions used by All Gyms.

## Page Structure

The edit page renders:

- A header with title, gym name, "View Gym", and "Back to Gyms" actions.
- A tab strip for Basic Information, Domains & Login URL, Address, Linked Gyms, Settings, and Subscription & Billing.
- A single update form containing all fields needed by `AdminGymController::update`.
- Dashboard cards for basic information, public login/domain setup, access services, address, linked gyms, settings, and subscription/billing.
- Secondary forms for delete, biometric tunnel create/delete, Mailcow reply inbox provisioning, and private trial billing.

## Data Flow

`AdminGymController::edit` will build an `adminGymEditPayload` array with:

- `gym`: editable field values and derived display labels.
- `routes`: update, show, index, delete, tunnel, Mailcow, and private trial URLs.
- `options`: countries, timezones, currencies, packages, and linked gyms.
- `domain`: platform domain, active login URL, BYOD status, DNS/SSL status, Mailcow details, and hostname conflict warning.
- `services`: access-service booleans and tunnel state.
- `billing`: package assignment, private-trial state, subscription state, and trial date values.
- `csrf`: token and HTTP method metadata for standard form submissions.

React reads this payload from a JSON script tag and initializes local component state for interactive fields. On Save Changes, the browser submits the standard form to `admin.gyms.update` with `_method=PUT`, so validation, sync, and redirect behavior stay server-owned.

## Interaction Behavior

The public login/domain card keeps the current behavior:

- Subdomain mode saves the subdomain and clears custom-domain intent when the custom domain field is empty.
- Custom-domain mode keeps the platform subdomain visible as the routing target.
- The active login preview updates as the admin edits subdomain or custom domain values.

Linked gyms render as checkbox rows, with the current gym always included via a hidden checked input so disabled UI does not drop it from submission. Toggles render as React controls backed by real checkbox inputs to keep Laravel request handling unchanged.

## Error Handling

Server-side validation remains authoritative. React receives Laravel error messages in the payload and renders them beside matching fields. Flash success/warning/error messages continue to be rendered by the layout.

Client-side validation is intentionally light and limited to native input types and required attributes. The backend already owns uniqueness, provisioning, Cloudflare sync, package limits, and shared dataset checks.

## Testing

Add a feature test proving the edit page:

- Renders an `admin-gym-edit-root` React mount.
- Emits an `admin-gym-edit-props` payload.
- Uses the new React entry marker.
- Includes real field values and update/delete route URLs.
- Does not render the legacy Blade edit form container.

Run the targeted feature tests and `npm run build`. Use browser screenshots in light and dark mode for visual verification after implementation.
