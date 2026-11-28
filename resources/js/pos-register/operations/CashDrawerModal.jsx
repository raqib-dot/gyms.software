// @ts-check
import React, { useEffect } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { relativeTime } from '../util/time.js';
import { formatMoney } from '../util/money.js';

const EVENT_TYPES = [
    { value: 'drop', label: 'Drop', tone: 'info', description: 'Pull excess cash for safekeeping' },
    { value: 'pickup', label: 'Pickup', tone: 'success', description: 'Add float mid-shift' },
    { value: 'paid_out', label: 'Paid out', tone: 'warn', description: 'Petty cash spent' },
    { value: 'paid_in', label: 'Paid in', tone: 'success', description: 'Cash back into the drawer' },
    { value: 'no_sale', label: 'No sale', tone: 'muted', description: 'Open drawer without a sale' },
];

/**
 * CashDrawerModal — at-a-glance ledger of cash-drawer events with an
 * inline form to record a new one. Backed by the cash-movements ledger,
 * which the shift activity feed reads too.
 *
 * Expected-balance projection (opening_float + cash_sales − drops +
 * pickups − paid_out + paid_in) is computed server-side so the cashier
 * sees the same number every device — useful right before close-of-day.
 */
export default function CashDrawerModal() {
    const open = useStore((s) => s.cashDrawer.open);
    const events = useStore(useShallow((s) => s.cashDrawer.events));
    const summary = useStore(useShallow((s) => s.cashDrawer.summary));
    const loading = useStore((s) => s.cashDrawer.loading);
    const refreshing = useStore((s) => s.cashDrawer.refreshing);
    const submitting = useStore((s) => s.cashDrawer.submitting);
    const error = useStore((s) => s.cashDrawer.error);
    const draft = useStore(useShallow((s) => s.cashDrawer.draft));

    const close = useStore((s) => s.cashDrawer.closeModal);
    const refresh = useStore((s) => s.cashDrawer.refresh);
    const setDraft = useStore((s) => s.cashDrawer.setDraft);
    const submit = useStore((s) => s.cashDrawer.submitEvent);

    useEffect(() => {
        if (!open) return undefined;
        const intervalId = setInterval(refresh, 30000);
        return () => clearInterval(intervalId);
    }, [open, refresh]);

    if (!open) return null;

    const activeType = EVENT_TYPES.find((t) => t.value === draft?.type) || EVENT_TYPES[0];

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Cash drawer">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>Cash drawer ledger</h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {refreshing && <span className="pos-react-modal__refresh-hint" aria-live="polite">Updating…</span>}
                        <button type="button" onClick={() => refresh()} className="pos-react-btn" title="Refresh">↻</button>
                        <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <section className="pos-react-cash-summary" aria-label="Cash balance">
                    <div className="pos-react-cash-stat">
                        <strong>{formatMoney(summary.opening_float || 0)}</strong>
                        <span>Opening float</span>
                    </div>
                    <div className="pos-react-cash-stat pos-react-cash-stat--success">
                        <strong>{formatMoney(summary.cash_sales || 0)}</strong>
                        <span>Cash sales</span>
                    </div>
                    <div className="pos-react-cash-stat">
                        <strong>{formatMoney(summary.drops || 0)}</strong>
                        <span>Drops</span>
                    </div>
                    <div className="pos-react-cash-stat">
                        <strong>{formatMoney(summary.pickups || 0)}</strong>
                        <span>Pickups</span>
                    </div>
                    <div className="pos-react-cash-stat">
                        <strong>{formatMoney(summary.paid_out || 0)}</strong>
                        <span>Paid out</span>
                    </div>
                    <div className="pos-react-cash-stat pos-react-cash-stat--primary">
                        <strong>{formatMoney(summary.expected || 0)}</strong>
                        <span>Expected in drawer</span>
                    </div>
                </section>

                <section className="pos-react-cash-form" aria-label="Record event">
                    <div className="pos-react-cash-form__type-grid" role="tablist">
                        {EVENT_TYPES.map((t) => (
                            <button
                                key={t.value}
                                type="button"
                                role="tab"
                                aria-selected={draft?.type === t.value}
                                className={`pos-react-chip pos-react-cash-form__type pos-react-cash-form__type--${t.tone} ${draft?.type === t.value ? 'is-active' : ''}`}
                                onClick={() => setDraft({ type: t.value })}
                            >
                                {t.label}
                            </button>
                        ))}
                    </div>
                    <p className="pos-react-cash-form__hint">{activeType.description}</p>
                    {draft?.type !== 'no_sale' && (
                        <label className="pos-react-field">
                            <span>Amount</span>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={draft?.amount || ''}
                                onChange={(e) => setDraft({ amount: e.target.value })}
                                placeholder="0.00"
                            />
                        </label>
                    )}
                    <label className="pos-react-field">
                        <span>Reason (optional)</span>
                        <input
                            type="text"
                            value={draft?.reason || ''}
                            onChange={(e) => setDraft({ reason: e.target.value })}
                            placeholder={draft?.type === 'paid_out' ? 'e.g. cleaning supplies' : 'e.g. mid-shift safe drop'}
                            maxLength={240}
                        />
                    </label>
                    {error && <div className="pos-react-banner pos-react-banner--error" role="alert">{error}</div>}
                    <button
                        type="button"
                        className="pos-react-btn pos-react-btn--primary"
                        onClick={() => submit()}
                        disabled={submitting}
                    >
                        {submitting ? 'Recording…' : '➕ Record event'}
                    </button>
                </section>

                <section className="pos-react-cash-events" aria-label="Recent events">
                    <header><h3>Recent events</h3></header>
                    {loading && events.length === 0 ? (
                        <div className="pos-react-empty">Loading events…</div>
                    ) : events.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>No drawer activity yet this shift.</strong>
                            <p>Record drops, pickups, paid-outs, or no-sale opens above.</p>
                        </div>
                    ) : (
                        <ul className="pos-react-cash-events__list">
                            {events.map((e) => (
                                <li key={e.id} className={`pos-react-cash-event pos-react-cash-event--${e.type}`}>
                                    <div className="pos-react-cash-event__id">
                                        <strong>{(EVENT_TYPES.find((t) => t.value === e.type) || { label: e.type }).label}</strong>
                                        {e.reason && <span>{e.reason}</span>}
                                    </div>
                                    <div className="pos-react-cash-event__meta">
                                        <span className="pos-react-cash-event__time" title={e.occurred_at || ''}>
                                            {relativeTime(e.occurred_at)}
                                        </span>
                                        {e.actor_name && <span className="pos-react-cash-event__actor">{e.actor_name}</span>}
                                    </div>
                                    {e.type !== 'no_sale' && (
                                        <strong className="pos-react-cash-event__amount">
                                            {formatMoney(e.amount)}
                                        </strong>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </div>
    );
}
