import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const panel = read('resources/js/reach-editor/components/layout/ToolboxPanel.vue');
const bootstrap = read('app/Services/ReachEditor/EditorBootstrap.php');
const routes = read('routes/web.php');

// The site has no endpoint that stores a row: saved-rows is GET only, and the
// editor is told so through the saved_rows capability.
assert.doesNotMatch(routes, /Route::post\('\/saved-rows'/, 'This test assumes the site has no POST saved-rows route');
assert.match(bootstrap, /'saved_rows'\s*=>\s*false/, 'The editor bootstrap should report saved_rows as off');

assert.match(
    panel,
    /const canUseSavedRows = computed\(\(\) => workspaceStore\.hasCapability\('saved_rows'\)\);/,
    'The toolbox should read the saved_rows capability'
);

const template = panel.slice(panel.indexOf('<template>'), panel.indexOf('<script'));
const gateStart = template.indexOf('<template v-if="canUseSavedRows">');
assert.notEqual(gateStart, -1, 'The row library should only render when saved_rows is on');

const gateEnd = template.indexOf("<template v-else-if=\"uiStore.activeToolboxTab === 'stock'\">");
const gated = template.slice(gateStart, gateEnd);
const ungated = template.slice(0, gateStart);

for (const text of ['Row Library', 'Save Snapshot', 'Save Synced', 'Saved Rows', 'insertSavedRow(row)']) {
    assert.ok(gated.includes(text), `"${text}" should sit inside the saved_rows gate`);
    assert.ok(!ungated.includes(text), `"${text}" should not render outside the saved_rows gate`);
}

// Adding a plain row needs no library, so it stays.
assert.ok(ungated.includes('designStore.addRow()'), 'Add Row should stay available without saved_rows');
