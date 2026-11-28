// @ts-check
//
// DEVICE-LOCAL receipt composition — the local-first print path.
//
// Per-line money is derived exactly the way PosCartPricingService derives it,
// in whole pence: member price, then the cashier's line discount, then the
// cart discount shared out by PosMoney::allocate's rule, then the tax — taken
// OUT of the line for a tax-inclusive product and added on top for a
// tax-exclusive one. The figures a device prints are therefore the figures the
// server will store when the sale syncs.
//
// The document itself is self-contained (inline CSS, logo as a data: URL,
// system fonts) so the native till can rasterise it OFFLINE with zero network.
// The server's own copy of a receipt is built by
// PosOrdersController::queueReceipt from the stored transaction rows; this
// file is authoritative for what a device prints without the server, and the
// two have to be read together before either is changed.

import { newUuid } from '../util/ids.js';
import {
    allocateCartDiscountMinor,
    percentOfMinor,
    taxFromGrossMinor,
    taxOnNetMinor,
    toMajor,
    toMinor,
} from '../util/money.js';

const round2 = (v) => Math.round((Number(v) || 0) * 100) / 100;

/** PHP number_format($v, 2) equivalent: comma thousands + 2 decimals. */
export function money(v) {
    const n = Number(v) || 0;
    const sign = n < 0 ? '-' : '';
    const abs = Math.abs(n);
    const [int, dec] = abs.toFixed(2).split('.');
    return `${sign}${int.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${dec}`;
}

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** now()->format('D d M Y · H:i') equivalent. */
export function formatDateLine(date = new Date()) {
    const pad = (x) => String(x).padStart(2, '0');
    return `${DAYS[date.getDay()]} ${pad(date.getDate())} ${MONTHS[date.getMonth()]} ${date.getFullYear()} · ${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

/**
 * Port of Business::receiptFooterLines(): the owner's configured footer split
 * on line breaks (blank lines dropped), or a single-line default when unset —
 * so the device-local receipt prints the same footer the server does.
 *
 * @param {unknown} footerText
 * @param {string} fallback
 * @returns {string[]}
 */
export function footerLines(footerText, fallback = 'Thank you!') {
    const raw = String(footerText ?? '').trim();
    if (raw === '') return [fallback];
    const lines = raw.split(/\r\n|\r|\n/).map((line) => line.trim()).filter((line) => line !== '');
    return lines.length ? lines : [fallback];
}

/**
 * Derive per-line money OUTPUTS from the cart's pricing INPUTS — the exact
 * arithmetic of PosCartPricingService, in whole pence, so a locally printed
 * receipt shows the same figures the server will store when the sale syncs.
 *
 * `price_includes_tax` decides what `unit_price` means. When it is set the
 * unit price is the shelf price with the tax already inside it, so the line
 * total is simply quantity × shelf price less any discount, and the tax is
 * dug out of that. Otherwise the unit price is net and the tax goes on top.
 *
 * `member_discount` is what the member price already took off the whole line.
 * It is a discount like any other, and the cashier's own percentage is taken
 * on what is left after it — the order the server prices a member's line in.
 *
 * @param {Array<{quantity:number, unit_price:number, tax_rate_percent?:number, price_includes_tax?:boolean, member_discount?:number, discount_amount?:number, discount_percent?:number}>} items
 * @param {{type?:string, value?:number|string}|null} cartDiscount
 * @returns {Array<{discount_amount:number, tax_amount:number, line_total:number}>}
 */
export function deriveLineMoney(items, cartDiscount) {
    const rows = [];
    let nativeAfterLineTotal = 0;
    for (const item of items) {
        const qty = Math.max(0, Math.trunc(Number(item?.quantity) || 0));
        const native = toMinor(item?.unit_price) * qty;
        const memberDiscount = Math.min(native, Math.max(0, toMinor(item?.member_discount)));
        const remaining = Math.max(0, native - memberDiscount);
        const discountAmount = Math.max(0, Number(item?.discount_amount) || 0);
        const discountPercent = Math.max(0, Number(item?.discount_percent) || 0);

        let cashierDiscount = 0;
        if (discountAmount > 0) {
            cashierDiscount = Math.min(toMinor(discountAmount), remaining);
        } else if (discountPercent > 0) {
            const pct = Math.max(0, Math.min(100, discountPercent));
            cashierDiscount = Math.min(percentOfMinor(remaining, pct), remaining);
        }

        const lineDiscount = Math.min(native, memberDiscount + cashierDiscount);
        const afterLine = Math.max(0, native - lineDiscount);
        rows.push({
            afterLine,
            lineDiscount,
            taxRate: Number(item?.tax_rate_percent) || 0,
            includesTax: !!item?.price_includes_tax,
        });
        nativeAfterLineTotal += afterLine;
    }

    let cartDiscountTotal = 0;
    const cdType = String(cartDiscount?.type ?? 'none');
    const cdValue = Math.max(0, Number(cartDiscount?.value) || 0);
    if (nativeAfterLineTotal > 0 && cdValue > 0) {
        if (cdType === 'percent') {
            cartDiscountTotal = percentOfMinor(nativeAfterLineTotal, Math.max(0, Math.min(100, cdValue)));
        } else if (cdType === 'amount') {
            cartDiscountTotal = Math.min(toMinor(cdValue), nativeAfterLineTotal);
        }
    }
    cartDiscountTotal = Math.max(0, Math.min(cartDiscountTotal, nativeAfterLineTotal));

    // Shared out by the same rule both engines use, so the shares add up to
    // the discount exactly and the printed line totals add up to the printed
    // TOTAL.
    const shares = allocateCartDiscountMinor(rows.map((row) => row.afterLine), cartDiscountTotal);
    return rows.map((row, idx) => {
        const alloc = shares[idx] || 0;
        const native = Math.max(0, row.afterLine - alloc);
        const tax = row.includesTax
            ? taxFromGrossMinor(native, row.taxRate)
            : taxOnNetMinor(native, row.taxRate);
        const lineTotal = row.includesTax ? native : native + tax;
        return {
            discount_amount: toMajor(row.lineDiscount + alloc),
            tax_amount: toMajor(tax),
            line_total: toMajor(lineTotal),
        };
    });
}

/**
 * The receipt job payload, built from client-held data. Feeds the native text
 * renderer, the audit `record-local` POST, and receiptHtml() below.
 *
 * `subtotal` is the shared definition: total plus every discount less every
 * tax, so subtotal − discount_total + tax_total = total on the printed rows.
 *
 * @param {object} args
 * @param {number|string|null} args.saleId
 * @param {string|null} args.orderNumber customer-facing number when known
 * @param {string|null} [args.notes]
 * @param {Array<any>} args.items raw checkout item shapes (product_name, sku, quantity, unit_price, tax_rate_percent, price_includes_tax, member_discount, discount_amount, discount_percent)
 * @param {{type?:string, value?:number|string}|null} [args.cartDiscount]
 * @param {{subtotal:number, discountTotal:number, taxTotal:number, total:number}} args.totals
 * @param {boolean} args.showTax
 * @param {boolean} [args.reprint]
 */
export function buildReceiptPayload({ saleId, orderNumber, notes = null, items, cartDiscount = null, totals, showTax, reprint = false }) {
    const lineMoney = deriveLineMoney(items, cartDiscount);

    return {
        sale_id: saleId ?? null,
        order_ref: `#${String(orderNumber ?? saleId ?? '').replace(/^#/, '')}`,
        notes: notes || null,
        subtotal: round2(totals.subtotal),
        discount_total: round2(totals.discountTotal),
        tax_total: round2(totals.taxTotal),
        total: round2(totals.total),
        show_tax: !!showTax,
        ...(reprint ? { reprint: true } : {}),
        items: items.map((item, idx) => ({
            product_name: String(item?.product_name ?? ''),
            sku: String(item?.sku ?? ''),
            quantity: Math.max(0, Number(item?.quantity) || 0),
            unit_price: round2(item?.unit_price),
            tax_rate_percent: Number(item?.tax_rate_percent) || 0,
            tax_amount: lineMoney[idx]?.tax_amount ?? 0,
            discount_amount: lineMoney[idx]?.discount_amount ?? 0,
            line_total: lineMoney[idx]?.line_total ?? 0,
            serial_numbers: Array.isArray(item?.serial_numbers) ? item.serial_numbers : [],
        })),
    };
}

// The subset of job.blade.php's stylesheet the receipt branch uses — kept
// textually identical (values included) so the raster output matches the
// server-rendered document pixel-for-pixel.
const RECEIPT_CSS = `
    * { margin: 0; padding: 0; box-sizing: border-box; }
    html, body { background: #fff; color: #000; }
    body {
        width: __PAGE_WIDTH__px;
        font-family: 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;
        font-size: __FONT_SIZE__px;
        line-height: 1.32;
        padding: 6px 10px 4px;
        -webkit-font-smoothing: none;
    }
    .c { text-align: center; }
    .b { font-weight: 800; }
    .muted { font-weight: 600; }
    .rule { border: 0; border-top: 3px solid #000; margin: 10px 0; }
    .rule--soft { border-top: 2px dashed #000; }
    .band {
        background: #000; color: #fff; font-weight: 900;
        padding: 6px 10px; letter-spacing: .04em;
        display: flex; justify-content: space-between; align-items: baseline; gap: 8px;
    }
    .row { display: flex; justify-content: space-between; align-items: baseline; gap: 10px; }
    .xl { font-size: 1.7em; font-weight: 900; line-height: 1.12; }
    .lg { font-size: 1.3em; font-weight: 800; line-height: 1.18; }
    .sm { font-size: .82em; }
    .item { margin: 7px 0; }
    .receipt-logo { max-width: 70%; max-height: 120px; margin: 0 auto 6px; display: block; filter: grayscale(1) contrast(1.2); }
    table.totals { width: 100%; border-collapse: collapse; }
    table.totals td { padding: 1px 0; }
    table.totals td:last-child { text-align: right; font-variant-numeric: tabular-nums; }
`;

/**
 * @param {number} paper 58|80
 * @param {string} body inner-body HTML
 */
function wrapDocument(paper, body) {
    const pageWidth = paper === 58 ? 384 : 576;
    const fontSize = paper === 58 ? 19 : 24;
    const css = RECEIPT_CSS.replace('__PAGE_WIDTH__', String(pageWidth)).replace('__FONT_SIZE__', String(fontSize));
    return `<!DOCTYPE html>\n<html lang="en">\n<head>\n<meta charset="UTF-8">\n<meta name="viewport" content="width=${pageWidth}">\n<title>Receipt</title>\n<style>${css}</style>\n</head>\n<body>\n${body}\n</body>\n</html>`;
}

/**
 * The receipt document — job.blade.php's `receipt` branch, verbatim.
 *
 * @param {ReturnType<typeof buildReceiptPayload>} payload
 * @param {{company_name?:string, print_company_details?:boolean, company_address?:string, company_telephone?:string, vat_number?:string, print_logo?:boolean, logo_data_url?:string|null}} branding
 * @param {number} paper 58|80
 * @param {Date} [now]
 */
export function receiptHtml(payload, branding, paper, now = new Date()) {
    const dateLine = formatDateLine(now);
    const showTax = payload.show_tax !== false;
    const taxTotal = round2(payload.tax_total);
    let subtotal = round2(payload.subtotal);
    if (!showTax) subtotal = round2(subtotal + taxTotal);
    const discountTotal = round2(payload.discount_total);
    const receiptRef = String(payload.order_ref ?? '').trim().replace(/^#/, '') || String(payload.sale_id ?? '');

    const parts = [];

    if (branding?.print_logo && branding?.logo_data_url) {
        parts.push(`<img class="receipt-logo" src="${escapeHtml(branding.logo_data_url)}" alt="">`);
    }
    if (branding?.print_company_details) {
        const companyName = String(branding.company_name ?? '').trim();
        if (companyName !== '') parts.push(`<div class="c lg">${escapeHtml(companyName)}</div>`);
        if (branding.company_address) parts.push(`<div class="c sm muted">${escapeHtml(branding.company_address)}</div>`);
        if (branding.company_telephone) parts.push(`<div class="c sm muted">Tel: ${escapeHtml(branding.company_telephone)}</div>`);
        if (branding.vat_number) parts.push(`<div class="c sm muted">VAT: ${escapeHtml(branding.vat_number)}</div>`);
    }

    parts.push('<hr class="rule">');
    parts.push(`<div class="row"><span class="b">Receipt #${escapeHtml(receiptRef)}</span><span class="sm muted">${escapeHtml(dateLine)}</span></div>`);
    parts.push('<hr class="rule rule--soft">');

    for (const item of payload.items) {
        const qty = Math.max(0, Number(item.quantity) || 0);
        parts.push('<div class="item">');
        parts.push(`<div class="row"><span class="b">${qty > 0 ? `${qty} × ` : ''}${escapeHtml(item.product_name)}</span><span class="b">${money(item.line_total)}</span></div>`);
        parts.push('</div>');
    }

    parts.push('<hr class="rule rule--soft">');
    const totalsRows = [
        `<tr><td class="muted">${showTax ? 'Subtotal' : 'Subtotal (incl tax)'}</td><td>${money(subtotal)}</td></tr>`,
    ];
    if (discountTotal > 0) totalsRows.push(`<tr><td class="muted">Discounts</td><td>-${money(discountTotal)}</td></tr>`);
    if (showTax) totalsRows.push(`<tr><td class="muted">Tax</td><td>${money(taxTotal)}</td></tr>`);
    totalsRows.push(`<tr><td class="xl">TOTAL</td><td class="xl">${money(payload.total)}</td></tr>`);
    parts.push(`<table class="totals">${totalsRows.join('')}</table>`);
    parts.push('<hr class="rule">');
    for (const footerLine of footerLines(branding?.footer_text, 'Thank you!')) {
        parts.push(`<div class="c lg">${escapeHtml(footerLine)}</div>`);
    }

    return wrapDocument(paper, parts.join('\n'));
}

/** Paper width from the business's receipt setting ('58', '58mm', '80', 'a4'…). */
export function paperFromBranding(branding) {
    const raw = String(branding?.paper_size ?? '80').toLowerCase();
    return raw.includes('58') ? 58 : 80;
}

/**
 * Compose the full LOCAL print job the native bridge accepts: the rendered
 * HTML document (pretty path), the server-shape payload (text fallback +
 * audit), and identity/dedup metadata.
 *
 * @param {object} args
 * @param {object|null} args.branding resolved receipt branding (snapshot `receipt` block, else the data-attribute copy)
 * @param {number|string|null} args.saleId server sale id when known, else the local-<uuid>
 * @param {string|null} args.orderNumber
 * @param {Array<any>} args.items
 * @param {{type?:string, value?:number|string}|null} [args.cartDiscount]
 * @param {{subtotal:number, discountTotal:number, taxTotal:number, total:number}} args.totals
 * @param {string|null} [args.notes]
 * @param {boolean} [args.reprint]
 * @param {string|null} [args.dedupKey] override (defaults to sale:{saleId}:receipt)
 */
export function composeReceiptJob({ branding, saleId, orderNumber, items, cartDiscount = null, totals, notes = null, reprint = false, dedupKey = null }) {
    const resolvedBranding = branding && typeof branding === 'object' ? branding : {};
    const showTax = resolvedBranding.show_tax !== false;
    const paper = paperFromBranding(resolvedBranding);
    const payload = buildReceiptPayload({
        saleId,
        orderNumber,
        notes,
        items,
        cartDiscount,
        totals,
        showTax,
        reprint,
    });

    return {
        client_ref: `lp-${newUuid()}`,
        job_type: 'receipt',
        purpose: 'receipt',
        sale_id: typeof saleId === 'number' ? saleId : null,
        dedup_key: dedupKey || `sale:${saleId ?? 'unknown'}:receipt`,
        paper,
        width_px: paper === 58 ? 384 : 576,
        html: receiptHtml(payload, resolvedBranding, paper),
        payload,
    };
}

/**
 * A test page for one printer, as a LOCAL print job. It names its printer, so
 * it prints on the one the cashier pressed Test beside rather than on the one
 * the till is set to.
 *
 * @param {object} args
 * @param {{name?: string, address?: string, paper_size?: string}} args.printer
 * @param {string[]} args.lines first line is printed larger
 */
export function composeTestPageJob({ printer, lines }) {
    const paper = paperFromBranding(printer);
    const text = (Array.isArray(lines) ? lines : []).map((line) => String(line ?? '').trim()).filter((line) => line !== '');
    const body = text
        .map((line, idx) => `<div class="c ${idx === 0 ? 'lg' : 'muted'}">${escapeHtml(line)}</div>`)
        .join('\n');

    return {
        client_ref: `lp-${newUuid()}`,
        job_type: 'test',
        purpose: 'receipt',
        sale_id: null,
        // A test is never a duplicate: pressing Test twice prints twice.
        dedup_key: `test:${newUuid()}`,
        paper,
        width_px: paper === 58 ? 384 : 576,
        printer_name: String(printer?.name ?? ''),
        printer_address: String(printer?.address ?? ''),
        html: wrapDocument(paper, `<hr class="rule">\n${body}\n<hr class="rule">`),
        payload: { lines: text },
    };
}
