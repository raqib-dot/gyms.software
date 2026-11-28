import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const entryPath = 'resources/js/admin-server-node-create/index.jsx';
const appPath = 'resources/js/admin-server-node-create/ServerNodeCreateApp.jsx';

assert.ok(existsSync(entryPath), 'Register node page should have a React entry');

const entry = read(entryPath);
assert.match(entry, /export const mountAdminServerNodeCreate/, 'Entry should export the mount function for app.js');
assert.match(entry, /admin-server-node-create-props/, 'Entry should read the blade JSON payload');
assert.match(entry, /reactMounted/, 'Entry should guard against double-mounting');
assert.match(entry, /admin-server-node-edit\.css/, 'Register page should reuse the edit page stylesheet');

const app = read(appPath);
assert.match(app, /urls\.store/, 'App should POST to the store URL from the payload');
assert.match(app, /requireUuid: true/, 'App should require a cluster ID before submitting');
assert.match(app, /response\?\.redirect/, 'App should follow the redirect returned by store()');
assert.match(app, /urls\.launchCreate/, 'App should link to the automated launch flow');
for (const component of ['NodeInformationCard', 'OperationalSettingsCard', 'AdvancedConfigCard', 'FooterBar', 'SetupNotesCard']) {
    assert.match(app, new RegExp(`<${component}\\b`), `App should render ${component}`);
}
assert.match(app, /mode="create"/, 'Shared cards should be rendered in create mode');
assert.ok(existsSync('resources/js/admin-server-node-create/components/SetupNotesCard.jsx'), 'SetupNotesCard should exist');

const shared = read('resources/js/admin-server-node-edit/form.js');
assert.match(shared, /export const validateForm/, 'Edit and create pages should share form validation');
assert.match(read('resources/js/admin-server-node-edit/ServerNodeEditApp.jsx'), /from '\.\/form'/, 'Edit app should use the shared form module');

const nodeCard = read('resources/js/admin-server-node-edit/components/NodeInformationCard.jsx');
assert.match(nodeCard, /name="uuid"/, 'Node card should expose an editable cluster ID in create mode');
assert.match(nodeCard, /randomUUID/, 'Node card should be able to generate a new cluster ID');

const appJs = read('resources/js/app.js');
assert.match(appJs, /admin-server-node-create-root/, 'app.js should look for the register node mount node');
assert.match(appJs, /void initAdminServerNodeCreate\(\)/, 'app.js should initialise the register node page');

const blade = read('resources/views/admin/servers/create.blade.php');
assert.match(blade, /id="admin-server-node-create-root"/, 'Blade should render the mount node');
assert.match(blade, /admin-server-node-create-props/, 'Blade should embed the JSON payload');
assert.match(blade, /@json\(\$serverNodeCreatePayload/, 'Blade should pass the controller payload');
assert.match(blade, /@cspNonce/, 'Payload script should carry the CSP nonce');

const css = read('resources/css/admin-server-node-edit.css');
assert.match(css, /#admin-server-node-create-root/, 'Stylesheet should paint the page background for the register page too');
assert.match(css, /\.sne-steps\s*\{/, 'Stylesheet should style the next-steps list');
