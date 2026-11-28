// @ts-check
import React from 'react';
import { useShallow } from 'zustand/react/shallow';
import { useStore } from '../hooks/useStore.js';
import { formatMoney } from '../util/money.js';

/**
 * End-of-day shift close summary. Comprehensive board the cashier
 * (or owner) can scan after closing the till:
 *  - Headline KPIs (sales count, revenue, avg ticket, shift length)
 *  - Cash drawer reconciliation (opening → cash taken → expected vs
 *    counted, with coloured short/over variance)
 *  - Payment-method breakdown
 *  - Service-mode and sales-channel splits
 *  - Top-selling items
 *  - Hourly takings sparkline so the cashier sees when peaks were
 *  - Refunds + voids notice when any
 *
 * Driven entirely by the shift.endOfDaySummary slot which the close-
 * shift endpoint populates with one round-trip.
 */
export default function EndOfDaySummary() {
    const summary = useStore(useShallow((s) => s.shift?.endOfDaySummary));
    const dismiss = useStore((s) => s.shift?.dismissSummary);

    if (!summary) return null;

    const paymentBreakdown = Array.isArray(summary.payments) ? summary.payments : [];
    const byService = Array.isArray(summary.by_service) ? summary.by_service : [];
    const byChannel = Array.isArray(summary.by_channel) ? summary.by_channel : [];
    const byHour = Array.isArray(summary.by_hour) ? summary.by_hour : [];
    const topItems = Array.isArray(summary.top_items) ? summary.top_items : [];
    const salesCount = Number(summary.sales_count ?? 0);
    const durationMin = Number(summary.duration_minutes ?? 0);
    const variance = Number(summary.variance ?? 0);

    return (
        <div className="pos-react-modal" role="dialog" aria-modal="true" aria-label="End of day summary">
            <div className="pos-react-modal__backdrop" onClick={() => dismiss?.()} />
            <div className="pos-react-modal__panel pos-react-modal__panel--wide">
                <header className="pos-react-modal__header">
                    <h2>End of day</h2>
                    <button type="button" onClick={() => dismiss?.()} aria-label="Close" className="pos-react-modal__close">✕</button>
                </header>

                <p className="pos-react-end-of-day__lead">
                    Shift {summary.session_id ? `#${summary.session_id}` : ''} closed.
                    {' '}{salesCount} {salesCount === 1 ? 'sale' : 'sales'} taken
                    {durationMin > 0 && (
                        <> over {formatDuration(durationMin)}</>
                    )}.
                </p>

                {/* Headline KPI row */}
                <section className="pos-react-end-of-day__kpis">
                    <Kpi label="Revenue" value={formatMoney(summary.total_revenue ?? 0)} />
                    <Kpi label="Net" value={formatMoney(summary.net_total ?? 0)} />
                    <Kpi label="Avg ticket" value={formatMoney(summary.average_ticket ?? 0)} />
                    <Kpi label="Sales" value={String(salesCount)} />
                </section>

                {/* Money summary — full breakdown */}
                <section className="pos-react-end-of-day__section">
                    <h3 className="pos-react-section-title">Takings</h3>
                    <dl className="pos-react-end-of-day__totals">
                        <dt>Subtotal</dt><dd>{formatMoney(summary.subtotal_total ?? 0)}</dd>
                        {Number(summary.discount_total ?? 0) > 0 && (
                            <>
                                <dt>Discounts</dt><dd>−{formatMoney(summary.discount_total)}</dd>
                            </>
                        )}
                        <dt>Tax</dt><dd>{formatMoney(summary.tax_total ?? 0)}</dd>
                        <dt><strong>Total revenue</strong></dt>
                        <dd><strong>{formatMoney(summary.total_revenue ?? 0)}</strong></dd>
                    </dl>
                </section>

                {/* Payment-method breakdown */}
                {paymentBreakdown.length > 0 && (
                    <section className="pos-react-end-of-day__section">
                        <h3 className="pos-react-section-title">Payments by method</h3>
                        <ul className="pos-react-end-of-day__methods">
                            {paymentBreakdown.map((p) => (
                                <li key={p.method}>
                                    <span style={{ textTransform: 'capitalize' }}>{p.method}</span>
                                    <span className="pos-react-end-of-day__count">×{p.count ?? 0}</span>
                                    <span>{formatMoney(p.amount ?? 0)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {/* Cash drawer reconciliation */}
                {(summary.opening_float != null
                    || summary.closing_float != null
                    || summary.cash_taken != null
                    || summary.expected_in_drawer != null) && (
                    <section className="pos-react-end-of-day__section">
                        <h3 className="pos-react-section-title">Cash drawer</h3>
                        <dl className="pos-react-end-of-day__totals">
                            {summary.opening_float != null && (
                                <>
                                    <dt>Opening float</dt><dd>{formatMoney(summary.opening_float)}</dd>
                                </>
                            )}
                            {summary.cash_taken != null && (
                                <>
                                    <dt>Cash taken</dt><dd>+{formatMoney(summary.cash_taken)}</dd>
                                </>
                            )}
                            {summary.expected_in_drawer != null && (
                                <>
                                    <dt><strong>Expected</strong></dt>
                                    <dd><strong>{formatMoney(summary.expected_in_drawer)}</strong></dd>
                                </>
                            )}
                            {summary.closing_float != null && (
                                <>
                                    <dt>Counted</dt>
                                    <dd>{formatMoney(summary.closing_float)}</dd>
                                </>
                            )}
                            {summary.variance != null && variance !== 0 && (
                                <>
                                    <dt>
                                        <strong className={variance < 0 ? 'pos-react-end-of-day__var-short' : 'pos-react-end-of-day__var-over'}>
                                            {variance < 0 ? 'Short by' : 'Over by'}
                                        </strong>
                                    </dt>
                                    <dd>
                                        <strong className={variance < 0 ? 'pos-react-end-of-day__var-short' : 'pos-react-end-of-day__var-over'}>
                                            {formatMoney(Math.abs(variance))}
                                        </strong>
                                    </dd>
                                </>
                            )}
                        </dl>
                    </section>
                )}

                {/* Service mode + Sales channel splits — side by side */}
                {(byService.length > 0 || byChannel.length > 0) && (
                    <section className="pos-react-end-of-day__section pos-react-end-of-day__splits">
                        {byService.length > 0 && (
                            <div className="pos-react-end-of-day__split-card">
                                <h3 className="pos-react-section-title">By service mode</h3>
                                <BarList rows={byService.map((r) => ({
                                    label: humaniseMode(r.mode),
                                    count: r.count,
                                    value: r.revenue,
                                }))} />
                            </div>
                        )}
                        {byChannel.length > 0 && (
                            <div className="pos-react-end-of-day__split-card">
                                <h3 className="pos-react-section-title">By sales channel</h3>
                                <BarList rows={byChannel.map((r) => ({
                                    label: humaniseMode(r.channel),
                                    count: r.count,
                                    value: r.revenue,
                                }))} />
                            </div>
                        )}
                    </section>
                )}

                {/* Top items */}
                {topItems.length > 0 && (
                    <section className="pos-react-end-of-day__section">
                        <h3 className="pos-react-section-title">Top sellers</h3>
                        <ul className="pos-react-end-of-day__methods">
                            {topItems.map((it, idx) => (
                                <li key={`${it.product_name}-${idx}`}>
                                    <span>{it.product_name}</span>
                                    <span className="pos-react-end-of-day__count">×{it.qty ?? 0}</span>
                                    <span>{formatMoney(it.revenue ?? 0)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {/* Hourly takings sparkline */}
                {byHour.length > 0 && (
                    <section className="pos-react-end-of-day__section">
                        <h3 className="pos-react-section-title">Hourly takings</h3>
                        <HourlySparkline rows={byHour} />
                    </section>
                )}

                {/* Voids + refunds — small footer note */}
                {(Number(summary.voided_count || 0) > 0 || Number(summary.refund_count || 0) > 0) && (
                    <section className="pos-react-end-of-day__section">
                        <p className="pos-react-end-of-day__note">
                            {Number(summary.voided_count || 0) > 0 && (
                                <>
                                    {summary.voided_count} voided sale{Number(summary.voided_count) === 1 ? '' : 's'} ·
                                    {' '}{formatMoney(summary.voided_total ?? 0)} not included in revenue.
                                </>
                            )}
                            {Number(summary.refund_count || 0) > 0 && (
                                <>
                                    {Number(summary.voided_count || 0) > 0 && <br />}
                                    {summary.refund_count} refund{Number(summary.refund_count) === 1 ? '' : 's'} processed,
                                    {' '}totalling {formatMoney(summary.refund_total ?? 0)}.
                                </>
                            )}
                        </p>
                    </section>
                )}

                <footer className="pos-react-end-of-day__footer">
                    <button
                        type="button"
                        className="pos-react-modal__action pos-react-modal__action--primary"
                        onClick={() => window.print()}
                        title="Print this summary"
                    >
                        🖨 Print
                    </button>
                    <button
                        type="button"
                        className="pos-react-modal__action pos-react-modal__action--secondary"
                        onClick={() => dismiss?.()}
                    >
                        Done
                    </button>
                </footer>
            </div>
        </div>
    );
}

function Kpi({ label, value }) {
    return (
        <div className="pos-react-end-of-day__kpi">
            <span className="pos-react-end-of-day__kpi-label">{label}</span>
            <span className="pos-react-end-of-day__kpi-value">{value}</span>
        </div>
    );
}

/**
 * Tiny horizontal bar list — label + bar (width proportional to row's
 * value) + value + count. Used for service-mode + channel splits.
 */
function BarList({ rows }) {
    const max = Math.max(0, ...rows.map((r) => Number(r.value || 0)));
    return (
        <ul className="pos-react-end-of-day__bars">
            {rows.map((r, idx) => {
                const w = max > 0 ? Math.max(4, Math.round((Number(r.value || 0) / max) * 100)) : 0;
                return (
                    <li key={`${r.label}-${idx}`}>
                        <span className="pos-react-end-of-day__bar-label">{r.label}</span>
                        <div className="pos-react-end-of-day__bar-track">
                            <div className="pos-react-end-of-day__bar-fill" style={{ width: `${w}%` }} />
                        </div>
                        <span className="pos-react-end-of-day__bar-meta">
                            ×{r.count ?? 0} · {formatMoney(r.value ?? 0)}
                        </span>
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * Vertical bars for hourly takings. One column per recorded hour
 * sorted ascending — height scales to the peak hour. Hovering a column
 * shows the absolute count + revenue via title.
 */
function HourlySparkline({ rows }) {
    const max = Math.max(0, ...rows.map((r) => Number(r.revenue || 0)));
    return (
        <div className="pos-react-end-of-day__sparkline">
            {rows.map((r) => {
                const h = max > 0 ? Math.max(4, Math.round((Number(r.revenue || 0) / max) * 100)) : 0;
                const isPeak = Number(r.revenue || 0) === max && max > 0;
                return (
                    <div
                        key={r.hour}
                        className={`pos-react-end-of-day__spark-col${isPeak ? ' is-peak' : ''}`}
                        title={`${formatHour(r.hour)} — ${r.count} sale${r.count === 1 ? '' : 's'} · ${formatMoney(r.revenue)}`}
                    >
                        <div className="pos-react-end-of-day__spark-bar" style={{ height: `${h}%` }} />
                        <span className="pos-react-end-of-day__spark-hour">{formatHour(r.hour, true)}</span>
                    </div>
                );
            })}
        </div>
    );
}

function humaniseMode(code) {
    if (!code) return 'Other';
    const s = String(code).replace(/_/g, ' ');
    return s.charAt(0).toUpperCase() + s.slice(1);
}

function formatHour(h, compact = false) {
    const hour = Math.max(0, Math.min(23, Number(h) || 0));
    if (compact) return `${hour}`;
    const next = (hour + 1) % 24;
    return `${String(hour).padStart(2, '0')}–${String(next).padStart(2, '0')}`;
}

function formatDuration(minutes) {
    if (!minutes || minutes < 1) return 'less than a minute';
    if (minutes < 60) return `${minutes}m`;
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return m === 0 ? `${h}h` : `${h}h ${m}m`;
}
