// @ts-check
//
// The Renewal switch on the membership page changed only its own badge.
// The server moves the end date and next billing date on every toggle, can
// withdraw a cancellation, and reports when the member has no card or
// Direct Debit, so the metric cards, dates, Actions card, timeline and the
// "No card or Direct Debit on file yet." note all stayed stale until staff
// reloaded by hand. The switch now reloads like every other action on the
// page, and carries the server's message over the reload.

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { createRequire } from 'node:module';

const read = (path) => readFileSync(resolve(path), 'utf8');

const sideCards = read('resources/js/membership-show/components/SideCards.jsx');
const app = read('resources/js/membership-show/MembershipShowApp.jsx');

/** The body of BillingSnapshotCard's toggleAutoRenew handler. */
const toggleBody = () => {
    const start = sideCards.indexOf('const toggleAutoRenew');
    assert.notEqual(start, -1, 'toggleAutoRenew should exist');
    return sideCards.slice(start, sideCards.indexOf('return (', start));
};

/** Load the two reload helpers out of bits.jsx with a fake window. */
const loadHelpers = async (fakeWindow) => {
    const require = createRequire(resolve('package.json'));
    const esbuild = require('esbuild');
    const { code } = await esbuild.transform(read('resources/js/membership-show/components/bits.jsx'), {
        loader: 'jsx',
        format: 'cjs',
    });
    const module = { exports: {} };
    new Function('module', 'exports', 'require', 'window', code)(
        module,
        module.exports,
        (name) => (name === 'react' ? { useEffect() {}, createElement() {} } : require(name)),
        fakeWindow,
    );
    return module.exports;
};

const fakeWindow = (pathname) => {
    const store = new Map();
    const win = {
        reloads: 0,
        location: { pathname, reload: () => { win.reloads += 1; } },
        sessionStorage: {
            getItem: (key) => (store.has(key) ? store.get(key) : null),
            setItem: (key, value) => { store.set(key, String(value)); },
            removeItem: (key) => { store.delete(key); },
        },
    };
    return win;
};

test('a successful auto-renew toggle reloads the page with the server message', () => {
    const body = toggleBody();

    assert.match(body, /postJson\(urls\.autoRenew/, 'the toggle still posts to the auto-renew route');
    assert.match(body, /reloadWithToast\(data\.message/, 'the toggle should reload and carry the server message');
});

test('the page shows the carried message once it has reloaded', () => {
    assert.match(app, /takeReloadToast\(\)/, 'the page should pick the carried message up on load');
});

test('the carried message survives the reload and is shown once', async () => {
    const win = fakeWindow('/memberships/12');
    const { reloadWithToast, takeReloadToast } = await loadHelpers(win);

    reloadWithToast('Cancellation withdrawn. Auto-renew enabled.');

    assert.equal(win.reloads, 1, 'the page reloads');
    assert.equal(takeReloadToast(), 'Cancellation withdrawn. Auto-renew enabled.');
    assert.equal(takeReloadToast(), null, 'the message is not shown a second time');
});

test('a message left by another membership page is dropped, not shown', async () => {
    const win = fakeWindow('/memberships/12');
    const { reloadWithToast, takeReloadToast } = await loadHelpers(win);

    reloadWithToast('Auto-renew enabled.');
    win.location.pathname = '/memberships/13';

    assert.equal(takeReloadToast(), null);
    win.location.pathname = '/memberships/12';
    assert.equal(takeReloadToast(), null, 'and it is gone for good');
});

test('the page still reloads when session storage is unavailable', async () => {
    const win = fakeWindow('/memberships/12');
    win.sessionStorage.setItem = () => { throw new Error('blocked'); };
    win.sessionStorage.getItem = () => { throw new Error('blocked'); };
    const { reloadWithToast, takeReloadToast } = await loadHelpers(win);

    reloadWithToast('Auto-renew enabled.');

    assert.equal(win.reloads, 1);
    assert.equal(takeReloadToast(), null);
});
