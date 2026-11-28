// The All Users, Awaiting Approval and Support Centre pages show error.message
// from their API helpers. The helpers go through window.axios, and an axios
// failure says "Request failed with status code 422" unless the helper reads
// the reason out of the response body. These tests hold that reading in place.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const services = {
    'admin-users': '../../resources/js/admin-users/services/adminUsersApi.js',
    'admin-awaiting-approval': '../../resources/js/admin-awaiting-approval/services/adminApprovalsApi.js',
    'admin-support-centre': '../../resources/js/admin-support-centre/services/supportCentreApi.js',
};

const axiosFailure = (status, data) => Object.assign(new Error(`Request failed with status code ${status}`), {
    name: 'AxiosError',
    response: { status, data },
});

const failWith = (error) => {
    globalThis.window = {
        axios: {
            get: async () => { throw error; },
            request: async () => { throw error; },
        },
    };
};

for (const [page, path] of Object.entries(services)) {
    test(`${page}: a refused action shows the server's message`, async () => {
        const { sendJson } = await import(path);
        failWith(axiosFailure(422, { message: 'You cannot soft delete your own admin account.' }));

        await assert.rejects(
            sendJson('/api/super-admin/users/1', 'DELETE'),
            { message: 'You cannot soft delete your own admin account.' },
        );
    });

    test(`${page}: a validation failure shows the field errors`, async () => {
        const { sendJson } = await import(path);
        failWith(axiosFailure(422, {
            message: 'The given data was invalid.',
            errors: { mode: ['Manual review is required before this signup can be approved.'] },
        }));

        await assert.rejects(
            sendJson('/api/super-admin/approvals/1/approve', 'POST', { mode: 'standard' }),
            { message: 'Manual review is required before this signup can be approved.' },
        );
    });

    test(`${page}: a failed load shows the server's message`, async () => {
        const { getJson } = await import(path);
        failWith(axiosFailure(403, { message: 'Remote tenant accounts are managed on their hosting node.' }));

        await assert.rejects(
            getJson('/api/super-admin/users/1'),
            { message: 'Remote tenant accounts are managed on their hosting node.' },
        );
    });

    test(`${page}: a response with no readable reason keeps the axios message`, async () => {
        const { sendJson } = await import(path);
        failWith(axiosFailure(500, '<html>Server Error</html>'));

        await assert.rejects(
            sendJson('/api/super-admin/users/1', 'DELETE'),
            { message: 'Request failed with status code 500' },
        );
    });

    test(`${page}: a cancelled request is passed on untouched`, async () => {
        const { getJson } = await import(path);
        const cancelled = Object.assign(new Error('canceled'), { name: 'CanceledError', code: 'ERR_CANCELED' });
        failWith(cancelled);

        await assert.rejects(getJson('/api/super-admin/users'), (error) => error === cancelled);
    });
}

test('awaiting approval: a failed bulk action tells the admin why', () => {
    const hook = readFileSync('resources/js/admin-awaiting-approval/hooks/useApprovalQueue.js', 'utf8');

    for (const action of ['approve_ready', 'manual_review']) {
        assert.match(
            hook,
            new RegExp(`bulkApprovalAction\\(api, \\{ action: '${action}'[\\s\\S]{0,400}?catch \\(requestError\\) \\{\\s*showApprovalToast\\(requestError\\.message`),
            `the ${action} bulk action should show the reason when it fails`,
        );
    }
});

// The server answers 200 for a bulk action that skipped every selected user
// and says why in the message. That message must not be a green toast.
test('all users: a bulk action that skipped users is not shown as a success', () => {
    const hook = readFileSync('resources/js/admin-users/hooks/useAdminUsers.js', 'utf8');

    assert.match(
        hook,
        /bulkAdminUserAction\(api,[\s\S]{0,400}?result\.updated_count === 0 \|\| result\.skipped_count > 0;\s*showAdminUsersToast\(result\.message \|\| 'Bulk action completed\.', someNotDone \? 'error' : 'success'\)/,
    );
});
