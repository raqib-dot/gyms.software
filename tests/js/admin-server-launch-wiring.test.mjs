import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const entryPath = 'resources/js/admin-server-launch/index.jsx';
const appPath = 'resources/js/admin-server-launch/ServerLaunchApp.jsx';
const formPath = 'resources/js/admin-server-launch/form.js';

assert.ok(existsSync(entryPath), 'Launch page should have a React entry');
assert.ok(existsSync(appPath), 'Launch page should have an app component');
assert.ok(existsSync(formPath), 'Launch page should keep form logic in form.js');

const entry = read(entryPath);
assert.match(entry, /export const mountAdminServerLaunch/, 'Entry should export the mount function for app.js');
assert.match(entry, /admin-server-launch-props/, 'Entry should read the blade JSON payload');
assert.match(entry, /reactMounted/, 'Entry should guard against double-mounting');
assert.match(entry, /admin-server-node-edit\.css/, 'Launch page should reuse the shared node-form stylesheet');
assert.doesNotMatch(entry, /DOMContentLoaded/, 'Entry should be mounted by app.js, not self-mount');

const app = read(appPath);
assert.match(app, /routes\.store/, 'App should POST to the store route from the payload');
assert.match(app, /response\?\.redirectUrl/, 'App should follow the redirectUrl returned by store()');
assert.match(app, /vultrRegionMap/, 'App should suggest a cluster region from the Vultr region');
assert.match(app, /subdomainFromName/, 'App should suggest a subdomain from the node name');
assert.match(app, /beforeunload/, 'App should warn before leaving a started form');
for (const component of ['NodeIdentityCard', 'VultrProvisioningCard', 'LaunchSummaryCard', 'OptionsCard', 'HowItWorksDialog', 'FooterBar']) {
    assert.match(app, new RegExp(`<${component}\\b`), `App should render ${component}`);
}
for (const component of ['NodeIdentityCard', 'VultrProvisioningCard', 'LaunchSummaryCard', 'OptionsCard', 'HowItWorksDialog']) {
    assert.ok(existsSync(`resources/js/admin-server-launch/components/${component}.jsx`), `${component} should exist`);
}

const form = read(formPath);
for (const field of ['name', 'node_subdomain', 'vultr_account_id', 'vultr_region', 'vultr_plan', 'vultr_os_id', 'is_default_assignment', 'max_tenants', 'repo_owner', 'repo_name', 'repo_branch', 'hardware_required', 'hardware_requirements']) {
    assert.match(form, new RegExp(`${field}:`), `Backend payload should include ${field}`);
}
assert.match(form, /NAME_MAX = 24/, 'Node name limit should match the controller (24)');

const appJs = read('resources/js/app.js');
assert.match(appJs, /admin-server-launch-root/, 'app.js should look for the launch mount node');
assert.match(appJs, /void initAdminServerLaunch\(\)/, 'app.js should initialise the launch page');

const blade = read('resources/views/admin/servers/launch.blade.php');
assert.match(blade, /id="admin-server-launch-root"/, 'Blade should render the mount node');
assert.match(blade, /admin-server-launch-props/, 'Blade should embed the JSON payload');
assert.match(blade, /@cspNonce/, 'Payload script should carry the CSP nonce');

const css = read('resources/css/admin-server-launch.css');
assert.match(css, /#admin-server-launch-root/, 'Stylesheet should paint the page background');
assert.match(css, /\.sne-modal\s*\{/, 'Stylesheet should style the how-it-works dialog');
assert.doesNotMatch(css, /\.asl-/, 'Old asl- styles should be gone');
