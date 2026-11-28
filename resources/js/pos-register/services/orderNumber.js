// @ts-check
/**
 * Offline order-number continuation.
 *
 * Online sales are numbered by the server and carry NO client number, so
 * online numbering always looks server-correct. An offline till can't ask the
 * server for the next number, so it CONTINUES the sequence itself: the register
 * tracks the highest order number it has seen (seeded from the page at boot,
 * then bumped by every checkout response and sync ack) and numbers offline
 * sales lastKnown+1, lastKnown+2… That number rides the sale.checkout payload
 * as `receipt_number`; the server persists it onto transactions.receipt_number,
 * which every display surface prefers over the row id — so the number quoted to
 * the customer while offline survives the offline→synced boundary even when the
 * eventual row id differs.
 *
 * DAY-AWARE: when a business uses daily-resetting order numbers, the server
 * restarts the sequence each day. The tracker therefore stamps the day it was
 * written and is ignored once the calendar day rolls over — a new day
 * cold-starts and re-seeds from the boot value (today's server counter). The
 * day is the DEVICE-local date: POS tills sit on-site in the business's own
 * timezone, so the device day == the business day in practice (and the server,
 * which is authoritative for online numbers, uses the business timezone).
 *
 * Tracked per register in localStorage, with an in-memory fallback so one
 * session never hands out duplicate numbers even if storage is unusable.
 */

let memoryLast = null; // { reg, last, d }

const keyFor = (reg) => `pos-last-order-no:${reg}`;

function todayStr() {
    try {
        const d = new Date();
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    } catch (_e) {
        return '';
    }
}

function readStored(reg) {
    try {
        const raw = window.localStorage.getItem(keyFor(reg));
        if (!raw) return { n: 0, d: '' };
        // New format: {"n":123,"d":"2026-07-01"}. Legacy format (pre daily
        // reset): a bare number string — honour it as belonging to today so a
        // mid-day upgrade doesn't drop an in-progress sequence.
        if (raw.charAt(0) === '{') {
            const obj = JSON.parse(raw);
            const n = Math.floor(Number(obj && obj.n));
            return {
                n: Number.isFinite(n) && n > 0 ? n : 0,
                d: String((obj && obj.d) || ''),
            };
        }
        const n = Math.floor(Number(raw));
        return { n: Number.isFinite(n) && n > 0 ? n : 0, d: todayStr() };
    } catch (_e) {
        return { n: 0, d: '' };
    }
}

function storedLast(reg) {
    const { n, d } = readStored(reg);
    // A tracker from an earlier day is stale: cold-start so the sequence
    // re-seeds from today's boot value instead of running on yesterday's number.
    if (d !== todayStr()) return 0;
    return n;
}

function currentLast(reg) {
    let last = storedLast(reg);
    if (memoryLast && memoryLast.reg === reg && memoryLast.d === todayStr()) {
        last = Math.max(last, memoryLast.last);
    }
    return last;
}

function writeLast(reg, value) {
    const d = todayStr();
    try {
        window.localStorage.setItem(keyFor(reg), JSON.stringify({ n: value, d }));
    } catch (_e) {}
    memoryLast = { reg, last: value, d };
}

/**
 * Record an order number observed from the server — a sale id from a
 * checkout response / sync ack, or the boot-time seed. Only ever moves the
 * tracker forward within the current day.
 */
export function recordObservedOrderNumber(registerId, value) {
    const reg = Number(registerId) || 0;
    const n = Math.floor(Number(value));
    if (reg <= 0 || !Number.isFinite(n) || n <= 0) return;
    if (n > currentLast(reg)) {
        writeLast(reg, n);
    }
}

/**
 * Allocate the next order number for an OFFLINE sale — the continuation of
 * the server sequence this register last saw today. Returns a plain digit
 * string ("4582"), or null when nothing has been observed today (a brand-new
 * register, or the first sale of a new day taken while offline): the sale then
 * completes without a number and the UI shows its queued-offline state until
 * the server numbers it on reconnect.
 */
export function nextOfflineOrderNumber(registerId) {
    const reg = Number(registerId) || 0;
    if (reg <= 0) return null;

    const last = currentLast(reg);
    if (last <= 0) return null;

    const next = last + 1;
    writeLast(reg, next);
    return String(next);
}
