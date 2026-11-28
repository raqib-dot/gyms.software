# React Admin Dashboard Design

## Goal

Move the software admin dashboard at `/dashboard` into React while keeping the existing Laravel authenticated shell, routing, auth, sidebar, topbar, and permissions intact.

## Chosen Approach

Use a React island mounted inside `resources/views/dashboard/admin.blade.php`. Laravel will continue to collect dashboard data in `DashboardController::softwareAdminDashboard()` and pass a JSON payload to the page. React will render the dashboard content, charts, tables, cards, and quick actions.

This is the lowest-risk migration path because it keeps the platform shell stable while letting admin pages move to React one page at a time. The dashboard components can later be reused by a broader React admin app without forcing a route rewrite today.

## Data Flow

`DashboardController::softwareAdminDashboard()` will return the existing Blade view with:

- `gyms`
- `stats`
- `recentCheckIns`
- `remoteGymStats`
- a new normalized `adminDashboardPayload`

The Blade view will expose the payload through a JSON script tag and mount React into a single root element. The React entry reads the payload, renders the mockup-inspired layout, and uses Laravel route URLs provided in the payload for navigation.

## UI Scope

The React dashboard should follow the supplied light/dark mockups:

- Metric cards for gyms, members, active memberships, revenue, and churn.
- Platform growth chart.
- Recently registered gyms table.
- Platform health, billing snapshot, recent activity, top gyms, support tickets, and quick actions.
- Responsive layout that remains usable inside the current Laravel sidebar/topbar shell.

Some financial and churn values may be seeded from platform demo/derived values until dedicated backend aggregates exist. Real available counts should still come from Laravel.

## Testing

Start with feature tests that prove a software admin receives the React mount, payload, and key route URLs. Then add JS unit tests for payload normalization and display formatting if the transformation grows beyond simple rendering.

Browser verification should cover `/dashboard` in light and dark modes after the Vite build succeeds.
