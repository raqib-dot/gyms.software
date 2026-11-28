import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const read = (path) => readFileSync(resolve(path), 'utf8');

test('activity blade mounts the React entry with a CSP-nonced payload', () => {
    const blade = read('resources/views/dashboard/activity.blade.php');
    assert.match(blade, /id="dashboard-activity-root"/, 'Blade should render the React mount node');
    assert.match(blade, /@cspNonce/, 'Payload script must carry the CSP nonce');
    assert.match(blade, /id="dashboard-activity-props"/, 'Payload script id should match the entry reader');
    assert.match(blade, /@vite\('resources\/js\/dashboard-activity\/index\.jsx'\)/, 'Blade should push the Vite entry');
    assert.match(blade, /<noscript>/, 'Blade should keep a noscript fallback');
});

test('vite registers the dashboard-activity entry', () => {
    const vite = read('vite.config.js');
    assert.match(vite, /resources\/js\/dashboard-activity\/index\.jsx/, 'Entry must be listed in vite.config.js');
});

test('entry guards against double-mounting and parses the blade payload', () => {
    const entry = read('resources/js/dashboard-activity/index.jsx');
    assert.match(entry, /dataset\.reactMounted/, 'Entry should use the reactMounted sentinel');
    assert.match(entry, /dashboard-activity-props/, 'Entry should read the blade payload script');
});

test('app refetches live data and aborts stale requests', () => {
    const app = read('resources/js/dashboard-activity/ActivityApp.jsx');
    assert.match(app, /AbortController/, 'Refetches should abort in-flight requests');
    assert.match(app, /history\.replaceState/, 'Filters should sync to the URL');
    assert.match(app, /setInterval/, 'Page should silently refresh to stay current');
    assert.match(app, /visibilityState === 'visible'/, 'Silent refresh should pause in background tabs');
    assert.doesNotMatch(app, /window\.confirm\(/, 'No window.confirm for actions');
});

test('routes expose data and export endpoints for the page', () => {
    const routes = read('routes/web.php');
    assert.match(routes, /dashboard\/activity\/data/, 'JSON data route must exist');
    assert.match(routes, /dashboard\/activity\/export/, 'CSV export route must exist');
});
