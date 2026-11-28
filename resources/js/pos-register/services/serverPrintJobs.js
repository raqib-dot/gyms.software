// @ts-check
//
// Printing what the SERVER queued in pos_print_jobs: a reprint from the Order
// Hub or Recent sales, a sale whose receipt the tablet would not take, and a
// test page or drawer kick asked for by a till that cannot print for itself.
//
// The till app makes no calls to the site, because the page is what is signed
// in. So the page does the fetching: it claims the jobs waiting for this
// till's printer, turns each one into the LOCAL job the app prints
// (receiptComposer.js), hands it over, and tells the server how it went.
//
// A print job is not finished when the app takes it. The app saves it to its
// own queue and answers later with a 'gym-pos-print' event, which may arrive
// after a reload. So the job's server id and try number travel in its
// client_ref ("srv-<id>-<try>") and the event alone is enough to report it.
//
// Nothing here runs on a till that cannot print (hasLocalPrint() false), so a
// browser till never claims a job it would only lose.

import {
    hasLocalPrint,
    nativeOpenCashDrawer,
    nativePrintLocalJob,
    nativeSetReceiptPrinter,
} from '../util/nativeBridge.js';
import { composeTestPageJob, paperFromBranding, receiptHtml } from './receiptComposer.js';

const SERVER_REF = /^srv-(\d+)-(\d+)$/;

// The app answers a drawer kick within its 4s connect + 8s send limits.
const DRAWER_ANSWER_MS = 15000;

const round2 = (v) => Math.round((Number(v) || 0) * 100) / 100;

/** The name a server job is printed under, so its result can be matched up. */
export function serverJobRef(job) {
    return `srv-${Number(job?.id) || 0}-${Math.max(1, Number(job?.attempt) || 1)}`;
}

/**
 * @param {unknown} clientRef
 * @returns {{id: number, attempt: number}|null} null for a job the page composed itself
 */
export function parseServerJobRef(clientRef) {
    const match = SERVER_REF.exec(String(clientRef ?? ''));
    return match ? { id: Number(match[1]), attempt: Number(match[2]) } : null;
}

/**
 * A receipt as PosOrdersController::queueReceipt stores it, in the shape
 * receiptHtml() and the app's text receipt read. The server keeps the sale's
 * figures under `totals` and calls a line's product `name`; the local shape
 * has them flat and calls it `product_name`. The figures are the stored ones,
 * so nothing is worked out again here.
 *
 * @param {Record<string, any>} payload
 * @param {boolean} showTax
 */
export function receiptPayloadFromServer(payload, showTax) {
    const totals = (payload?.totals && typeof payload.totals === 'object') ? payload.totals : {};
    const saleId = Number(payload?.transaction_id) || null;
    const items = Array.isArray(payload?.items) ? payload.items : [];

    return {
        sale_id: saleId,
        order_ref: `#${String(payload?.order_number ?? saleId ?? '').replace(/^#/, '')}`,
        notes: null,
        subtotal: round2(totals.subtotal),
        discount_total: round2(totals.discount_total),
        tax_total: round2(totals.tax_total),
        total: round2(totals.total),
        show_tax: !!showTax,
        items: items.map((item) => ({
            product_name: String(item?.name ?? ''),
            sku: '',
            quantity: Math.max(0, Number(item?.quantity) || 0),
            unit_price: round2(item?.unit_price),
            tax_rate_percent: 0,
            tax_amount: 0,
            discount_amount: round2(item?.discount_amount),
            line_total: round2(item?.line_total),
            serial_numbers: [],
        })),
    };
}

/**
 * The LOCAL print job for a claimed receipt or test page. Null for a job that
 * puts nothing on paper (a drawer kick) or that the page does not know.
 *
 * Each try has a dedup key of its own. The server hands a job out once per
 * try, so a second copy can only be one somebody asked for with Retry.
 *
 * @param {{id: number, type: string, attempt?: number, payload?: Record<string, any>}} job
 * @param {object} context
 * @param {Record<string, any>|null} [context.branding] the till's receipt branding
 * @param {{name?: string, address?: string, paper_size?: string}|null} [context.printer] where the server says it comes out
 */
export function localJobFromServerJob(job, { branding = null, printer = null } = {}) {
    const payload = (job?.payload && typeof job.payload === 'object') ? job.payload : {};
    const ref = serverJobRef(job);
    const target = {
        printer_name: String(printer?.name ?? ''),
        printer_address: String(printer?.address ?? ''),
    };

    if (job?.type === 'test') {
        const paperSize = printer?.paper_size || (Number(payload.paper) === 58 ? '58mm' : '80mm');
        return {
            ...composeTestPageJob({ printer: { ...printer, paper_size: paperSize }, lines: payload.lines }),
            client_ref: ref,
            dedup_key: `server-job:${ref}`,
        };
    }

    if (job?.type !== 'receipt') return null;

    const resolvedBranding = (branding && typeof branding === 'object') ? branding : {};
    const paper = paperFromBranding(printer?.paper_size ? printer : resolvedBranding);
    const local = receiptPayloadFromServer(payload, resolvedBranding.show_tax !== false);

    return {
        client_ref: ref,
        job_type: 'receipt',
        purpose: 'receipt',
        sale_id: local.sale_id,
        dedup_key: `server-job:${ref}`,
        paper,
        width_px: paper === 58 ? 384 : 576,
        ...target,
        html: receiptHtml(local, resolvedBranding, paper),
        payload: local,
    };
}

let draining = false;
let drainAgain = false;
let drawerWaiter = null;
/** Results the server has not heard yet, kept for the next go. */
let unsent = [];

function nextDrawerEvent() {
    return new Promise((resolve) => {
        const timer = setTimeout(() => {
            drawerWaiter = null;
            resolve(null);
        }, DRAWER_ANSWER_MS);
        drawerWaiter = (detail) => {
            clearTimeout(timer);
            drawerWaiter = null;
            resolve(detail);
        };
    });
}

const printerLabel = (name) => String(name ?? '').trim() || 'the printer';

async function sendResult(ctx, result) {
    try {
        const res = await ctx.post(`/pos/register/${ctx.registerId}/print-jobs/${result.id}/result`, {
            status: result.status,
            attempt: result.attempt,
            error: result.error || null,
        });
        ctx.onCounts?.(res?.print_jobs);
        return true;
    } catch (err) {
        // The site could not be reached, so say it again later. An answer the
        // site refused (the job is gone) is not worth repeating.
        const status = Number(err?.status) || 0;
        if (status === 0 || status >= 500) {
            unsent = [...unsent.filter((r) => r.id !== result.id || r.attempt !== result.attempt), result].slice(-50);
        }
        return false;
    }
}

async function sendUnsent(ctx) {
    const waiting = unsent;
    unsent = [];
    for (const result of waiting) {
        await sendResult(ctx, result);
    }
}

async function openDrawerFor(job, ctx, printer) {
    const answer = nextDrawerEvent();
    const dispatched = nativeOpenCashDrawer({
        register_id: Number(job?.payload?.pos_register_id) || ctx.registerId,
        source: String(job?.payload?.reason || 'manual'),
        print_job_id: job.id,
        at: new Date().toISOString(),
    });

    if (!dispatched) {
        drawerWaiter?.(null);
        const error = 'The cash drawer did not open. This till has no printer to open it through. Pick one in the Device hub.';
        ctx.onRefused?.(error);
        return error;
    }

    const detail = await answer;
    if (detail?.status === 'opened') return '';
    if (detail?.status === 'failed') {
        return `The cash drawer did not open. Check ${printerLabel(detail.printer || printer?.name)} is switched on.`;
    }
    return 'The till did not say whether the cash drawer opened.';
}

/**
 * Claim the jobs waiting for this till's printer and hand each to the app.
 *
 * A drawer kick is answered for here, once the app says whether the printer
 * took the pulse. A receipt or test page the app took is answered for later,
 * by reportNativePrintEvent(). One the app would not take fails now.
 *
 * Safe to call as often as wanted: a call made while another is running only
 * makes that one look again when it is done.
 *
 * @param {object} ctx
 * @param {number|string} ctx.registerId
 * @param {(url: string, json: object) => Promise<any>} ctx.post
 * @param {Record<string, any>|null} [ctx.branding]
 * @param {(counts: {failed?: number, pending?: number}|undefined) => void} [ctx.onCounts] the server's fresh badge counts
 * @param {(message: string) => void} [ctx.onRefused] a job the app would not take
 * @returns {Promise<number>} how many jobs were claimed
 */
export async function drainServerPrintJobs(ctx) {
    if (!ctx?.registerId || typeof ctx.post !== 'function' || !hasLocalPrint()) return 0;
    if (draining) {
        drainAgain = true;
        return 0;
    }

    draining = true;
    let claimed = 0;
    try {
        do {
            drainAgain = false;
            await sendUnsent(ctx);

            let res = null;
            try {
                res = await ctx.post(`/pos/register/${ctx.registerId}/print-jobs/claim`, {});
            } catch (_e) {
                break; // the next heartbeat tries again
            }

            const jobs = Array.isArray(res?.jobs) ? res.jobs : [];
            const printer = (res?.printer && typeof res.printer === 'object') ? res.printer : null;
            ctx.onCounts?.(res?.print_jobs);
            if (jobs.length === 0) continue;

            claimed += jobs.length;
            // The jobs are for this printer, so make sure the app agrees
            // about which one that is before anything is sent to it.
            if (printer) nativeSetReceiptPrinter(printer);

            for (const job of jobs) {
                const attempt = Math.max(1, Number(job?.attempt) || 1);

                if (job?.type === 'cash_drawer_kick') {
                    const error = await openDrawerFor(job, ctx, printer);
                    await sendResult(ctx, { id: job.id, attempt, status: error ? 'failed' : 'printed', error });
                    continue;
                }

                let local = null;
                try {
                    local = localJobFromServerJob(job, { branding: ctx.branding, printer });
                } catch (_e) { /* reported below */ }

                if (local && nativePrintLocalJob(local)) continue;

                const error = `The till could not send this to ${printerLabel(printer?.name)}. Check the printer in the Device hub, then print it again.`;
                ctx.onRefused?.(error);
                await sendResult(ctx, { id: job.id, attempt, status: 'failed', error });
            }
        } while (drainAgain);
    } finally {
        draining = false;
    }

    return claimed;
}

/**
 * Pass on what the app says about a job the server queued: printed, or given
 * up on. A retry in between is not news, and a job the page composed itself
 * has no server row to answer for.
 *
 * @param {Record<string, any>} detail a 'gym-pos-print' event's detail
 * @param {{registerId: number|string, post: (url: string, json: object) => Promise<any>, onCounts?: Function}} ctx
 * @returns {Promise<boolean>} true when the server was told
 */
export async function reportNativePrintEvent(detail, ctx) {
    if (!detail || typeof detail !== 'object') return false;

    if (detail.type === 'drawer') {
        drawerWaiter?.(detail);
        return false;
    }

    const ref = parseServerJobRef(detail.client_ref);
    if (!ref || !ctx?.registerId || typeof ctx.post !== 'function') return false;
    if (detail.status !== 'printed' && detail.status !== 'failed') return false;

    const printer = printerLabel(detail.printer);
    const error = detail.status === 'printed'
        ? ''
        : (String(detail.error || '').startsWith('printer_unreachable')
            ? `The till could not reach ${printer}. Check it is switched on, then print it again.`
            : `This did not print on ${printer}. Print it again once the printer is working.`);

    return sendResult(ctx, { id: ref.id, attempt: ref.attempt, status: detail.status, error });
}
