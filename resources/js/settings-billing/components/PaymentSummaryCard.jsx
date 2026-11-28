import React from 'react';
import { RefreshCw, TrendingDown, TrendingUp } from 'lucide-react';
import { Card, Select, Spinner } from './ui.jsx';

const DELTA_ICONS = { up: TrendingUp, down: TrendingDown };

export default function PaymentSummaryCard({ summary, periods, loading, onPeriodChange, onRefresh }) {
    if (!summary) {
        return null;
    }

    const DeltaIcon = DELTA_ICONS[summary.revenue?.delta?.direction];

    return (
        <Card
            id="gb-summary"
            title="Payment summary"
            action={(
                <div className="gb-summary-actions">
                    <Select
                        id="gb-summary-period"
                        value={summary.period}
                        options={periods ?? []}
                        onChange={onPeriodChange}
                        aria-label="Summary period"
                    />
                    <button
                        type="button"
                        className="gb-icon-btn"
                        onClick={onRefresh}
                        disabled={loading}
                        title="Ask the providers again"
                        aria-label="Refresh provider figures"
                    >
                        {loading ? <Spinner size={14} /> : <RefreshCw size={14} aria-hidden="true" />}
                    </button>
                </div>
            )}
        >
            <div className="gb-revenue">
                <p className="gb-revenue-label">{summary.revenue.label}</p>
                <div className="gb-revenue-figure">
                    <strong>{summary.revenue.value}</strong>
                    {summary.revenue.delta ? (
                        <span className={`gb-delta is-${summary.revenue.delta.direction}`}>
                            {DeltaIcon ? <DeltaIcon size={13} aria-hidden="true" /> : null}
                            {summary.revenue.delta.label}
                            <span>{summary.revenue.delta.note}</span>
                        </span>
                    ) : null}
                </div>
            </div>

            <ul className="gb-bars">
                {summary.bars.map((bar) => (
                    <li key={bar.key}>
                        <div className="gb-bar-head">
                            <span>{bar.label}</span>
                            <strong>{bar.value}</strong>
                        </div>
                        <div className={`gb-bar is-${bar.tone}`} role="presentation">
                            <span style={{ width: `${Math.max(0, Math.min(100, bar.fill))}%` }} />
                        </div>
                        {bar.note ? <p className="gb-bar-note">{bar.note}</p> : null}
                    </li>
                ))}
            </ul>
        </Card>
    );
}
