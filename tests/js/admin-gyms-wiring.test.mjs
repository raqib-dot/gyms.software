import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const apiPath = 'resources/js/admin-gyms/services/adminGymsApi.js';
assert.equal(existsSync(apiPath), true, 'Admin gyms should expose a shared API service layer');

const api = read(apiPath);
const edit = read('resources/js/admin-gym-edit/index.jsx');
const list = read('resources/js/admin-gyms/index.jsx');
const modal = read('resources/js/admin-shared/MagicSsoModal.jsx');

for (const exportName of ['requestJson', 'fetchAdminPayload', 'updateGym', 'deleteGym', 'generateMagicSso']) {
    assert.match(api, new RegExp(`export\\s+(async\\s+)?function\\s+${exportName}`), `${exportName} should be exported by the API layer`);
}

assert.match(modal, /generateMagicSso\(/, 'Magic SSO modal should generate the real token URL when opened');
assert.match(modal, /isLoading/, 'Magic SSO modal should expose loading state while generating token');
assert.match(modal, /error/, 'Magic SSO modal should expose token generation errors');
assert.doesNotMatch(modal, /console\.log|console\.debug/, 'Magic SSO modal must not log sensitive token data');

assert.match(edit, /updateGym\(/, 'Edit gym page should save through the API service');
assert.match(edit, /deleteGym\(/, 'Edit gym page should delete through the API service');
assert.match(edit, /beforeunload/, 'Edit gym page should warn before leaving with unsaved changes');
assert.match(edit, /function ConfirmDialog/, 'Edit gym page should use an accessible confirmation dialog');
assert.match(edit, /const isDirty/, 'Edit gym page should track dirty state');
assert.match(edit, /validateGymForm/, 'Edit gym page should validate before saving');
assert.doesNotMatch(edit, /window\.confirm\(/, 'Edit gym page should not use window.confirm for destructive actions');

assert.match(list, /<button[\s\S]{0,250}disabled[\s\S]{0,250}Saved Views/, 'Saved Views must be visibly disabled when no backend exists');
assert.match(list, /openMagicSso\(gym\)/, 'All Gyms row SSO action should open the Magic SSO modal for that gym');
