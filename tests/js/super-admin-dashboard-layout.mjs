import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-dashboard/pages/super-admin/SuperAdminDashboard.jsx', 'utf8');
const css = readFileSync('resources/css/admin-dashboard.css', 'utf8');
const panel = readFileSync('resources/js/admin-dashboard/components/super-admin/Panel.jsx', 'utf8');

const requiredSections = [
    'ad-dashboard-grid',
    'ad-grid-growth',
    'ad-grid-gyms',
    'ad-grid-health',
    'ad-grid-billing',
    'ad-grid-activity',
    'ad-grid-top-gyms',
    'ad-grid-support',
];

for (const section of requiredSections) {
    assert.match(page, new RegExp(section), `Dashboard page should render ${section}`);
}

assert.doesNotMatch(page, /className="ad-stack"/, 'Top gyms and support should not be nested in the old ad-stack rail');
assert.match(css, /\.ad-dashboard-grid\s*{[^}]*grid-template-columns:\s*repeat\(12,\s*minmax\(0,\s*1fr\)\)/s);
assert.match(css, /\.ad-grid-growth\s*{[^}]*grid-column:\s*span 6/s);
assert.match(css, /\.ad-grid-gyms\s*{[^}]*grid-column:\s*span 6/s);
assert.match(css, /\.ad-grid-health\s*{[^}]*grid-column:\s*span 3/s);
assert.match(css, /\.ad-grid-billing\s*{[^}]*grid-column:\s*span 6/s);
assert.match(css, /\.ad-grid-activity\s*{[^}]*grid-column:\s*span 3/s);
assert.match(css, /\.ad-grid-top-gyms\s*{[^}]*grid-column:\s*span 6/s);
assert.match(css, /\.ad-grid-support\s*{[^}]*grid-column:\s*span 6/s);
assert.match(panel, /className="ad-panel-body"/, 'Shared panel component should expose a standard body slot');
assert.match(css, /\.ad-panel\s*{[^}]*display:\s*flex[^}]*flex-direction:\s*column/s, 'Panels should use a shared flex-column card system');
assert.match(css, /\.ad-panel-body\s*{[^}]*display:\s*flex[^}]*flex:\s*1/s, 'Panel bodies should flex to support aligned footers');
assert.match(css, /\.ad-metric-card\s*{[^}]*height:\s*100%[^}]*min-height:\s*220px/s, 'KPI cards should have equal row height');
assert.match(css, /\.ad-metric-label\s*{[^}]*white-space:\s*nowrap/s, 'KPI labels should stay on one line to keep the card rhythm consistent');
assert.match(css, /\.ad-grid-growth,\s*\.ad-grid-gyms\s*{[^}]*min-height:/s, 'Growth and recent gyms row should share a row height hook');
assert.match(css, /\.ad-grid-gyms\s+\.ad-table-wrap\s*{[^}]*flex:\s*0 0 auto/s, 'Recent gyms table should keep compact rows instead of stretching to fill the card');
assert.doesNotMatch(css, /\.ad-grid-gyms\s+\.ad-table\s*{[^}]*height:\s*100%/s, 'Recent gyms table should not force table rows to stretch vertically');
assert.match(css, /\.ad-grid-health,\s*\.ad-grid-billing,\s*\.ad-grid-activity\s*{[^}]*min-height:/s, 'Health, billing, and activity row should share a row height hook');
assert.match(css, /\.ad-grid-top-gyms,\s*\.ad-grid-support\s*{[^}]*min-height:/s, 'Top gyms and support row should share a row height hook');
