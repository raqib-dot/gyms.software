import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const entryPath = 'resources/js/admin-server-nodes/index.jsx';
const appPath = 'resources/js/admin-server-nodes/ServerNodesApp.jsx';
const cssPath = 'resources/css/admin-server-nodes.css';

assert.ok(existsSync(entryPath), 'Server nodes page should have a React entry');
assert.ok(existsSync(cssPath), 'Server nodes page should have a scoped stylesheet');

const entry = read(entryPath);
assert.match(entry, /export const mountAdminServerNodes/, 'Entry should export the mount function for app.js');
assert.match(entry, /admin-server-nodes-props/, 'Entry should read the blade JSON payload');
assert.match(entry, /reactMounted/, 'Entry should guard against double-mounting');

const app = read(appPath);
assert.match(app, /urls\?\.data/, 'App should poll the payload data URL');
assert.match(app, /document\.visibilityState === 'visible'/, 'Polling should pause while the tab is hidden');
assert.match(app, /AbortController/, 'Refreshes should abort in-flight requests');
assert.match(app, /autoRefresh/, 'App should expose an auto-refresh toggle');
for (const tab of ['overview', 'nodes', 'activity', 'settings']) {
    assert.match(app, new RegExp(`'${tab}'`), `App should render the ${tab} tab`);
}

const appJs = read('resources/js/app.js');
assert.match(appJs, /admin-server-nodes-root/, 'app.js should look for the server nodes mount node');
assert.match(appJs, /void initAdminServerNodes\(\)/, 'app.js should initialise the server nodes page');

const blade = read('resources/views/admin/servers/index.blade.php');
assert.match(blade, /id="admin-server-nodes-root"/, 'Blade should render the mount node');
assert.match(blade, /admin-server-nodes-props/, 'Blade should embed the JSON payload');
assert.match(blade, /@json\(\$serverNodesPayload/, 'Blade should pass the controller payload');

const css = read(cssPath);
assert.match(css, /html\.dark \.admin-server-nodes/, 'Stylesheet should style dark mode');
