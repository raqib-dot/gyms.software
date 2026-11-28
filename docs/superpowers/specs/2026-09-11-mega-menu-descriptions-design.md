# Mega Menu Description Copy Update

## Goal

Replace the descriptions shown beneath the nine facility-type links in the Solutions mega menu with the supplied copy.

## Scope

Update only the description strings associated with these existing titles in `App\Support\Marketing\HeaderNavigation`:

| Title | Description |
| --- | --- |
| Gym | Memberships, access and Direct Debits |
| Fitness Studio | Classes, credits and packages |
| Yoga | Class passes, drop-ins and bookings |
| Pilates | Classes, waitlists and packages |
| PT Studio | Clients, trainers and PT sessions |
| Boxing Studio | Classes, memberships and PT sessions |
| Cycling | Ride bookings, capacity and waitlists |
| Martial Arts | Students, attendance and memberships |
| Wellness | Appointments, packages and memberships |

Titles, icons, destinations, grouping, responsive behavior, and other navigation copy remain unchanged.

## Implementation

Keep the descriptions in the existing shared `HeaderNavigation` data structure. This preserves the current desktop and mobile rendering flow without introducing a new copy or translation abstraction for a narrowly scoped English-text change.

## Verification

Add a focused automated assertion covering the complete title-to-description mapping. Run it before the production edit to confirm it fails because the old descriptions are present, then rerun it after the edit along with the relevant navigation test coverage.
