import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-new-gyms/index.jsx', 'utf8');
const css = readFileSync('resources/css/admin-new-gyms.css', 'utf8');

assert.match(page, /const hasSignupData = values\.some\(\(value\) => value > 0\);/, 'Signup chart should detect an all-zero series');
assert.match(page, /className="ang-chart-empty"/, 'Signup chart should render a polished empty state for zero data');
assert.doesNotMatch(page, /Math\.max\(\.\.\.values,\s*4\)/, 'Signup chart should not force all-zero data to render around a value of 1');

assert.match(page, /const activeFilterCount =/, 'Filter badge should be derived from active filters instead of hardcoded');
assert.doesNotMatch(page, /<em>2<\/em>/, 'Filter badge should not show a hardcoded count');

assert.match(page, /className="ang-activity-empty"/, 'Recent activity should render an intentional empty state');
assert.match(page, /No recent activity yet/, 'Recent activity empty state should have a clear title');

assert.doesNotMatch(css, /grid-template-columns:\s*repeat\(9,\s*auto\)/, 'Funnel should not use auto tracks that can clip the final stage');
assert.match(css, /\.ang-funnel-steps\s*{[^}]*grid-template-columns:\s*repeat\(5,\s*minmax\(84px,\s*1fr\)\)/s, 'Funnel steps should fit inside the panel as five even tracks');
assert.match(css, /\.ang-filters-form\s*{[^}]*grid-template-columns:[^;}]*minmax\(260px,\s*1\.4fr\)/s, 'Filter toolbar should reserve a stronger primary search column');
assert.match(css, /body:has\(#admin-new-gyms-root\) \.app-topbar-menu\s*{[^}]*z-index:\s*1100/s, 'Topbar menus should layer cleanly above the page');

assert.doesNotMatch(page, /<th>Owner<\/th>/, 'New gyms table should not render an Owner header');
assert.doesNotMatch(page, /ang-owner-cell/, 'New gyms table should not render owner cells');
assert.match(page, /placeholder="Search gyms, emails, locations\.\.\."/,
    'New gyms table search copy should not advertise owner search');
assert.match(page, /<col className="ang-col-gym" \/>/, 'Table should expose an explicit wider Gym column');
assert.match(page, /colSpan="8"/, 'Empty state should span the eight visible table columns');
assert.match(css, /\.ang-col-gym\s*{[^}]*width:\s*230px/s, 'Gym column should be the widest visible table column');
assert.match(css, /\.ang-col-actions\s*{[^}]*width:\s*190px/s, 'Actions column should have enough room for one-line desktop actions');
assert.match(css, /\.ang-table\s*{[^}]*min-width:\s*1080px/s, 'Owner removal should leave a balanced desktop table min width');
assert.match(css, /\.ang-created-cell strong\s*{[^}]*white-space:\s*nowrap/s, 'Created date should stay on one line');
assert.match(css, /\.ang-status-pill\s*{[^}]*white-space:\s*nowrap/s, 'Status badges should stay on one line');
