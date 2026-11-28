// @ts-check
//
// Pairing a handheld reader with the tablet standing next to it.
//
// A BBPOS WisePad 3 has no connection of its own, so Stripe will not take a
// payment command for one: the Terminal SDK inside the Android app is the only
// thing that can reach it, and it will not connect the reader to anything
// until it has been told which Stripe location the gym is. That location is
// known only to this site.
//
// It used to be learned as a side effect of the SDK asking the page for a
// connection token — and the SDK only asks once a connect has started, which
// could not start without the location. So a gym that added a handheld by
// serial number watched the row say "Not paired yet" for ever, while the
// tablet found the reader over Bluetooth and refused it every 45 seconds with
// nothing said to anybody.
//
// These tests hold the way out of that circle: the page hands the location
// over before the first attempt. The shape matters as much as the fact —
// deliverConnectionToken with an empty request id is understood by the APKs
// already installed in gyms, so this reaches a reader that is sitting on a
// counter today rather than one that gets a new app first.

import test from 'node:test';
import assert from 'node:assert/strict';

/** A tablet: the Android bridge, plus the bits of window the module uses. */
function tabletWithApp({ status = {}, pairAnswer = { ok: true } } = {}) {
    const calls = { delivered: [], paired: [], discovery: 0, told: [] };

    const app = {
        isSupported: () => true,
        collectTerminalPayment: () => '{"ok":true}',
        cancelTerminalPayment: () => {},
        startTerminalDiscovery: () => {
            calls.discovery += 1;
            return '{"ok":true}';
        },
        getTerminalReaderStatus: () => JSON.stringify({
            supported: true,
            connected: false,
            serial_number: '',
            connecting: false,
            update_in_progress: false,
            blocker: 'ready',
            ...status,
        }),
        connectTerminalReader: (json) => {
            calls.paired.push(JSON.parse(json));
            return JSON.stringify(pairAnswer);
        },
        deliverConnectionToken: (requestId, secret, locationId, error) => {
            calls.delivered.push({ requestId, secret, locationId, error });
        },
        deliverPairedReader: (serial) => {
            calls.told.push(serial);
        },
    };

    const timers = [];
    globalThis.window = {
        GymCardReader: app,
        addEventListener: () => {},
        removeEventListener: () => {},
        setTimeout: (fn) => {
            timers.push(fn);
            return timers.length;
        },
        setInterval: () => 0,
        clearTimeout: () => {},
        clearInterval: () => {},
    };

    return { calls, runFirstCheck: () => timers.forEach((fn) => fn()) };
}

/** Let the primer's promise settle before looking at what it did. */
const settle = () => new Promise((resolve) => setImmediate(resolve));

const { installCardReaderBridge, keepCardReaderPaired, forgetCardReader, resumeCardReaderPairing } =
    await import('../../resources/js/card-reader/native.js');

test('the tablet is told the gym location before it is asked to pair', async () => {
    const { calls, runFirstCheck } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: 'tml_iron_paradise' }),
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370', label: 'Front desk' });
    await settle();

    // Handed over with no request id: the app takes the location and drops the
    // token, because nothing inside it is waiting for one. That is exactly how
    // the published app already behaves, which is what makes this reach the
    // readers in gyms now rather than after a new APK.
    assert.deepEqual(calls.delivered, [{
        requestId: '',
        secret: '',
        locationId: 'tml_iron_paradise',
        error: '',
    }]);

    // And paired as soon as it lands, rather than waiting out the 45 second
    // retry while somebody stands there watching nothing happen.
    assert.deepEqual(calls.paired[0], { serial_number: 'WPC323225002370', label: 'Front desk' });

    runFirstCheck();
    assert.ok(calls.paired.every((p) => p.serial_number === 'WPC323225002370'));
});

test('a gym with no reader location yet is not told an empty one', async () => {
    const { calls } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: '', error: 'No address yet.' }),
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    await settle();

    // An empty location would overwrite nothing and teach the app nothing, and
    // the app treats a blank one as "still don't know" anyway.
    assert.deepEqual(calls.delivered, []);
});

test('a site that cannot be reached for a location does not stop the pairing', async () => {
    const { calls, runFirstCheck } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => {
            throw new Error('offline');
        },
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    await settle();
    runFirstCheck();

    // The tablet may already know the location from an earlier page, so the
    // attempt still goes in. The app says why if it does not.
    assert.equal(calls.delivered.length, 0);
    assert.ok(calls.paired.length >= 1);
    assert.equal(calls.paired[0].serial_number, 'WPC323225002370');
});

test('a tablet with no Bluetooth radio is not asked every 45 seconds for ever', () => {
    const { calls, runFirstCheck } = tabletWithApp({
        status: { blocker: 'no_bluetooth_hardware' },
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    runFirstCheck();

    assert.deepEqual(calls.paired, []);
});

test('the reader already connected is left alone', () => {
    const { calls, runFirstCheck } = tabletWithApp({
        status: { connected: true, serial_number: 'WPC323225002370' },
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    runFirstCheck();

    assert.deepEqual(calls.paired, []);
});

test('a pairing already under way is not interrupted by another scan', () => {
    // Starting a fresh Bluetooth scan cancels the one in flight, and a first
    // pairing spends up to twenty-five minutes installing firmware on the
    // reader. Asking again during that is how a pairing never finishes.
    const connecting = tabletWithApp({ status: { connecting: true } });
    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    connecting.runFirstCheck();
    assert.deepEqual(connecting.calls.paired, []);

    const updating = tabletWithApp({ status: { update_in_progress: true } });
    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    updating.runFirstCheck();
    assert.deepEqual(updating.calls.paired, []);
});

test('a terminal with no handheld assigned buys no token and pairs nothing', async () => {
    const { calls } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: 'tml_iron_paradise' }),
    });

    // A till with a countertop reader, or none at all. Priming here would buy
    // a connection token on every page load for nothing. The app is still told
    // it holds nothing — see the removal test below — but that costs no call
    // to the site.
    keepCardReaderPaired({ serialNumber: '' });
    await settle();

    assert.deepEqual(calls.delivered, []);
    assert.deepEqual(calls.paired, []);
});

test('letting a reader go stops this till taking it straight back', () => {
    // A handheld works with one terminal at a time, and while this one holds
    // it the reader stops advertising — so a sign-in kiosk assigned the same
    // reader cannot even see it. Moving it means telling this tablet to let go,
    // and the 45-second retry must not undo that a minute later.
    const { calls, runFirstCheck } = tabletWithApp({
        status: { connected: true, serial_number: 'WPC323225002370' },
    });
    calls.forgotten = 0;
    window.GymCardReader.forgetTerminalReader = () => {
        calls.forgotten += 1;
        return '{"ok":true}';
    };

    keepCardReaderPaired({ serialNumber: 'WPC323225002370' });

    const answer = forgetCardReader();
    assert.equal(answer.ok, true);
    assert.equal(calls.forgotten, 1);

    // The terminal is still assigned this reader, so without the pause the
    // next tick would pair it again.
    window.GymCardReader.getTerminalReaderStatus = () => JSON.stringify({
        supported: true, connected: false, serial_number: '',
        connecting: false, update_in_progress: false, blocker: 'ready',
    });
    runFirstCheck();
    assert.deepEqual(calls.paired, []);

    resumeCardReaderPairing();
    runFirstCheck();
    assert.equal(calls.paired.length, 1);
});

test('a till taking a payment is not made to drop its reader', () => {
    const { calls } = tabletWithApp({ status: { connected: true, serial_number: 'WPC323225002370' } });
    window.GymCardReader.forgetTerminalReader = () =>
        '{"ok":false,"message":"This till is taking a payment. Let it finish before letting the reader go."}';

    const answer = forgetCardReader();

    assert.equal(answer.ok, false);
    assert.match(answer.message, /taking a payment/);

    // A refused disconnect must not pause pairing — the reader is still ours.
    resumeCardReaderPairing();
    assert.deepEqual(calls.paired, []);
});

test('an older app without a disconnect says so instead of throwing', () => {
    tabletWithApp({ status: { connected: true } });
    delete window.GymCardReader.forgetTerminalReader;

    const answer = forgetCardReader();

    assert.equal(answer.ok, false);
    assert.match(answer.message, /Update the kiosk app/);
    resumeCardReaderPairing();
});

test('a browser with no app behind it does nothing at all', async () => {
    globalThis.window = {
        addEventListener: () => {},
        removeEventListener: () => {},
        setTimeout: () => 0,
        setInterval: () => 0,
        clearTimeout: () => {},
        clearInterval: () => {},
    };

    let asked = false;
    const teardown = installCardReaderBridge({
        fetchToken: async () => {
            asked = true;
            return { secret: 's', location_id: 'l' };
        },
    });

    const stop = keepCardReaderPaired({ serialNumber: 'WPC323225002370' });
    await settle();

    assert.equal(asked, false);
    assert.equal(typeof teardown, 'function');
    assert.equal(typeof stop, 'function');
});

test('the tablet is told which reader this terminal has been given', async () => {
    const { calls } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: 'tml_iron_paradise' }),
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370', label: 'Front desk' });
    await settle();

    assert.deepEqual(calls.told, ['WPC323225002370']);
});

test('a terminal with its reader removed tells the tablet to hold nothing', async () => {
    // The reported fault: the gym took the reader off this terminal in
    // Settings and the tablet kept connecting to it anyway. The tablet
    // remembers the pairing itself, so silence left it holding the reader —
    // it has to be told the answer is now "none".
    const { calls, runFirstCheck } = tabletWithApp();

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: 'tml_iron_paradise' }),
    });

    keepCardReaderPaired({ serialNumber: '' });
    await settle();
    runFirstCheck();

    assert.deepEqual(calls.told, ['']);

    // And nothing is pushed at the reader, because there is nothing to pair.
    assert.deepEqual(calls.paired, []);
});

test('an app built before this was asked about carries on as it did', async () => {
    // Older APKs have no deliverPairedReader. Calling it must not throw and
    // take the pairing down with it.
    const { calls } = tabletWithApp();
    delete globalThis.window.GymCardReader.deliverPairedReader;

    installCardReaderBridge({
        fetchToken: async () => ({ secret: 'pst_test_secret', location_id: 'tml_iron_paradise' }),
    });

    keepCardReaderPaired({ serialNumber: 'WPC323225002370', label: 'Front desk' });
    await settle();

    assert.deepEqual(calls.told, []);
    assert.deepEqual(calls.paired[0], { serial_number: 'WPC323225002370', label: 'Front desk' });
});
