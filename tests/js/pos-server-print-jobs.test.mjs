// @ts-check
//
// The till app prints but makes no calls to the site, so the till page takes
// the jobs the server has queued for its printer, hands each one to the app
// and reports how it went. These check a browser till takes nothing, that a
// server receipt is laid out from the server's own figures, and that every
// job is answered for.

import test from 'node:test';
import assert from 'node:assert/strict';

import { nudgePrintNow, onPrintNudge } from '../../resources/js/pos-register/util/nativeBridge.js';
import {
    drainServerPrintJobs,
    localJobFromServerJob,
    parseServerJobRef,
    receiptPayloadFromServer,
    reportNativePrintEvent,
} from '../../resources/js/pos-register/services/serverPrintJobs.js';

const PRINTER = { id: 4, name: 'Counter printer', connection_type: 'network', address: '192.168.1.50', paper_size: '58mm' };

// As PosOrdersController::queueReceipt stores it.
const SERVER_RECEIPT = {
    type: 'receipt',
    transaction_id: 812,
    order_number: 'R-1001',
    register: 'Front desk',
    currency: 'GBP',
    totals: { subtotal: 1010.42, discount_total: 2, tax_total: 202.08, tip_amount: 0, total: 1210.5, change_given: 0 },
    items: [
        { name: 'Protein <bar>', quantity: 2, unit_price: 2.5, discount_amount: 0, line_total: 5 },
        { name: 'Annual membership', quantity: 1, unit_price: 1207.5, discount_amount: 2, line_total: 1205.5 },
    ],
    payments: [{ method: 'cash', amount: 1210.5 }],
};

async function withWindow(win, run) {
    const before = globalThis.window;
    globalThis.window = win;
    try {
        return await run();
    } finally {
        globalThis.window = before;
    }
}

/** A stand-in for the site: answers the claim with `jobs` once, then with none. */
function fakeSite(jobs) {
    const calls = [];
    let handedOut = false;
    const post = async (url, json) => {
        calls.push({ url, json });
        if (url.endsWith('/print-jobs/claim')) {
            const mine = handedOut ? [] : jobs;
            handedOut = true;
            return { ok: true, printer: PRINTER, jobs: mine, print_jobs: { failed: 0, pending: mine.length } };
        }
        return { ok: true, changed: true, print_jobs: { failed: 0, pending: 0 } };
    };
    const results = () => calls.filter((c) => c.url.endsWith('/result'));
    return { post, calls, results };
}

test('a server receipt is laid out from the figures the server stored', () => {
    const payload = receiptPayloadFromServer(SERVER_RECEIPT, true);

    assert.equal(payload.sale_id, 812);
    assert.equal(payload.order_ref, '#R-1001');
    assert.equal(payload.subtotal, 1010.42);
    assert.equal(payload.discount_total, 2);
    assert.equal(payload.tax_total, 202.08);
    assert.equal(payload.total, 1210.5);
    assert.deepEqual(
        payload.items.map((i) => [i.product_name, i.quantity, i.line_total]),
        [['Protein <bar>', 2, 5], ['Annual membership', 1, 1205.5]],
    );

    const job = localJobFromServerJob(
        { id: 31, type: 'receipt', attempt: 2, payload: SERVER_RECEIPT },
        { branding: { print_company_details: true, company_name: 'Iron Paradise', show_tax: true }, printer: PRINTER },
    );

    assert.equal(job.client_ref, 'srv-31-2');
    assert.equal(job.job_type, 'receipt');
    assert.equal(job.sale_id, 812);
    assert.equal(job.printer_address, '192.168.1.50');
    assert.equal(job.printer_name, 'Counter printer');
    assert.equal(job.paper, 58);
    assert.equal(job.width_px, 384);
    assert.match(job.html, /Iron Paradise/);
    assert.match(job.html, /Receipt #R-1001/);
    assert.match(job.html, /2 × Protein &lt;bar&gt;/);
    assert.match(job.html, /Discounts<\/td><td>-2\.00/);
    assert.match(job.html, /Tax<\/td><td>202\.08/);
    assert.match(job.html, /TOTAL<\/td><td class="xl">1,210\.50/);
});

test('with tax hidden the subtotal carries it, as on a receipt the till composed', () => {
    const job = localJobFromServerJob(
        { id: 32, type: 'receipt', attempt: 1, payload: SERVER_RECEIPT },
        { branding: { show_tax: false }, printer: PRINTER },
    );

    assert.match(job.html, /Subtotal \(incl tax\)<\/td><td>1,212\.50/);
    assert.doesNotMatch(job.html, />Tax</);
});

test('a test page keeps its lines, and each try is a piece of paper of its own', () => {
    const serverJob = { id: 40, type: 'test', attempt: 1, payload: { job_type: 'test', paper: 80, lines: ['Iron Paradise', 'Test page'] } };
    const first = localJobFromServerJob(serverJob, { printer: PRINTER });
    const again = localJobFromServerJob({ ...serverJob, attempt: 2 }, { printer: PRINTER });

    assert.equal(first.job_type, 'test');
    assert.equal(first.client_ref, 'srv-40-1');
    assert.equal(first.printer_address, '192.168.1.50');
    assert.deepEqual(first.payload.lines, ['Iron Paradise', 'Test page']);
    assert.notEqual(first.dedup_key, again.dedup_key);

    assert.equal(localJobFromServerJob({ id: 41, type: 'cash_drawer_kick', attempt: 1, payload: {} }, { printer: PRINTER }), null);
    assert.deepEqual(parseServerJobRef('srv-40-2'), { id: 40, attempt: 2 });
    assert.equal(parseServerJobRef('lp-0c1d'), null);
});

test('a browser till claims nothing, because it could not print it', async () => {
    const site = fakeSite([{ id: 1, type: 'receipt', attempt: 1, payload: SERVER_RECEIPT }]);

    await withWindow({}, async () => {
        assert.equal(await drainServerPrintJobs({ registerId: 7, post: site.post }), 0);

        let nudged = 0;
        onPrintNudge(() => { nudged += 1; });
        assert.equal(nudgePrintNow(), false);
        assert.equal(nudged, 0);
        onPrintNudge(null);
    });

    assert.deepEqual(site.calls, []);
});

test('the till app is handed each claimed job, and the drawer is answered for at once', async () => {
    const site = fakeSite([
        { id: 11, type: 'receipt', attempt: 1, payload: SERVER_RECEIPT },
        { id: 12, type: 'cash_drawer_kick', attempt: 1, payload: { kind: 'cash_drawer_kick', pos_register_id: 7, reason: 'cash_sale' } },
        { id: 13, type: 'test', attempt: 3, payload: { job_type: 'test', paper: 58, lines: ['Iron Paradise', 'Test page'] } },
    ]);
    const ctx = { registerId: 7, post: site.post, branding: {}, onCounts: (c) => counts.push(c) };
    const counts = [];
    const printed = [];
    const kicks = [];
    const printers = [];

    const win = {
        GymPosPrinter: {
            printLocalJob: (json) => { printed.push(JSON.parse(json)); return '{"ok":true,"id":"loc_1","deduped":false}'; },
            openCashDrawer: (json) => {
                kicks.push(JSON.parse(json));
                queueMicrotask(() => reportNativePrintEvent({ type: 'drawer', status: 'opened', printer: 'Counter printer' }, ctx));
                return '{"ok":true}';
            },
            setReceiptPrinter: (json) => { printers.push(JSON.parse(json)); },
        },
    };

    await withWindow(win, async () => {
        let nudged = 0;
        onPrintNudge(() => { nudged += 1; });
        assert.equal(nudgePrintNow(), true);
        assert.equal(nudged, 1);
        onPrintNudge(null);

        assert.equal(await drainServerPrintJobs(ctx), 3);
    });

    assert.deepEqual(printers, [PRINTER]);
    assert.deepEqual(printed.map((j) => [j.client_ref, j.job_type]), [['srv-11-1', 'receipt'], ['srv-13-3', 'test']]);
    assert.equal(kicks.length, 1);
    assert.equal(kicks[0].source, 'cash_sale');
    assert.equal(kicks[0].print_job_id, 12);

    // The drawer has no paper to wait for. The receipt and the test page are
    // answered for when the app says they printed.
    assert.deepEqual(site.results().map((c) => [c.url, c.json.status, c.json.attempt]), [
        ['/pos/register/7/print-jobs/12/result', 'printed', 1],
    ]);
    assert.deepEqual(counts.at(-1), { failed: 0, pending: 0 });
});

test('a job the till app will not take, or a drawer that stays shut, is reported as failed', async () => {
    const site = fakeSite([
        { id: 21, type: 'receipt', attempt: 1, payload: SERVER_RECEIPT },
        { id: 22, type: 'cash_drawer_kick', attempt: 1, payload: { kind: 'cash_drawer_kick', reason: 'manual' } },
    ]);
    const refused = [];
    const ctx = { registerId: 7, post: site.post, onRefused: (message) => refused.push(message) };

    const win = {
        GymPosPrinter: {
            printLocalJob: () => '{"ok":false,"error":"no_printer_configured"}',
            openCashDrawer: () => {
                queueMicrotask(() => reportNativePrintEvent({ type: 'drawer', status: 'failed', printer: 'Counter printer', error: 'printer_unreachable: timed out' }, ctx));
                return '{"ok":true}';
            },
        },
    };

    await withWindow(win, () => drainServerPrintJobs(ctx));

    assert.deepEqual(site.results().map((c) => [c.url, c.json.status, c.json.error]), [
        ['/pos/register/7/print-jobs/21/result', 'failed', 'The till could not send this to Counter printer. Check the printer in the Device hub, then print it again.'],
        ['/pos/register/7/print-jobs/22/result', 'failed', 'The cash drawer did not open. Check Counter printer is switched on.'],
    ]);
    assert.equal(refused.length, 1);
});

test('what the app says about a server job is passed on, and its own jobs are not', async () => {
    const site = fakeSite([]);
    const ctx = { registerId: 7, post: site.post };

    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'printed', client_ref: 'lp-0c1d', printer: 'Counter printer' }, ctx), false);
    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'retrying', client_ref: 'srv-11-1', attempt: 1 }, ctx), false);
    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'printed', client_ref: 'srv-11-1', printer: 'Counter printer' }, ctx), true);
    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'failed', client_ref: 'srv-13-3', printer: 'Counter printer', error: 'printer_unreachable: timed out' }, ctx), true);
    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'failed', client_ref: 'srv-14-1', printer: '', error: 'render_failed' }, ctx), true);

    assert.deepEqual(site.results().map((c) => [c.url, c.json.status, c.json.attempt, c.json.error]), [
        ['/pos/register/7/print-jobs/11/result', 'printed', 1, null],
        ['/pos/register/7/print-jobs/13/result', 'failed', 3, 'The till could not reach Counter printer. Check it is switched on, then print it again.'],
        ['/pos/register/7/print-jobs/14/result', 'failed', 1, 'This did not print on the printer. Print it again once the printer is working.'],
    ]);
});

test('a result the site did not hear is said again the next time the till asks for jobs', async () => {
    const calls = [];
    let online = false;
    const post = async (url, json) => {
        calls.push(url);
        if (!online) throw new Error('Failed to fetch');
        return url.endsWith('/claim') ? { ok: true, printer: PRINTER, jobs: [] } : { ok: true };
    };
    const ctx = { registerId: 7, post };
    const win = { GymPosPrinter: { printLocalJob: () => '{"ok":true}' } };

    assert.equal(await reportNativePrintEvent({ type: 'job', status: 'printed', client_ref: 'srv-55-1' }, ctx), false);

    online = true;
    await withWindow(win, () => drainServerPrintJobs(ctx));

    assert.deepEqual(calls, [
        '/pos/register/7/print-jobs/55/result',
        '/pos/register/7/print-jobs/55/result',
        '/pos/register/7/print-jobs/claim',
    ]);
});
