// @ts-check
import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { BadgePoundSterling, X } from 'lucide-react';
import { useStore } from '../hooks/useStore.js';
import { getJson } from '../services/api.js';
import { cashDenominations, formatMoney, formatMoneyShort } from '../util/money.js';

// The notes and coins of the gym's own currency, notes first (largest to
// smallest), then coins. Value is in whole units so the live total uses
// straight floating-point sums; rounding happens at the .toFixed() boundary.
// Read when used rather than when this file loads: the gym's currency is only
// known once the till has booted, and a US gym has quarters to count.
const DENOMINATIONS = () => cashDenominations();

/**
 * CashCountModal — denomination-by-denomination tally helper that
 * replaces the bare `window.prompt()` from the End-of-day flow. The
 * cashier enters how many of each note/coin they counted; the modal
 * sums them, compares to the expected balance (pulled from
 * /pos/register/{id}/cash-drawer/summary), and on confirm closes the
 * shift with the computed closing float.
 *
 * Drives off the existing `ui.openModals` registry — opens via
 * `state.ui.openModal('cash-count')` and closes via the matching
 * closeModal. Lives next to EndOfDaySummary because the post-close
 * summary picks up the same closing_float once the shift POST returns.
 */
export default function CashCountModal() {
    const open = useStore((s) => s.ui.openModals.includes('cash-count'));
    const closeModal = useStore((s) => s.ui.closeModal);
    const closeShift = useStore((s) => s.shift?.closeShift);
    const registerId = useStore((s) => s.bootstrap.config?.registerId);
    const toast = useStore((s) => s.ui.toast);
    const busy = useStore((s) => !!s.shift?.busy);

    const [counts, setCounts] = useState(() => emptyCounts());
    const [note, setNote] = useState('');
    const [expected, setExpected] = useState(null);
    const [openingFloat, setOpeningFloat] = useState(null);
    const [cashSales, setCashSales] = useState(null);
    const [submitting, setSubmitting] = useState(false);

    // Reset counts every time the modal opens — never carry over a
    // half-finished count from a previous shift close.
    useEffect(() => {
        if (open) {
            setCounts(emptyCounts());
            setNote('');
            setSubmitting(false);
        }
    }, [open]);

    // Pull the expected-in-drawer total from the cash-drawer summary
    // endpoint when the modal opens. Best-effort: a failure just hides
    // the variance row so the cashier can still enter a count.
    useEffect(() => {
        if (!open || !registerId) return;
        let alive = true;
        (async () => {
            try {
                const res = await getJson(`/pos/register/${registerId}/cash-drawer/summary`);
                if (!alive) return;
                const summary = res?.summary || {};
                setExpected(Number.isFinite(Number(summary.expected_balance))
                    ? Number(summary.expected_balance) : null);
                setOpeningFloat(Number.isFinite(Number(summary.opening_float))
                    ? Number(summary.opening_float) : null);
                setCashSales(Number.isFinite(Number(summary.cash_sales))
                    ? Number(summary.cash_sales) : null);
            } catch (_e) {
                if (!alive) return;
                setExpected(null);
                setOpeningFloat(null);
                setCashSales(null);
            }
        })();
        return () => { alive = false; };
    }, [open, registerId]);

    const total = useMemo(() => {
        let sum = 0;
        for (const d of DENOMINATIONS()) {
            const c = Number(counts[d.code] || 0);
            if (Number.isFinite(c) && c > 0) sum += c * d.value;
        }
        // Round to 2dp — accumulating 1p/2p coins drifts in float.
        return Math.round(sum * 100) / 100;
    }, [counts]);

    const variance = expected != null ? Math.round((total - expected) * 100) / 100 : null;

    const setCount = useCallback((code, value) => {
        // Strip any non-digit (mobile numeric keyboards sometimes
        // type "." even for integer fields). Clamp to a sane upper
        // bound so a typo doesn't put 999999 into the running total.
        const cleaned = String(value).replace(/[^0-9]/g, '').slice(0, 4);
        setCounts((prev) => ({ ...prev, [code]: cleaned }));
    }, []);

    const clear = useCallback(() => {
        setCounts(emptyCounts());
    }, []);

    const dismiss = useCallback(() => {
        closeModal('cash-count');
    }, [closeModal]);

    const confirm = useCallback(async () => {
        if (typeof closeShift !== 'function') return;
        setSubmitting(true);
        try {
            const closed = await closeShift({ closingFloat: total, note });
            if (!closed) {
                // closeShift has already said why. Keep the count on screen
                // so the cashier can try again without counting twice.
                setSubmitting(false);
                return;
            }
            // closeShift surfaces its own EOD summary modal; close
            // ours so the EOD board isn't covered.
            closeModal('cash-count');
        } catch (e) {
            toast?.('error', e?.message || 'Failed to close the shift.', 4000);
            setSubmitting(false);
        }
    }, [closeShift, closeModal, note, toast, total]);

    if (!open) return null;

    // Friendly variance copy — "Short by £2.50", "Over by £0.20", or
    // "Matches expected to the penny." when zero.
    let varianceLabel = '';
    if (variance != null) {
        if (variance === 0) varianceLabel = 'Matches expected to the penny.';
        else if (variance < 0) varianceLabel = `Short by ${formatMoney(Math.abs(variance))}`;
        else varianceLabel = `Over by ${formatMoney(variance)}`;
    }

    return (
        <div className="pos-react-modal pos-react-cash-count" role="dialog" aria-modal="true" aria-label="Cash count">
            <div className="pos-react-modal__backdrop" onClick={busy || submitting ? undefined : dismiss} />
            <div className="pos-react-modal__panel pos-react-cash-count__panel">
                <header className="pos-react-modal__header">
                    <div className="pos-react-cash-count__title">
                        <BadgePoundSterling aria-hidden="true" size={20} strokeWidth={2.2} />
                        <h2>End of shift — cash count</h2>
                    </div>
                    <button type="button" onClick={dismiss} aria-label="Close" disabled={busy || submitting}>
                        <X aria-hidden="true" size={18} />
                    </button>
                </header>

                <p className="pos-react-cash-count__lead">
                    Count every denomination in the drawer. The total updates as you type.
                    Leave a denomination blank if you have none of it.
                </p>

                <div className="pos-react-cash-count__grid" role="group" aria-label="Denomination tally">
                    {DENOMINATIONS().map((d) => {
                        const qty = counts[d.code] || '';
                        const subtotal = (Number(qty || 0) * d.value);
                        return (
                            <label key={d.code} className={`pos-react-cash-count__row pos-react-cash-count__row--${d.kind}`}>
                                <span className="pos-react-cash-count__label">{d.label}</span>
                                <input
                                    type="text"
                                    inputMode="numeric"
                                    pattern="[0-9]*"
                                    value={qty}
                                    onChange={(e) => setCount(d.code, e.target.value)}
                                    placeholder="0"
                                    className="pos-react-cash-count__qty"
                                    aria-label={`${d.label} count`}
                                />
                                <span className="pos-react-cash-count__sub">
                                    {qty ? formatMoney(subtotal) : '—'}
                                </span>
                            </label>
                        );
                    })}
                </div>

                <div className="pos-react-cash-count__summary">
                    <dl>
                        {openingFloat != null && (
                            <>
                                <dt>Opening float</dt>
                                <dd>{formatMoney(openingFloat)}</dd>
                            </>
                        )}
                        {cashSales != null && cashSales > 0 && (
                            <>
                                <dt>Cash sales</dt>
                                <dd>+{formatMoney(cashSales)}</dd>
                            </>
                        )}
                        {expected != null && (
                            <>
                                <dt><strong>Expected</strong></dt>
                                <dd><strong>{formatMoney(expected)}</strong></dd>
                            </>
                        )}
                        <dt><strong>Counted</strong></dt>
                        <dd><strong>{formatMoney(total)}</strong></dd>
                    </dl>
                    {variance != null && (
                        <div className={`pos-react-cash-count__variance ${variance < 0
                            ? 'is-short'
                            : variance > 0
                                ? 'is-over'
                                : 'is-match'}`}>
                            {varianceLabel}
                        </div>
                    )}
                </div>

                <label className="pos-react-cash-count__note">
                    <span>Notes (optional)</span>
                    <textarea
                        rows={2}
                        value={note}
                        onChange={(e) => setNote(e.target.value.slice(0, 240))}
                        placeholder={`e.g. ${formatMoneyShort(20)} missing from till, reported to manager`}
                        maxLength={240}
                    />
                </label>

                <div className="pos-react-modal__actions pos-react-cash-count__actions">
                    <button type="button" className="pos-react-btn" onClick={clear} disabled={submitting}>
                        Clear count
                    </button>
                    <button type="button" className="pos-react-btn" onClick={dismiss} disabled={busy || submitting}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary"
                        onClick={confirm}
                        disabled={submitting}
                    >
                        {submitting ? 'Closing…' : `Close shift · ${formatMoney(total)}`}
                    </button>
                </div>
            </div>
        </div>
    );
}

function emptyCounts() {
    const next = {};
    for (const d of DENOMINATIONS()) next[d.code] = '';
    return next;
}
