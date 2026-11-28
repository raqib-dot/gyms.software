// @ts-check
//
// A web page cannot search a network, so finding printers is the till app's
// job (window.GymPosPrinter.scanForPrinters). These check the page only
// offers the search on a till that has it, passes on the printers already set
// up so they are left alone, and hears what was found.

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    hasPrinterAdopt,
    hasPrinterCheck,
    hasPrinterScan,
    nativeAdoptPrinter,
    nativeCheckPrinters,
    nativeScanForPrinters,
    onNativePrinterAdopt,
    onNativePrinterScan,
    onNativePrinterStatus,
} from '../../resources/js/pos-register/util/nativeBridge.js';
import { createDeviceHubSlice, suggestedPrinterName } from '../../resources/js/pos-register/store/slices/deviceHub.slice.js';

function withWindow(win, run) {
    const before = globalThis.window;
    globalThis.window = win;
    try {
        return run();
    } finally {
        globalThis.window = before;
    }
}

/** The slice on a store small enough to read: `set` runs the recipe on the state in place. */
function hubWith(printers) {
    const state = { deviceHub: null };
    const get = () => state;
    const set = (recipe) => { recipe(state); };
    state.deviceHub = createDeviceHubSlice(set, get, null);
    state.deviceHub.printers = printers;
    return state;
}

test('a browser, or a till app from before the search, is not offered it', () => {
    withWindow({}, () => {
        assert.equal(hasPrinterScan(), false);
        assert.deepEqual(nativeScanForPrinters({ skip: [] }), { ok: false, error: 'unsupported' });
    });

    withWindow({ GymPosPrinter: { printLocalJob: () => '{"ok":true}' } }, () => {
        assert.equal(hasPrinterScan(), false);
    });
});

test('the search leaves the printers already set up alone', () => {
    const asked = [];
    const win = { GymPosPrinter: { scanForPrinters: (json) => { asked.push(JSON.parse(json)); return '{"ok":true}'; } } };
    const state = hubWith([
        { id: 1, name: 'Counter printer', address: '192.168.1.50' },
        { id: 2, name: 'Old Bluetooth one', address: '' },
    ]);

    withWindow(win, () => {
        assert.equal(hasPrinterScan(), true);
        state.deviceHub.scanForPrinters();
        // Pressed again while it is running: one search, not two.
        state.deviceHub.scanForPrinters();
    });

    assert.deepEqual(asked, [{ skip: ['192.168.1.50'] }]);
    assert.equal(state.deviceHub.scan.state, 'running');
    state.deviceHub.closeScan();
});

test('what the till app found is listed under a name somebody can change', () => {
    const win = { GymPosPrinter: { scanForPrinters: () => '{"ok":true}' } };
    const state = hubWith([]);

    withWindow(win, () => state.deviceHub.scanForPrinters());
    state.deviceHub.handlePrinterScan({
        status: 'done',
        subnets: ['192.168.1'],
        printers: [
            { host: '192.168.1.60', port: 9100, address: '192.168.1.60', make: 'Star', model: 'TSP143' },
            { host: '192.168.1.61', port: 9101, address: '192.168.1.61:9101', make: '', model: '' },
            { host: '', port: 0, address: '' },
        ],
    });

    assert.equal(state.deviceHub.scan.state, 'done');
    assert.deepEqual(state.deviceHub.scan.printers, [
        { address: '192.168.1.60', host: '192.168.1.60', name: 'Star TSP143', network: null, foreign: false },
        { address: '192.168.1.61:9101', host: '192.168.1.61', name: 'Receipt printer', network: null, foreign: false },
    ]);

    assert.equal(suggestedPrinterName({ make: 'Star', model: 'Star' }), 'Star');
    assert.equal(suggestedPrinterName({ make: '', model: 'TSP654' }), 'TSP654');
});

test('a tablet on no network, or a search that never answers, says so plainly', () => {
    const state = hubWith([]);

    withWindow({ GymPosPrinter: { scanForPrinters: () => '{"ok":false,"error":"no_network"}' } }, () => {
        state.deviceHub.scanForPrinters();
    });
    assert.equal(state.deviceHub.scan.state, 'idle');
    assert.equal(state.deviceHub.scan.error, 'This tablet is not on a network. Connect it to the Wi-Fi the printer is on and try again.');

    state.deviceHub.handlePrinterScan({ status: 'failed', error: 'exception' });
    assert.equal(state.deviceHub.scan.error, 'The search did not finish. Try again.');
});

test('the page hears the search result as a window event', () => {
    const listeners = {};
    const win = { addEventListener: (name, fn) => { listeners[name] = fn; } };
    const heard = [];

    withWindow(win, () => {
        onNativePrinterScan((detail) => heard.push(detail));
        listeners['gym-pos-printer-scan']({ detail: { status: 'done', printers: [] } });
    });

    assert.deepEqual(heard, [{ status: 'done', printers: [] }]);
});

test('a printer still on its factory network is listed as one to move, and moving it gives it a row at its new address', () => {
    const asked = [];
    const win = {
        GymPosPrinter: {
            scanForPrinters: () => '{"ok":true}',
            adoptPrinter: (json) => { asked.push(JSON.parse(json)); return '{"ok":true}'; },
        },
    };
    const state = hubWith([{ id: 1, name: 'Counter printer', address: '192.168.1.50' }]);
    state.bootstrap = { config: { registerId: 7 } };
    state.ui = { toast: () => {} };

    withWindow(win, () => {
        assert.equal(hasPrinterAdopt(), true);
        state.deviceHub.handlePrinterScan({
            status: 'done',
            subnets: ['192.168.1'],
            factory_subnets: ['192.168.123', '192.168.192', '192.168.0'],
            printers: [
                { host: '192.168.123.100', port: 9100, address: '192.168.123.100', network: '192.168.123', make: '', model: '' },
                { host: '192.168.1.60', port: 9100, address: '192.168.1.60', network: null, make: 'Star', model: 'TSP143' },
            ],
        });

        const rows = state.deviceHub.scan.printers;
        assert.deepEqual(rows.map((r) => [r.address, r.foreign, r.network]), [
            ['192.168.123.100', true, '192.168.123'],
            ['192.168.1.60', false, null],
        ]);
        assert.deepEqual(state.deviceHub.scan.factorySubnets, ['192.168.123', '192.168.192', '192.168.0']);

        state.deviceHub.adoptFoundPrinter('192.168.123.100');
        assert.deepEqual(asked, [{ host: '192.168.123.100', skip: ['192.168.1.50', '192.168.1.60'] }]);
        assert.equal(state.deviceHub.adopt.state, 'running');
        assert.equal(state.deviceHub.adopt.host, '192.168.123.100');

        // Pressed again while it is moving: nothing more is asked.
        state.deviceHub.adoptFoundPrinter('192.168.123.100');
        assert.equal(asked.length, 1);

        state.deviceHub.handlePrinterAdopt({ status: 'done', host: '192.168.1.57', port: 9100, address: '192.168.1.57', make: '', model: '' });
        assert.equal(state.deviceHub.adopt.state, 'idle');
        assert.equal(state.deviceHub.adopt.error, null);
        assert.deepEqual(state.deviceHub.scan.printers.map((r) => [r.address, r.foreign]), [
            ['192.168.1.60', false],
            ['192.168.1.57', false],
        ]);
    });
});

test('a printer that cannot be moved says why, in words', () => {
    const win = { GymPosPrinter: { scanForPrinters: () => '{"ok":true}', adoptPrinter: () => '{"ok":true}' } };
    const state = hubWith([]);
    state.ui = { toast: () => {} };

    withWindow(win, () => {
        state.deviceHub.adoptFoundPrinter('192.168.123.100');
        state.deviceHub.handlePrinterAdopt({ status: 'failed', error: 'unsupported_printer' });
        assert.equal(state.deviceHub.adopt.state, 'idle');
        assert.match(state.deviceHub.adopt.error, /settings page/);

        state.deviceHub.adoptFoundPrinter('192.168.123.100');
        state.deviceHub.handlePrinterAdopt({ status: 'failed', error: 'no_root' });
        assert.match(state.deviceHub.adopt.error, /cannot reach printers on other networks/);
    });

    // A till app from before the move: the page does not offer it.
    withWindow({ GymPosPrinter: { scanForPrinters: () => '{"ok":true}' } }, () => {
        assert.equal(hasPrinterAdopt(), false);
        assert.deepEqual(nativeAdoptPrinter({ host: '192.168.123.100' }), { ok: false, error: 'unsupported' });
    });
});

test('the connectivity check asks about the network printers only and marks each online or offline', () => {
    const asked = [];
    const win = { GymPosPrinter: { checkPrinters: (json) => { asked.push(JSON.parse(json)); return '{"ok":true}'; } } };
    const state = hubWith([
        { id: 1, name: 'Counter printer', address: '192.168.1.90', connection_type: 'network' },
        { id: 2, name: 'Office HP', address: '192.168.1.195', connection_type: 'network' },
        { id: 3, name: 'Handheld', address: '00:11:22:33:44:55', connection_type: 'bluetooth' },
    ]);

    withWindow(win, () => {
        assert.equal(hasPrinterCheck(), true);
        state.deviceHub.checkPrinters();
        assert.deepEqual(asked, [{ addresses: ['192.168.1.90', '192.168.1.195'] }]);

        state.deviceHub.handlePrinterStatus({
            status: 'done',
            printers: [{ address: '192.168.1.90', online: true }, { address: '192.168.1.195', online: false }],
        });
        assert.deepEqual(state.deviceHub.reachability, { '192.168.1.90': true, '192.168.1.195': false });
        assert.ok(state.deviceHub.reachabilityCheckedAt > 0);
    });

    // A browser till cannot check, and does not try.
    withWindow({}, () => {
        assert.equal(hasPrinterCheck(), false);
        assert.deepEqual(nativeCheckPrinters(['192.168.1.90']), { ok: false, error: 'unsupported' });
        state.deviceHub.checkPrinters();
        assert.equal(asked.length, 1);
    });
});

test('the page hears the move and the connectivity check as window events', () => {
    const listeners = {};
    const win = {
        addEventListener: (name, fn) => { listeners[name] = fn; },
    };
    const heard = { adopt: null, status: null };

    withWindow(win, () => {
        onNativePrinterAdopt((detail) => { heard.adopt = detail; });
        onNativePrinterStatus((detail) => { heard.status = detail; });
        listeners['gym-pos-printer-adopt']({ detail: { status: 'done', address: '192.168.1.57' } });
        listeners['gym-pos-printer-status']({ detail: { status: 'done', printers: [] } });
    });

    assert.deepEqual(heard.adopt, { status: 'done', address: '192.168.1.57' });
    assert.deepEqual(heard.status, { status: 'done', printers: [] });
});
