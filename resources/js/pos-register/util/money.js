// @ts-check

// The gym's own currency. The page hands it over at boot (data-pos-currency)
// and every catalogue snapshot repeats it, so a till that booted from cache
// still gets it. It sits here rather than being passed to every formatMoney
// call so that no screen can forget it: the till used to show every price in
// pounds whatever the gym traded in, while the card reader charged the gym's
// real currency.
let tillCurrency = 'GBP';

/** Tell the money helpers which currency this gym trades in. */
export function setTillCurrency(code) {
    const next = String(code ?? '').trim().toUpperCase();
    if (!/^[A-Z]{3}$/.test(next)) return;
    try {
        // A code this browser cannot format would blank every price.
        new Intl.NumberFormat('en-GB', { style: 'currency', currency: next });
    } catch (_e) {
        return;
    }
    tillCurrency = next;
}

/** The gym's currency code, e.g. 'GBP'. */
export function tillCurrencyCode() {
    return tillCurrency;
}

function currencyFormatter(locale, currency, options = {}) {
    try {
        // narrowSymbol gives '$' rather than 'US$' for a US gym.
        return new Intl.NumberFormat(locale, { style: 'currency', currency, currencyDisplay: 'narrowSymbol', ...options });
    } catch (_e) {
        return new Intl.NumberFormat(locale, { style: 'currency', currency, ...options });
    }
}

/** The sign that goes in front of an amount, e.g. '£', '€' or '$'. */
export function currencySymbol(currency = tillCurrency, locale = 'en-GB') {
    try {
        const part = currencyFormatter(locale, currency).formatToParts(0).find((p) => p.type === 'currency');
        if (part?.value) return part.value;
    } catch (_e) { /* fall through */ }
    return currency === 'GBP' ? '£' : `${currency} `;
}

export function formatMoney(amount, { currency = tillCurrency, locale = 'en-GB' } = {}) {
    const n = Number(amount);
    if (!isFinite(n)) {
        return formatMoney(0, { currency, locale });
    }
    try {
        return currencyFormatter(locale, currency).format(n);
    } catch (_e) {
        return `${currencySymbol(currency, locale)}${n.toFixed(2)}`;
    }
}

/** A round amount without the pennies, e.g. '£5' on a '£5 off' button. */
export function formatMoneyShort(amount, { currency = tillCurrency, locale = 'en-GB' } = {}) {
    const n = Number(amount);
    if (!isFinite(n) || !Number.isInteger(n)) return formatMoney(amount, { currency, locale });
    try {
        return currencyFormatter(locale, currency, { minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(n);
    } catch (_e) {
        return `${currencySymbol(currency, locale)}${n}`;
    }
}

export function round2(value) {
    const n = Number(value);
    if (!isFinite(n)) return 0;
    return Math.round(n * 100) / 100;
}

export function parseAmount(value) {
    if (typeof value === 'number') return value;
    const trimmed = String(value ?? '').trim();
    if (trimmed === '') return 0;
    const num = Number(trimmed.replace(/[^0-9.\-]/g, ''));
    return isFinite(num) ? num : 0;
}

// Notes and coins, largest first, in pence (avoids float drift). Pounds and
// euros share the 1-2-5 run; US dollars have no 2 and a 25 cent coin.
const ONE_TWO_FIVE_RUN = [5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];
const US_DOLLAR_RUN = [10000, 5000, 2000, 1000, 500, 100, 25, 10, 5, 1];

// What the small coins are called, where it is not just the symbol.
const SMALL_COIN_SUFFIX = { GBP: 'p', EUR: 'c', USD: '¢' };

/**
 * The notes and coins a cashier counts in this currency, largest first.
 * `short` is how the change breakdown names one ('£20', '50p'); `label` is
 * how the cash count names one ('£20 note', '£2 coin', '50p').
 *
 * @returns {Array<{code: string, minor: number, value: number, kind: 'note'|'coin', short: string, label: string}>}
 */
export function cashDenominations(currency = tillCurrency) {
    const run = currency === 'USD' ? US_DOLLAR_RUN : ONE_TWO_FIVE_RUN;
    const smallestNote = currency === 'USD' ? 100 : 500;
    const symbol = currencySymbol(currency);
    const suffix = SMALL_COIN_SUFFIX[currency];

    return run.map((minor) => {
        const kind = /** @type {'note'|'coin'} */ (minor >= smallestNote ? 'note' : 'coin');
        const short = minor < 100
            ? (suffix ? `${minor}${suffix}` : `${symbol}${(minor / 100).toFixed(2)}`)
            : `${symbol}${minor / 100}`;
        return {
            code: `${kind === 'note' ? 'n' : 'c'}${minor}`,
            minor,
            value: minor / 100,
            kind,
            short,
            label: minor < 100 ? short : `${short} ${kind}`,
        };
    });
}

/**
 * Break a change amount into the fewest notes + coins of the gym's currency so
 * the cashier can count it back without doing the maths in their head — e.g.
 * £25.40 → [{label:'£20',count:1},{label:'£5',count:1},{label:'20p',count:2}].
 * Pure client-side; returns [] for zero/negative/non-finite input.
 */
export function breakdownChange(amount, currency = tillCurrency) {
    let pence = Math.round((Number(amount) || 0) * 100);
    if (!isFinite(pence) || pence <= 0) return [];
    const out = [];
    for (const denom of cashDenominations(currency)) {
        if (pence < denom.minor) continue;
        const count = Math.floor(pence / denom.minor);
        pence -= count * denom.minor;
        out.push({ label: denom.short, count });
        if (pence <= 0) break;
    }
    return out;
}

// ─────────────────────────────────────────────────────────────────────────
// Money, in whole pence
//
// The till promises pounds and pennies: three £34.99 tubs cost £104.97, not
// £104.98. The only way to keep that promise is to stop working in floats.
// Everything below counts minor units as integers, so a quantity multiplies a
// price rather than a rounding error, and pounds only reappear at the edge —
// on the screen, on the receipt, and in the decimal(10,2) columns.
//
// App\Services\Pos\PosMoney does exactly the same arithmetic, function for
// function. The server is what decides the price, so a divergence between the
// two is a till that refuses to sell.
// ─────────────────────────────────────────────────────────────────────────

/**
 * Pence in a pound. Every currency the till trades in has two minor units,
 * and this is the single place that assumption is written down — a currency
 * with a different one only has to change here.
 */
export const MINOR_UNITS_PER_MAJOR = 100;

/**
 * Tax and discount rates are held as basis points (20% = 2000) so a half or a
 * quarter of a percent stays an integer all the way through.
 */
const BASIS_POINTS = 10000;

/** Pounds in, pence out. */
export function toMinor(amount) {
    const n = Number(amount);
    if (!isFinite(n)) return 0;
    const scaled = n * MINOR_UNITS_PER_MAJOR;
    // Nudge before rounding: 8.475 is held as 8.474999…, and a bare
    // Math.round would take it DOWN to 847p.
    return Math.round(scaled + (n < 0 ? -1e-6 : 1e-6));
}

/**
 * Pence in, pounds out. This is the boundary — nothing downstream of it
 * should be doing arithmetic.
 */
export function toMajor(minor) {
    const n = Number(minor);
    if (!isFinite(n)) return 0;
    return Math.round(n) / MINOR_UNITS_PER_MAJOR;
}

/** A whole-number percentage as basis points, e.g. 20 → 2000, 2.5 → 250. */
export function basisPoints(percent) {
    const n = Number(percent);
    if (!isFinite(n)) return 0;
    return Math.round(n * 100);
}

/**
 * Divide two integers, rounding a half up.
 *
 * Written as (2n + d) / 2d so it never leaves integer arithmetic: the float
 * version of this is where a stored 87.475 quietly becomes 87.47.
 */
export function divRoundHalfUp(numerator, denominator) {
    if (!(denominator > 0)) return 0;
    if (numerator < 0) return -Math.floor((2 * -numerator + denominator) / (2 * denominator));
    return Math.floor((2 * numerator + denominator) / (2 * denominator));
}

/** A percentage of an amount in pence, rounded half up. */
export function percentOfMinor(minor, percent) {
    const rate = basisPoints(percent);
    if (rate <= 0 || minor === 0) return 0;
    return divRoundHalfUp(minor * rate, BASIS_POINTS);
}

/** The net hiding inside a tax-inclusive amount. */
export function netFromGrossMinor(grossMinor, ratePercent) {
    const rate = basisPoints(ratePercent);
    if (rate <= 0 || grossMinor === 0) return grossMinor;
    return divRoundHalfUp(grossMinor * BASIS_POINTS, BASIS_POINTS + rate);
}

/**
 * The tax inside a tax-inclusive amount. Taken out of the gross rather than
 * worked out on the net, so gross = net + tax always closes.
 */
export function taxFromGrossMinor(grossMinor, ratePercent) {
    return grossMinor - netFromGrossMinor(grossMinor, ratePercent);
}

/** The tax that goes on top of a net amount. */
export function taxOnNetMinor(netMinor, ratePercent) {
    return percentOfMinor(netMinor, ratePercent);
}

/** A net amount with its tax added on. */
export function grossFromNetMinor(netMinor, ratePercent) {
    return netMinor + taxOnNetMinor(netMinor, ratePercent);
}

/**
 * Share one amount out across several lines, in pence.
 *
 * Each line gets its share in proportion to what it can absorb, and no line is
 * ever given more than that. Two things make the shares add up to the amount
 * exactly:
 *
 *   - only the pence a line ACTUALLY takes are counted, so the last line's
 *     remainder is the real remainder rather than one measured against shares
 *     that were trimmed on the way past;
 *   - anything a line could not absorb is handed round again to the lines that
 *     still have room.
 *
 * What comes back therefore sums to the amount, or — when the lines between
 * them cannot absorb that much — to everything they could take. The caller
 * reports THAT figure as the discount, because it is the money that actually
 * came off the bill.
 *
 * App\Services\Pos\PosMoney::allocate does the same thing on the server, line
 * for line.
 *
 * @param {number[]} capacities what each line can absorb, in pence
 * @param {number} amountMinor the amount to share out, in pence
 * @returns {number[]} the pence each line takes, same order
 */
export function allocateCartDiscountMinor(capacities, amountMinor) {
    const shares = capacities.map(() => 0);
    if (!(amountMinor > 0) || capacities.length === 0) return shares;

    let capacityTotal = 0;
    for (const capacity of capacities) capacityTotal += Math.max(0, capacity);
    if (capacityTotal <= 0) return shares;

    const toGive = Math.min(amountMinor, capacityTotal);
    let remaining = toGive;
    const lastIndex = capacities.length - 1;

    for (let i = 0; i < capacities.length && remaining > 0; i += 1) {
        const capacity = Math.max(0, capacities[i]);
        const share = i === lastIndex
            ? remaining
            : divRoundHalfUp(toGive * capacity, capacityTotal);
        const taken = Math.max(0, Math.min(share, capacity, remaining));
        shares[i] = taken;
        remaining -= taken;
    }

    // A line that could not take its share leaves pence on the table; give
    // them to the lines that still have room so the total comes out right.
    for (let i = 0; i < capacities.length && remaining > 0; i += 1) {
        const room = Math.max(0, capacities[i]) - shares[i];
        if (room <= 0) continue;
        const extra = Math.min(room, remaining);
        shares[i] += extra;
        remaining -= extra;
    }

    return shares;
}
