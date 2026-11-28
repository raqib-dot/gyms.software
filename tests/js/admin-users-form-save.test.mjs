// The admin Add/Edit User dialog swallowed every failed save (a 422 showed
// nothing) and stayed open after a successful one. After an edit it turned
// into a blank form still titled "Edit User" whose Save Changes button created
// a new account.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const read = (path) => readFileSync(resolve(path), 'utf8');

const axiosFailure = (status, data) => Object.assign(
    new Error(`Request failed with status code ${status}`),
    { name: 'AxiosError', response: { status, data } },
);

const loadApi = async (request) => {
    globalThis.window = { axios: { request } };

    return import('../../resources/js/admin-users/services/adminUsersApi.js');
};

test('a rejected save carries the server validation messages, not the axios status line', async () => {
    const { sendJson } = await loadApi(async () => {
        throw axiosFailure(422, {
            message: 'The gym id field is required. (and 1 more error)',
            errors: {
                gym_id: ['The gym id field is required.'],
                email: ['The email has already been taken.'],
            },
        });
    });

    await assert.rejects(
        sendJson('/api/super-admin/users', 'POST', {}),
        { message: 'The gym id field is required. The email has already been taken.' },
    );
});

test('a rejected request without field errors carries the server message', async () => {
    const { sendJson } = await loadApi(async () => {
        throw axiosFailure(403, { message: 'You cannot delete your own account.' });
    });

    await assert.rejects(
        sendJson('/api/super-admin/users/5', 'DELETE'),
        { message: 'You cannot delete your own account.' },
    );
});

test('a request that never reached the server keeps its own error', async () => {
    const cancelled = Object.assign(new Error('canceled'), { name: 'CanceledError' });
    const { sendJson } = await loadApi(async () => {
        throw cancelled;
    });

    await assert.rejects(sendJson('/api/super-admin/users', 'POST', {}), (error) => error === cancelled);
});

test('the dialog waits for the save and shows why it failed', () => {
    const modal = read('resources/js/admin-users/components/UserFormModal.jsx');

    assert.match(modal, /const submit = async \(event\) => \{/);
    assert.match(modal, /await onUpdate\(user\.id, form\);/);
    assert.match(modal, /await onCreate\(form\);/);
    assert.doesNotMatch(modal, /void on(Create|Update)\(/, 'a failed save is no longer thrown away');
    assert.match(modal, /catch \(requestError\) \{\s*setSaveError\(/);
    assert.match(modal, /\{saveError \? <div className="aus-form-error" role="alert">\{saveError\}<\/div> : null\}/);
});

test('an edit dialog can never fall through to creating a user', () => {
    const modal = read('resources/js/admin-users/components/UserFormModal.jsx');
    const submit = modal.slice(modal.indexOf('const submit = async'), modal.indexOf('return (\n        <div className="aus-modal-backdrop"'));

    assert.match(submit, /if \(mode === 'edit'\) \{\s*if \(!user\?\.id\) \{\s*return;\s*\}\s*await onUpdate\(user\.id, form\);\s*\} else \{\s*await onCreate\(form\);/);
});

test('the dialog closes when the save clears the active user', () => {
    const index = read('resources/js/admin-users/index.jsx');
    const hook = read('resources/js/admin-users/hooks/useAdminUsers.js');

    // createUser and updateUser clear the active user as soon as the server
    // accepts the save. The dialog has to follow that, not a second flag that
    // nothing reset.
    assert.match(index, /const formMode = users\.activeUser\?\.mode \?\? null;/);
    assert.doesNotMatch(index, /setFormMode/);
    assert.match(index, /onClose=\{users\.closeUser\}/);

    for (const save of ['createUser', 'updateUser']) {
        const body = hook.slice(hook.indexOf(`const ${save} = useCallback`), hook.indexOf('), [api, closeUser', hook.indexOf(`const ${save} = useCallback`)));
        assert.ok(body.indexOf('closeUser();') > body.indexOf('await '), `${save} closes the user after the request succeeds`);
        assert.ok(body.indexOf('closeUser();') < body.indexOf('await refresh('), `${save} closes the user before the list reloads`);
    }
});
