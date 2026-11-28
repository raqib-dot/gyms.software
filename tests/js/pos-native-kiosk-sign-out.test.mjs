// @ts-check
//
// On the tablet app, Sign out on the till sends the tablet back to its
// three-word pairing screen. The page asks the app for that through
// window.GymKioskApp; a plain browser has no such thing and signs out the
// ordinary way.

import test from 'node:test';
import assert from 'node:assert/strict';

import { hasKioskSignOut, nativeSignOutKiosk } from '../../resources/js/pos-register/util/nativeBridge.js';

function withWindow(win, run) {
    const before = globalThis.window;
    globalThis.window = win;
    try {
        return run();
    } finally {
        globalThis.window = before;
    }
}

test('a browser with no tablet app cannot be sent back to pairing', () => {
    withWindow({}, () => {
        assert.equal(hasKioskSignOut(), false);
        assert.equal(nativeSignOutKiosk(), false);
    });
});

test('an app from before the bridge had signOut is treated like a browser', () => {
    withWindow({ GymKioskApp: {} }, () => {
        assert.equal(hasKioskSignOut(), false);
        assert.equal(nativeSignOutKiosk(), false);
    });
});

test('the tablet app is asked to sign out', () => {
    let asked = 0;
    withWindow({ GymKioskApp: { signOut: () => { asked += 1; return '{"ok":true}'; } } }, () => {
        assert.equal(hasKioskSignOut(), true);
        assert.equal(nativeSignOutKiosk(), true);
    });
    assert.equal(asked, 1);
});

test('an app that throws is reported as not having signed out', () => {
    withWindow({ GymKioskApp: { signOut: () => { throw new Error('gone'); } } }, () => {
        assert.equal(nativeSignOutKiosk(), false);
    });
});
