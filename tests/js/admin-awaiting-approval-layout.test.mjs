import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const page = readFileSync('resources/js/admin-awaiting-approval/index.jsx', 'utf8');
const sidePanel = readFileSync('resources/js/admin-awaiting-approval/components/ApprovalSidePanel.jsx', 'utf8');
const css = readFileSync('resources/css/admin-awaiting-approval.css', 'utf8');

assert.match(page, /<div className="aap-layout-grid">[\s\S]*<section className="aap-main-stack">[\s\S]*<ApprovalFilterBar[\s\S]*<ApprovalQueueTable[\s\S]*<\/section>[\s\S]*<aside className="aap-side-column">[\s\S]*<ApprovalSidePanel/s, 'Awaiting Approval content should use a main section and fixed-width side column inside the grid');
assert.match(sidePanel, /<div className="aap-side-stack">/, 'ApprovalSidePanel should render panel cards without creating a nested layout aside');

assert.match(css, /\.aap-layout-grid\s*{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s+320px/s, 'Layout grid should reserve a 320px right column and let the table column shrink safely');
assert.match(css, /\.aap-side-column\s*{(?=[^}]*width:\s*100%)(?=[^}]*max-width:\s*320px)[^}]*}/s, 'Side column should stay in its grid track instead of covering filters or table');
assert.match(css, /\.aap-filters-form\s*{[^}]*flex-wrap:\s*wrap/s, 'Filter controls should wrap within the left column before reaching the side panels');
assert.match(css, /\.aap-table\s*{[^}]*min-width:\s*1280px/s, 'Approval table should keep intentional column widths and scroll inside its panel when space is tight');
assert.doesNotMatch(css, /content:\s*"\\\\2022"/, 'Risk flags should not render a broken escaped bullet separator');
