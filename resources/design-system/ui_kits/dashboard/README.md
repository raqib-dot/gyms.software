# Dashboard UI Kit — gyms.software

Recreations of the signed-in owner/staff dashboard from `resources/views/layouts/partials/sidebar.blade.php`, `resources/views/layouts/partials/header.blade.php`, and `resources/views/dashboard/index.blade.php`. Clean white surfaces, Tailwind-style neutral borders, stroke icons.

## Components

- `Sidebar.jsx` — fixed 320px nav with brand badge, grouped section dividers, active row, badges
- `Topbar.jsx` — search, locale, notifications, user menu
- `MetricCards.jsx` — 4-up KPI strip (members, MRR, check-ins, at-risk)
- `RevenueChart.jsx` — area chart in a panel with delta + sparkline footer
- `MemberTable.jsx` — sortable list with avatar, plan, last check-in, status badge
- `ActionList.jsx` — right-rail "today" task panel
- `EmptyState.jsx` — clean empty pattern used across the app

## Surface
Pure white background (`#ffffff`), neutral-200 borders (`#e5e7eb`), `#111827` primary text, `#006bff` reserved for primary buttons and active nav highlight only.

## Click-thru
The page demonstrates: hover a sidebar item, click a member row to see its drawer open, switch tabs in the chart panel. No real data fetching — everything is stubbed.
