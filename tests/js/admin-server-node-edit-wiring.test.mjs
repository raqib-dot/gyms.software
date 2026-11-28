import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const entryPath = 'resources/js/admin-server-node-edit/index.jsx';
const appPath = 'resources/js/admin-server-node-edit/ServerNodeEditApp.jsx';
const cssPath = 'resources/css/admin-server-node-edit.css';

assert.ok(existsSync(entryPath), 'Edit node page should have a React entry');
assert.ok(existsSync(cssPath), 'Edit node page should have a scoped stylesheet');

const entry = read(entryPath);
assert.match(entry, /export const mountAdminServerNodeEdit/, 'Entry should export the mount function for app.js');
assert.match(entry, /admin-server-node-edit-props/, 'Entry should read the blade JSON payload');
assert.match(entry, /reactMounted/, 'Entry should guard against double-mounting');

const app = read(appPath);
assert.match(app, /urls\.update/, 'App should PUT to the update URL from the payload');
assert.match(app, /beforeunload/, 'App should warn before leaving with unsaved changes');

const form = read('resources/js/admin-server-node-edit/form.js');
assert.match(form, /request_timeout_seconds/, 'Form payload should submit the request timeout');
assert.match(form, /retry_attempts/, 'Form payload should submit retry attempts');
assert.match(form, /rate_limit_per_minute/, 'Form payload should submit the rate limit');
assert.match(form, /is_default_assignment/, 'Form payload should submit the default-assignment flag');
for (const component of ['NodeInformationCard', 'OperationalSettingsCard', 'SystemInformationCard', 'AdvancedConfigCard', 'FooterBar']) {
    assert.match(app, new RegExp(`<${component}\\b`), `App should render ${component}`);
    assert.ok(existsSync(`resources/js/admin-server-node-edit/components/${component}.jsx`), `${component} should exist`);
}

const api = read('resources/js/admin-server-node-edit/api.js');
assert.match(api, /X-CSRF-TOKEN/, 'API helper should send the CSRF token');
assert.match(api, /method: 'PUT'/, 'API helper should update with PUT');

const appJs = read('resources/js/app.js');
assert.match(appJs, /admin-server-node-edit-root/, 'app.js should look for the edit node mount node');
assert.match(appJs, /void initAdminServerNodeEdit\(\)/, 'app.js should initialise the edit node page');

const blade = read('resources/views/admin/servers/edit.blade.php');
assert.match(blade, /id="admin-server-node-edit-root"/, 'Blade should render the mount node');
assert.match(blade, /admin-server-node-edit-props/, 'Blade should embed the JSON payload');
assert.match(blade, /@json\(\$serverNodeEditPayload/, 'Blade should pass the controller payload');
assert.match(blade, /@cspNonce/, 'Payload script should carry the CSP nonce');

const css = read(cssPath);
assert.match(css, /html\.dark \.admin-server-node-edit/, 'Stylesheet should style dark mode');
assert.match(css, /\.sne-grid\s*\{/, 'Stylesheet should define the three-column grid');
assert.match(css, /@media \(max-width: 960px\)/, 'Stylesheet should collapse to one column on small screens');
