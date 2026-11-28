import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/admin-package-edit/index.jsx';
const cssPath = 'resources/css/admin-package-edit.css';

assert.equal(existsSync(pagePath), true, 'Edit package page module should exist');
assert.equal(existsSync(cssPath), true, 'Edit package page stylesheet should exist');

const page = read(pagePath);
const css = read(cssPath);
const appJs = read('resources/js/app.js');
const blade = read('resources/views/admin/packages/edit.blade.php');

assert.match(page, /from '\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'Edit package page should reuse the shared admin API service');
assert.match(page, /requestJson\(routes\.update/, 'Save must submit to the real update endpoint');
assert.match(page, /requestJson\(routes\.destroy/, 'Delete must call the real destroy endpoint');
assert.match(page, /beforeunload/, 'Edit package page should warn before leaving with unsaved changes');
assert.match(page, /function ConfirmDialog/, 'Edit package page should use an accessible confirmation dialog');
assert.match(page, /const isDirty/, 'Edit package page should track dirty state');
assert.doesNotMatch(page, /window\.confirm\(/, 'Edit package page should not use window.confirm for destructive actions');
assert.doesNotMatch(page, /console\.log|console\.debug/, 'Edit package page should not ship debug logging');

for (const backendKey of [
    'classes_enabled',
    'reports_enabled',
    'reach_enabled',
    'website_enabled',
    'kiosk_qr_code',
    'kiosk_rfid',
    'kiosk_signin_register_enabled',
    'kiosk_signout_enabled',
    'kiosk_register_enabled',
    'kiosk_pos_enabled',
    'max_classes',
    'max_trainers',
    'kiosk_licenses',
    'kiosk_pos_licenses',
    'max_members',
    'monthly_email_limit',
    'max_gyms',
]) {
    assert.match(page, new RegExp(backendKey), `Edit package page should keep the backend field name ${backendKey}`);
}

assert.match(page, /Shared Kiosk Plan Limit/, 'Shared kiosk plan limit card should be present');
assert.match(page, /Uses shared kiosk plan/, 'Non-POS terminals should surface the shared kiosk plan badge');
assert.match(page, /PackageSummaryCard formState=\{formState\}/, 'Summary must derive from live form state, not fixed data');

assert.match(appJs, /admin-package-edit-root/, 'app.js should mount the edit package page');
assert.match(appJs, /initAdminPackageEdit\(\)/, 'app.js should initialise the edit package page');
assert.match(blade, /admin-package-edit-root/, 'Blade view should render the React mount node');
assert.match(blade, /admin-package-edit-props/, 'Blade view should embed the JSON payload');
assert.doesNotMatch(blade, /partials\.form/, 'Blade view should no longer render the legacy form partial');

assert.match(css, /\.ape-area-side\s*\{[^}]*position:\s*sticky/, 'Summary column should stay sticky on desktop');
assert.match(css, /@media \(max-width: 1280px\)/, 'Layout should collapse to one column on smaller screens');
