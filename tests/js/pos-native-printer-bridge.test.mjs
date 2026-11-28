// @ts-check
//
// The till page cannot reach a receipt printer, so it hands printing to the
// tablet app. On the gym till the card reader already answers to
// AndroidPosBridgeNative, and printing answers to GymPosPrinter beside it.
// These check the page finds the right one, and takes "no" for an answer.

import test from 'node:test';
import assert from 'node:assert/strict';

import {
    hasLocalPrint,
    hasNativeTerminal,
    nativeOpenCashDrawer,
    nativePrintLocalJob,
    nativeSetReceiptPrinter,
} from '../../resources/js/pos-register/util/nativeBridge.js';
import { composeTestPageJob } from '../../resources/js/pos-register/services/receiptComposer.js';

function withWindow(win, run) {
    const before = globalThis.window;
    globalThis.window = win;
    try {
        return run();
    } finally {
        globalThis.window = before;
    }
}

test('a browser with no till app prints nothing and says so', () => {
    withWindow({}, () => {
        assert.equal(hasLocalPrint(), false);
        assert.equal(nativePrintLocalJob({ html: '<p>x</p>' }), false);
        assert.equal(nativeOpenCashDrawer({ source: 'manual' }), false);
        assert.equal(nativeSetReceiptPrinter({ name: 'Counter printer' }), false);
    });
});

test('printing goes to the printer bridge and the card reader stays where it was', () => {
    const printed = [];
    const win = {
        AndroidPosBridgeNative: { collectTerminalPayment: () => '{"ok":true}' },
        GymPosPrinter: {
            printLocalJob: (json) => { printed.push(JSON.parse(json)); return '{"ok":true,"id":"loc_1","deduped":false}'; },
            openCashDrawer: () => '{"ok":true}',
            setReceiptPrinter: (json) => { printed.push(JSON.parse(json)); },
        },
    };

    withWindow(win, () => {
        assert.equal(hasNativeTerminal(), true);
        assert.equal(hasLocalPrint(), true);
        assert.equal(nativePrintLocalJob({ html: '<p>x</p>', paper: 80 }), true);
        assert.equal(nativeOpenCashDrawer({ source: 'manual' }), true);
        assert.equal(nativeSetReceiptPrinter(null), true);
    });

    assert.deepEqual(printed, [{ html: '<p>x</p>', paper: 80 }, null]);
});

test('a till with no printer chosen refuses, so the page can do something else', () => {
    const win = {
        GymPosPrinter: {
            printLocalJob: () => '{"ok":false,"error":"no_printer_configured"}',
            openCashDrawer: () => '{"ok":false,"error":"no_printer_configured"}',
        },
    };

    withWindow(win, () => {
        assert.equal(nativePrintLocalJob({ html: '<p>x</p>' }), false);
        assert.equal(nativeOpenCashDrawer({ source: 'manual' }), false);
    });
});

test('a test page names the printer it was asked for and is never a duplicate', () => {
    const printer = { name: 'Counter printer', address: '192.168.1.50', paper_size: '58mm' };
    const lines = ['Iron <Paradise>', 'Test page', '', 'Till: Front desk'];

    const first = composeTestPageJob({ printer, lines });
    const second = composeTestPageJob({ printer, lines });

    assert.equal(first.job_type, 'test');
    assert.equal(first.printer_address, '192.168.1.50');
    assert.equal(first.printer_name, 'Counter printer');
    assert.equal(first.paper, 58);
    assert.equal(first.width_px, 384);
    assert.deepEqual(first.payload.lines, ['Iron <Paradise>', 'Test page', 'Till: Front desk']);
    assert.match(first.html, /Iron &lt;Paradise&gt;/);
    assert.notEqual(first.dedup_key, second.dedup_key);
});
