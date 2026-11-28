# Member Portal Foundation Design

**Date:** 2026-03-11

**Sub-project:** Dedicated member portal foundation on tenant/custom domains

**Goal:** Build the first production-ready member portal surface on the canonical tenant host, reusing existing member records and current session auth so members can securely view their account snapshot, visits, billing history, profile details, and booked classes in a read-only portal.

## Scope

This spec covers:

- a dedicated authenticated member surface under `/member/*`
- read-only member pages for dashboard, visits, billing, profile, and bookings
- server-rendered Blade pages using existing Laravel session auth
- a normalized member portal view model built from existing gym/member data
- member-only access control and wrong-role protection
- module-aware navigation and empty-state handling
- canonical tenant/custom-domain behavior for all member routes

## Out Of Scope

This spec does not include:

- booking or cancelling classes from the member portal
- membership renewal or plan-change actions
- member-to-gym messaging
- editable member profile flows
- mobile app APIs
- a new members table or alternate auth provider
- owner/staff dashboards or public website changes outside what member routing needs

## Approved Product Rules

The following rules are approved:

- Existing member `users` records remain the source of truth. No separate member entity should be introduced.
- The member portal lives on the tenant/custom domain only.
- Custom domains remain canonical when configured. Platform subdomain traffic should defer to the custom domain.
- Phase A is strictly read-only.
- The member portal must include:
  - membership snapshot
  - QR code access card
  - PIN card
  - recent visits/check-ins
  - payment and billing history
  - read-only profile details
  - read-only class bookings when the classes module is enabled
- The dashboard should surface the next upcoming booked classes instead of forcing a member into a separate bookings page.
- If classes are disabled for a gym, bookings navigation and routes should not be exposed.
- A member with no active membership must still be able to log in and see a clear inactive-membership state.

## Current Codebase Baseline

The current app already has the beginnings of the member surface, but it is only a placeholder:

- `routes/web.php`
  - `/member/dashboard` exists today and points to `DashboardController::memberDashboard()`
- `app/Http/Controllers/DashboardController.php`
  - `memberDashboard()` only verifies the role and returns a placeholder Blade view
- `resources/views/dashboard/member.blade.php`
  - currently renders a temporary “later member-portal project” page
- `app/Models/User.php`
  - already exposes `activeMembership`, `latestMembership`, `classBookings`, and `checkIns`
- `app/Models/Membership.php`
  - already exposes `membershipPlan`, `payments`, `classBookings`, and status helpers
- `app/Models/ClassBooking.php`
  - already exposes booking statuses plus `scopeUpcoming()`

This phase should build on those existing models and the current route split rather than inventing a parallel system.

## Route And Surface Design

The dedicated member portal should expand from the current placeholder route into:

- `/member/dashboard`
- `/member/visits`
- `/member/billing`
- `/member/profile`
- `/member/bookings`

Rules:

- all routes remain authenticated through the existing web session
- all routes remain tenant-aware and canonical-host aware
- `/member/bookings` should only be registered or resolved when the gym has the classes module enabled
- gym owners, staff, and software admins must not be allowed to drift into the member surface
- members should never be redirected into owner/staff dashboards from member pages

This keeps the member portal as a clearly separated authenticated surface, matching the routing work already completed for `/gym/*` and `/member/login`.

## Architecture

### Dedicated Member Portal Controller Layer

This phase should introduce dedicated member-portal controllers instead of continuing to grow `DashboardController`.

Recommended shape:

- one controller for shared portal entry/dashboard responsibility
- separate focused actions or small controllers for visits, billing, profile, and bookings pages
- one shared member portal view-model builder that normalizes the data each page needs

This keeps the owner dashboard and member portal from collapsing into one mixed controller.

### Member Portal View Model

Introduce a dedicated member portal builder, for example under `app/Support/MemberPortal/`, responsible for composing a normalized read model from existing entities.

The view model should resolve:

- member identity and gym branding
- current membership snapshot
- latest membership when no active membership exists
- recent check-ins
- payment history
- next upcoming class bookings
- recent booking history
- module-availability flags
- empty-state flags for inactive membership, no visits, no payments, and no bookings

Views should render from the normalized payload instead of reaching into multiple Eloquent relationships directly.

### Rendering Approach

This phase should stay server-rendered with Blade.

Reasons:

- the app already uses Laravel session auth and Blade heavily
- no SPA or API/auth rewrite is needed to ship the first member portal
- this keeps the implementation aligned with the public website and existing operator UI stack

## Page Responsibilities

### Dashboard

`/member/dashboard` should provide the at-a-glance member summary:

- gym-branded welcome/header
- active membership or latest membership snapshot
- QR code card
- PIN card
- recent visits summary
- recent payments summary
- next 1-3 upcoming booked classes when classes are enabled
- intentional empty/inactive states when data is missing

### Visits

`/member/visits` should show a paginated history of check-ins/visits:

- visit timestamp
- relevant location/context if available
- empty state for new members with no visits yet

### Billing

`/member/billing` should show the read-only billing snapshot:

- membership status
- plan name
- start/end/next billing dates when available
- payment history
- inactive/expired/cancelled states expressed clearly

### Profile

`/member/profile` should show read-only member details:

- name
- email
- phone
- address basics
- emergency contact details where present
- membership/account identifiers that are safe to expose

### Bookings

`/member/bookings` should exist only when classes are enabled and should remain read-only in phase A.

It should show:

- upcoming booked classes
- recent historical bookings
- booking statuses such as confirmed, waitlisted, attended, cancelled, and no-show
- a clear empty state when the member has no bookings

## Data Sources

The portal should reuse existing models and relationships before adding new storage:

- `User`
  - identity, role, profile/contact details, member number, PIN data, QR-related identity payload
- `Membership`
  - active/latest membership snapshot, dates, status, plan relationship
- `Payment`
  - payment/billing history for the active/latest membership
- `CheckIn`
  - visit history and recent activity
- `ClassBooking`
  - upcoming and recent booking history
- gym settings/package state
  - module gating such as classes availability

The default implementation should prefer existing records and derived read models over schema changes.

## Access Control And Session Rules

The member portal must preserve strict surface separation:

- members may access `/member/*`
- gym owners/staff may access `/gym/*`
- software admins may access `/admin/*`
- wrong-role requests to `/member/*` should redirect to the correct authenticated surface for that role
- authenticated member requests should not bleed into owner dashboard routes

The portal should continue using the existing auth stack and tenant host resolution added in the earlier routing phase.

## Empty States And Fallback Behavior

The portal must degrade cleanly without broken pages:

- no active membership
  - show latest/inactive membership summary and a clear inactive-state message
- no visits
  - show a designed empty state on dashboard and visits page
- no payments
  - show a designed empty state on dashboard and billing page
- classes disabled
  - remove bookings navigation and make `/member/bookings` unavailable
- classes enabled but no bookings
  - show a designed empty state on dashboard and bookings page

Empty states must feel intentional, not like missing data or unfinished screens.

## UI Direction

The member portal should feel like a polished branded product surface, not an admin page with different copy.

Guidance:

- respect gym branding already resolved on tenant hosts
- keep hierarchy clean and legible for members, not operators
- prioritize clarity of membership status and access details
- keep dashboards concise rather than dense with admin metrics
- use a shared member shell/layout for consistent navigation and module-aware side/top nav

## Testing Requirements

Phase A needs feature coverage for:

- member access to `/member/dashboard`, `/member/visits`, `/member/billing`, `/member/profile`
- bookings route/page when classes are enabled
- bookings route hidden or unavailable when classes are disabled
- wrong-role access from owner/staff/admin accounts
- dashboard rendering with:
  - active membership
  - inactive/no active membership
  - no visits
  - no payments
  - bookings present
  - bookings absent
- canonical tenant/custom-domain behavior across `/member/*`
- empty states and data-driven navigation

Unit coverage should validate the member portal view-model normalization independently of page rendering where practical.

## Rollout Boundary

This foundation phase is intentionally limited to read-only self-service visibility.

The next follow-on specs should cover:

1. member self-service actions
   - renew membership
   - class booking/cancellation
   - limited profile updates
2. member communications
   - messages/support/contact with the gym
3. richer billing actions
   - payment method updates
   - invoices/receipts if supported

That keeps the first member portal phase coherent and low-risk while still materially useful to members on day one.
