# Awaiting Onboarding Dashboard Design

## Goal

Rebuild the software-admin Awaiting Onboarding page at `/admin/gyms/awaiting-onboarding` to match the supplied light and dark dashboard mockups while preserving the existing onboarding queue behavior.

## Approach

Use the same Laravel-to-React payload pattern already used by nearby admin pages such as New Gyms and Awaiting Approval. The Blade view will become a React mount point with JSON props. `AdminGymController::awaitingOnboarding()` will continue to own authorization, filtering, pagination, and queue membership, but will also build richer dashboard data for KPIs, health panels, activity, funnel, blockers, filters, and table rows.

## Visual Direction

The mockups are the source of truth:

- A dense admin operations surface, not a landing page.
- Light mode uses a clean white and pale-blue surface with crisp bordered panels.
- Dark mode uses deep navy panels, blue active navigation, and saturated semantic status colors.
- The page layout is a wide dashboard: KPI row, central table, right-side health rail, and lower analytics panels.
- Cards stay at 8px radius, typography is compact, and text must fit at desktop and mobile widths.

## Data Model

Rows are derived from real gyms and approved owner accounts that still need onboarding activation. Existing server behavior remains intact:

- Unapproved owners stay in Awaiting Approval, not Awaiting Onboarding.
- Approved owners with incomplete checkout can appear here after manual approval.
- Owners already in `onboarding` or `active_trial` stay out of this queue.

Where the mockups show information that does not yet exist as a first-class model, derive conservative operational signals from existing fields:

- Billing setup from `onboarding_checkout_completed_at`.
- Onboarding progress from owner status, package/payment completion, domain/subdomain presence, user count, and activation state.
- Blockers from incomplete billing, missing domain, missing invited staff, and stale activity.
- Funnel counts from the current queue and recent admin-visible records.

## Components

Create `resources/js/admin-awaiting-onboarding/index.jsx` and `resources/css/admin-awaiting-onboarding.css`.

The React page should include:

- Header with title, pending badge, subtitle, and export action.
- Four KPI cards with icon, value, trend label, and sparkline.
- Main table with tabs, search, filters/sort/date controls, selection boxes, owner/gym identity, progress steps, billing setup, domain, users, created, last activity, and actions.
- Right rail with checklist health, close-to-completion, attention items, and quick actions.
- Bottom panels for recent onboarding activity, onboarding funnel, and common blockers.
- Empty states that retain the dashboard frame.

## Routes And Actions

Keep primary navigation and actions working with normal links and forms:

- Start/resume onboarding links go to `admin.gyms.onboarding`.
- View/edit routes remain available from row menus where useful.
- Export can use a CSV query route if implemented during the rebuild.
- Bulk quick actions can be present as UI controls if there is no safe backend action yet, but should not submit destructive or misleading requests.

## Testing

Add feature coverage for the React payload bootstrap and queue-derived data. Add a small source-level test to ensure the React/CSS page owns explicit light and dark theme state. Run targeted PHP tests, source tests, Vite build, and browser verification at desktop and mobile widths.
