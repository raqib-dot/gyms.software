// @ts-check
import React, { useEffect, useRef } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney, breakdownChange } from '../util/money.js';

/**
 * Final "Confirm cash sale" guard. Pops over the checkout just before a CASH
 * sale is rung up, so a stray tap on "Complete sale" can't book a cash payment
 * by accident. The register's owner switches it on/off in POS Settings →
 * Registers → POS / Cashier; when off, completeCashSale() never sets
 * `checkout.cashConfirm` and this never renders.
 *
 * The cashier must actively tap the affirmative — Cancel holds focus, so a
 * reflexive Enter cannot ring the sale up. Cancel returns to the tender screen
 * with the cart intact; because the sale was never recorded, a mistaken tap
 * needs no "undo" — backing out here IS the undo. Once committed, a sale can
 * still be reversed from the Order Hub (Void / Refund).
 */
export default function CashConfirmModal() {
    const pending = useStore(useShallow((s) => s.checkout?.cashConfirm));
    const busy = useStore((s) => s.checkout?.busy);
    const confirm = useStore((s) => s.checkout?.confirmCashSale);
    const cancel = useStore((s) => s.checkout?.cancelCashConfirm);
    const cancelRef = useRef(null);

    // Focus Cancel on open so a reflexive Enter doesn't blow straight through
    // the guard — the cashier has to deliberately move to the confirm button.
    useEffect(() => {
        if (pending) {
            requestAnimationFrame(() => cancelRef.current?.focus());
        }
    }, [pending]);

    if (!pending) return null;

    const grand = Number(pending.grand) || 0;
    const tendered = Number(pending.tendered) || 0;
    const change = Number(pending.change) || 0;
    const coins = change > 0 ? breakdownChange(change) : [];

    return (
        <div
            className="pos-react-modal pos-react-cash-confirm"
            role="dialog"
            aria-modal="true"
            aria-labelledby="cash-confirm-title"
        >
            <div className="pos-react-modal__backdrop" onClick={busy ? undefined : cancel} />
            <div className="pos-react-modal__panel pos-react-modal__panel--narrow pos-react-cash-confirm__panel">
                <header className="pos-react-modal__header pos-react-cash-confirm__header">
                    <h2 id="cash-confirm-title">
                        <span aria-hidden="true" className="pos-react-cash-confirm__badge">💵</span>
                        Confirm cash sale
                    </h2>
                </header>

                <div className="pos-react-cash-confirm__body">
                    <p className="pos-react-cash-confirm__lede">
                        Take <strong>{formatMoney(grand)}</strong> in cash for this sale?
                    </p>
                    <div className="pos-react-cash-confirm__figures">
                        <div>
                            <span>Total</span>
                            <strong>{formatMoney(grand)}</strong>
                        </div>
                        <div>
                            <span>Cash received</span>
                            <strong>{formatMoney(tendered)}</strong>
                        </div>
                        <div className={`pos-react-cash-confirm__change ${change > 0 ? 'is-due' : ''}`}>
                            <span>Change to give</span>
                            <strong>{formatMoney(change)}</strong>
                        </div>
                    </div>
                    {coins.length > 0 && (
                        <div className="pos-react-cash-confirm__coins" aria-label="Change breakdown">
                            {coins.map((b) => (
                                <span key={b.label} className="pos-react-checkout__hero-coin">
                                    {b.count}<span aria-hidden="true">×</span>{b.label}
                                </span>
                            ))}
                        </div>
                    )}
                </div>

                <footer className="pos-react-cash-confirm__footer">
                    <button
                        type="button"
                        ref={cancelRef}
                        className="pos-react-btn pos-react-btn--ghost"
                        onClick={cancel}
                        disabled={busy}
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary pos-react-cash-confirm__go"
                        onClick={confirm}
                        disabled={busy}
                    >
                        {busy ? 'Completing…' : `Confirm cash · ${formatMoney(grand)}`}
                    </button>
                </footer>
            </div>
        </div>
    );
}
