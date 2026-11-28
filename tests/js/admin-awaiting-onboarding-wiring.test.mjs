import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';

const read = (path) => readFileSync(path, 'utf8');

const hookPath = 'resources/js/admin-awaiting-onboarding/hooks/useAwaitingOnboarding.js';
const servicePath = 'resources/js/admin-awaiting-onboarding/services/awaitingOnboardingApi.js';

assert.ok(existsSync(hookPath), 'Awaiting onboarding page should have a dedicated data hook');
assert.ok(existsSync(servicePath), 'Awaiting onboarding page should have a dedicated API service');

const hook = read(hookPath);
const service = read(servicePath);
const page = read('resources/js/admin-awaiting-onboarding/index.jsx');

for (const exportName of [
    'useAwaitingOnboarding',
    'showAwaitingOnboardingToast',
]) {
    assert.match(hook, new RegExp(`export .*${exportName}`), `${exportName} should be exported`);
}

for (const token of [
    'setSearch',
    'setStatus',
    'setSort',
    'setDateRange',
    'setPage',
    'setPerPage',
    'runAction',
    'selectedIds',
    'toggleGym',
    'toggleAllGyms',
    'window.setTimeout(() => refresh(nextFilters), 300)',
    'syncAwaitingOnboardingUrl',
]) {
    assert.match(hook, new RegExp(token.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')), `Hook should include ${token}`);
}

for (const exportName of [
    'fetchAwaitingOnboarding',
    'downloadAwaitingOnboardingExport',
    'sendAwaitingOnboardingAction',
    'syncAwaitingOnboardingUrl',
]) {
    assert.match(service, new RegExp(`export .*${exportName}`), `${exportName} should be exported`);
}

assert.match(service, /\/api\/super-admin\/gyms\/awaiting-onboarding/, 'Service should follow existing super-admin API prefix');
assert.match(page, /useAwaitingOnboarding\(payload\)/, 'Page should use the data hook');
assert.match(page, /MagicSsoModal/, 'Row Magic SSO should use the shared modal');
assert.match(page, /ConfirmationModal/, 'Mass and go-live actions should use confirmations');

const activityUrl = hook.match(/emptyMessage: 'No recent onboarding activity\.',\s*url: '([^']+)'/)?.[1];
assert.equal(activityUrl, '/super-admin/activity', 'View all activity should link to the activity route that exists');
assert.match(
    read('routes/web.php'),
    /prefix\('super-admin'\)[\s\S]*Route::get\('\/activity',[^\n]*name\('activity\.index'\)/,
    'The super-admin activity route should exist',
);
