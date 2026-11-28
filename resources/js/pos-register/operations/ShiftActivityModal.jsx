// @ts-check
import React, { useEffect, useMemo } from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { relativeTime } from '../util/time.js';
import { formatMoney } from '../util/money.js';

const FILTERS = [
    { value: 'all', label: 'Everything' },
    { value: 'sales', label: 'Sales' },
    { value: 'cash', label: 'Cash events' },
    { value: 'mods', label: 'Voids / refunds' },
];

/**
 * ShiftActivityModal — chronological feed of everything notable this
 * shift: sales, voids, refunds, cash-drawer events, holds, recalls.
 * Cross-source so a manager can skim and catch unusual patterns (lots
 * of voids back-to-back, mid-shift drops without pickups, etc).
 */
export default function ShiftActivityModal() {
    const open = useStore((s) => s.shiftActivity.open);
    const events = useStore(useShallow((s) => s.shiftActivity.events));
    const counts = useStore(useShallow((s) => s.shiftActivity.counts));
    const shift = useStore(useShallow((s) => s.shiftActivity.shift));
    const filter = useStore((s) => s.shiftActivity.filter);
    const loading = useStore((s) => s.shiftActivity.loading);
    const refreshing = useStore((s) => s.shiftActivity.refreshing);
    const error = useStore((s) => s.shiftActivity.error);

    const close = useStore((s) => s.shiftActivity.closeModal);
    const refresh = useStore((s) => s.shiftActivity.refresh);
    const setFilter = useStore((s) => s.shiftActivity.setFilter);

    useEffect(() => {
        if (!open) return undefined;
        const intervalId = setInterval(refresh, 25000);
        return () => clearInterval(intervalId);
    }, [open, refresh]);

    const filteredEvents = useMemo(() => {
        if (!events) return [];
        switch (filter) {
            case 'sales':
                return events.filter((e) => e.type === 'sale');
            case 'cash':
                return events.filter((e) => ['drop', 'pickup', 'paid_out', 'paid_in', 'no_sale'].includes(e.type));
            case 'mods':
                return events.filter((e) => ['void', 'refund'].includes(e.type));
            case 'all':
            default:
                return events;
        }
    }, [events, filter]);

    if (!open) return null;

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="Shift activity">
            <div className="pos-react-modal__backdrop" onClick={close} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>
                        Shift activity
                        {shift && <small style={{ marginLeft: '0.6rem', fontWeight: 400, color: 'var(--pos-react-muted)' }}>
                            since {relativeTime(shift.opened_at)} · {shift.opened_by}
                        </small>}
                    </h2>
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                        {refreshing && <span className="pos-react-modal__refresh-hint" aria-live="polite">Updating…</span>}
                        <button type="button" onClick={() => refresh()} className="pos-react-btn" title="Refresh">↻</button>
                        <button type="button" onClick={close} aria-label="Close" className="pos-react-modal__close">✕</button>
                    </div>
                </header>

                <section className="pos-react-shift-counts" aria-label="Headline counts">
                    <div className="pos-react-shift-stat pos-react-shift-stat--success">
                        <strong>{counts.sales}</strong>
                        <span>Sales</span>
                    </div>
                    <div className={`pos-react-shift-stat ${counts.voids > 0 ? 'pos-react-shift-stat--danger' : ''}`}>
                        <strong>{counts.voids}</strong>
                        <span>Voids</span>
                    </div>
                    <div className={`pos-react-shift-stat ${counts.refunds > 0 ? 'pos-react-shift-stat--warn' : ''}`}>
                        <strong>{counts.refunds}</strong>
                        <span>Refunds</span>
                    </div>
                    <div className="pos-react-shift-stat">
                        <strong>{counts.drops + counts.pickups + counts.paid_out + counts.no_sale}</strong>
                        <span>Cash events</span>
                    </div>
                    <div className="pos-react-shift-stat">
                        <strong>{counts.holds + counts.recalls}</strong>
                        <span>Holds / recalls</span>
                    </div>
                </section>

                <nav className="pos-react-shift-filters" role="tablist" aria-label="Filter">
                    {FILTERS.map((f) => (
                        <button
                            key={f.value}
                            type="button"
                            role="tab"
                            aria-selected={filter === f.value}
                            className={`pos-react-chip ${filter === f.value ? 'is-active' : ''}`}
                            onClick={() => setFilter(f.value)}
                        >
                            {f.label}
                        </button>
                    ))}
                </nav>

                {error && (
                    <div className="pos-react-banner pos-react-banner--error" role="alert">
                        {error}
                    </div>
                )}

                <section className="pos-react-shift-list" aria-label="Activity feed">
                    {loading && filteredEvents.length === 0 ? (
                        <div className="pos-react-empty">Loading activity…</div>
                    ) : !shift ? (
                        <div className="pos-react-empty">
                            <strong>No shift open.</strong>
                            <p>Open a shift to begin tracking activity here.</p>
                        </div>
                    ) : filteredEvents.length === 0 ? (
                        <div className="pos-react-empty">
                            <strong>Nothing matches that filter.</strong>
                            <p>Try one of the other filters.</p>
                        </div>
                    ) : (
                        filteredEvents.map((e) => (
                            <article key={e.id} className={`pos-react-shift-event pos-react-shift-event--${e.tone || 'muted'}`}>
                                <div className="pos-react-shift-event__id">
                                    <strong>{e.label}</strong>
                                    {e.actor_name && <span className="pos-react-shift-event__actor">{e.actor_name}</span>}
                                </div>
                                <div className="pos-react-shift-event__meta">
                                    <span className="pos-react-shift-event__time" title={e.occurred_at || ''}>
                                        {relativeTime(e.occurred_at)}
                                    </span>
                                </div>
                                {e.amount > 0 && (
                                    <strong className="pos-react-shift-event__amount">{formatMoney(e.amount)}</strong>
                                )}
                            </article>
                        ))
                    )}
                </section>
            </div>
        </div>
    );
}
