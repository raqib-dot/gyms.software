import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { test } from 'node:test';

const read = (path) => readFileSync(path, 'utf8');

const pagePath = 'resources/js/admin-email-packages/index.jsx';
const cssPath = 'resources/css/admin-email-packages.css';
const servicePath = 'resources/js/admin-email-packages/services/emailPackagesApi.js';

test('email packages page modules exist', () => {
    assert.equal(existsSync(pagePath), true, 'Email packages page module should exist');
    assert.equal(existsSync(cssPath), true, 'Email packages stylesheet should exist');
    assert.equal(existsSync(servicePath), true, 'Email packages API service should exist');
});

test('email packages page reuses the shared plumbing', () => {
    const service = read(servicePath);
    assert.match(service, /from '\.\.\/\.\.\/admin-gyms\/services\/adminGymsApi\.js'/, 'API service should reuse the shared requestJson client');

    const page = read(pagePath);
    assert.match(page, /admin-system-settings\/components\/ConfirmationModal\.jsx/, 'Page should reuse the shared confirmation modal');
    assert.match(page, /admin-system-settings\/components\/ui\.jsx/, 'Page should reuse the shared UI primitives');
    assert.doesNotMatch(page, /window\.confirm\(/, 'No window.confirm for destructive actions');
    assert.doesNotMatch(page, /console\.log|console\.debug/, 'No debug logging');
    assert.doesNotMatch(page, /alert\(/, 'No alert()');
});

test('email packages editor tracks dirty state and warns before leaving', () => {
    const editor = read('resources/js/admin-email-packages/components/PackageEditorDrawer.jsx');
    assert.match(editor, /const isDirty/, 'Editor should track dirty state');
    assert.match(editor, /beforeunload/, 'Editor should warn before unloading with unsaved changes');
});

test('backend field names survive verbatim in the editor', () => {
    const editor = read('resources/js/admin-email-packages/components/PackageEditorDrawer.jsx');
    for (const key of [
        'monthly_email_limit',
        'quota_type',
        'billing_period',
        'trial_days',
        'is_default',
        'display_order',
        'stripe_price_id',
    ]) {
        assert.match(editor, new RegExp(key), `Editor should keep the backend field name ${key}`);
    }
});

test('typed confirmation is required for draft deletion', () => {
    const page = read(pagePath);
    assert.match(page, /confirm_name/, 'Draft deletion should send the typed confirmation name');
    assert.match(page, /confirmText !== modal\.row\.name/, 'Delete confirm should stay disabled until the exact name is typed');
});

test('unlimited packages never show a fake utilization percentage', () => {
    const workspace = read('resources/js/admin-email-packages/components/PackagesWorkspace.jsx');
    assert.match(workspace, /row\.unlimited \? \(/, 'Usage cell should branch on unlimited packages');

    const rail = read('resources/js/admin-email-packages/components/RailCards.jsx');
    assert.match(rail, /percentKind/, 'Top packages should distinguish utilization from share-of-volume');
});

test('app.js and the blade view mount the page', () => {
    const appJs = read('resources/js/app.js');
    assert.match(appJs, /admin-email-packages-root/, 'app.js should look for the mount node');
    assert.match(appJs, /initAdminEmailPackages\(\)/, 'app.js should initialise the page');

    const blade = read('resources/views/admin/email-packages/index.blade.php');
    assert.match(blade, /admin-email-packages-root/, 'Blade view should render the React mount node');
    assert.match(blade, /admin-email-packages-props/, 'Blade view should embed the JSON payload');
    assert.doesNotMatch(blade, /Coming soon/, 'The legacy placeholder should be gone');
});

test('routes used by the page are registered', () => {
    const routes = read('routes/web.php');
    for (const name of [
        "name('data')",
        "name('state')",
        "name('chart')",
        "name('export')",
        "name('gym-search')",
        "name('test-email')",
        "name('duplicate')",
        "name('assignments.cancel')",
    ]) {
        assert.match(routes, new RegExp(name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')), `routes/web.php should register ${name}`);
    }
});

test('layout matches the mockup contract', () => {
    const css = read(cssPath);
    assert.match(css, /\.epk-layout\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\)\s*350px/, 'Main grid should be table + 350px rail');
    assert.match(css, /\.epk-metrics\s*\{[^}]*repeat\(5,\s*minmax\(0,\s*1fr\)\)/, 'Overview should render five metric cards');
    assert.match(css, /@media \(max-width: 1180px\)/, 'Rail should collapse below the table at tablet widths');
    assert.match(css, /@media \(max-width: 760px\)/, 'Cards should stack on mobile');
});
