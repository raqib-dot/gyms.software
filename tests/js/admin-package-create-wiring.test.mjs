import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/admin-package-create/index.jsx';
const cssPath = 'resources/css/admin-package-create.css';

assert.equal(existsSync(pagePath), true, 'Create package page module should exist');
assert.equal(existsSync(cssPath), true, 'Create package page stylesheet should exist');

const page = read(pagePath);
const css = read(cssPath);
const appJs = read('resources/js/app.js');
const blade = read('resources/views/admin/packages/create.blade.php');

assert.match(page, /from '\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'Create package page should reuse the shared admin API service');
assert.match(page, /requestJson\(routes\.store/, 'Submit must post to the real store endpoint');
assert.match(page, /beforeunload/, 'Create package page should warn before leaving with unsaved changes');
assert.match(page, /function ConfirmDiscardDialog/, 'Create package page should use an accessible discard dialog');
assert.match(page, /const isDirty/, 'Create package page should track dirty state');
assert.doesNotMatch(page, /window\.confirm\(/, 'Create package page should not use window.confirm');
assert.doesNotMatch(page, /console\.log|console\.debug/, 'Create package page should not ship debug logging');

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
    assert.match(page, new RegExp(backendKey), `Create package page should keep the backend field name ${backendKey}`);
}

assert.match(page, /PackageSummaryCard formState=\{formState\}/, 'Summary must derive from live form state, not fixed data');
assert.match(page, /billableGyms/, 'Revenue estimator should read the real billable gym count from the payload');
assert.match(page, /is_active: false/, 'Save as Draft must submit with is_active false');

assert.match(appJs, /admin-package-create-root/, 'app.js should mount the create package page');
assert.match(appJs, /initAdminPackageCreate\(\)/, 'app.js should initialise the create package page');
assert.match(blade, /admin-package-create-root/, 'Blade view should render the React mount node');
assert.match(blade, /admin-package-create-props/, 'Blade view should embed the JSON payload');
assert.doesNotMatch(blade, /partials\.form/, 'Blade view should no longer render the legacy form partial');
assert.equal(existsSync('resources/views/admin/packages/partials/form.blade.php'), false, 'Legacy form partial should be deleted');

assert.match(css, /\.apc-area-side\s*\{[^}]*position:\s*sticky/s, 'Rail column should stay sticky on desktop');
assert.match(css, /@media \(max-width: 1280px\)/, 'Layout should collapse to one column on smaller screens');
assert.match(css, /html\.dark \.admin-package-create-react/, 'Dark mode variables should be defined');
