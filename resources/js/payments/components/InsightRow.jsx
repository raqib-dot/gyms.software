import React from 'react';
import { Activity, CalendarClock, CircleAlert, PieChart } from 'lucide-react';

const RADIUS = 52;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;

function RangeSelect({ label, value, options, onChange }) {
    if (!options || options.length === 0) {
        return null;
    }

    return (
        <label className="pay-card-range">
            <span className="pay-sr-only">{label}</span>
            <select value={value ?? ''} onChange={(event) => onChange(Number(event.target.value))}>
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </label>
    );
}

function CardHead({ icon: Icon, title, children }) {
    return (
        <header className="pay-card-head">
            <h3><Icon size={15} aria-hidden="true" />{title}</h3>
            {children}
        </header>
    );
}

function EmptyNote({ children }) {
    return <p className="pay-card-empty">{children}</p>;
}

/**
 * A ring of the three settlement outcomes, with the success rate in the middle.
 */
function HealthDonut({ health }) {
    let offset = 0;

    const segments = (health.slices ?? [])
        .filter((slice) => slice.share > 0)
        .map((slice) => {
            const length = (slice.share / 100) * CIRCUMFERENCE;
            const segment = {
                key: slice.key,
                tone: slice.tone,
                dash: `${length} ${CIRCUMFERENCE - length}`,
                offset: -offset,
            };
            offset += length;

            return segment;
        });

    return (
        <div className="pay-donut-wrap">
            <svg className="pay-donut" viewBox="0 0 140 140" role="img" aria-label={`${health.rate_label} of settled payments went through`}>
                <circle className="pay-donut-track" cx="70" cy="70" r={RADIUS} />
                {segments.map((segment) => (
                    <circle
                        key={segment.key}
                        className="pay-donut-arc"
                        data-tone={segment.tone}
                        cx="70"
                        cy="70"
                        r={RADIUS}
                        strokeDasharray={segment.dash}
                        strokeDashoffset={segment.offset}
                    />
                ))}
                <text className="pay-donut-value" x="70" y="66">{health.rate_label}</text>
                <text className="pay-donut-caption" x="70" y="84">went through</text>
            </svg>

            <ul className="pay-donut-legend">
                {(health.slices ?? []).map((slice) => (
                    <li key={slice.key}>
                        <span className="pay-dot" data-tone={slice.tone} aria-hidden="true" />
                        <span className="pay-legend-label">{slice.label}</span>
                        <span className="pay-legend-value">{slice.amount}</span>
                        <span className="pay-legend-share">{slice.count}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export default function InsightRow({ insights, ranges, options, onRange }) {
    const health = insights.health ?? {};
    const failures = insights.failures ?? {};
    const upcoming = insights.upcoming ?? {};
    const activity = insights.activity ?? [];

    return (
        <section className="pay-insight-row" aria-label="Payment insights">
            <article className="pay-panel pay-card">
                <CardHead icon={PieChart} title="How collection is going">
                    <RangeSelect
                        label="Health range"
                        value={ranges.health}
                        options={options.lookback}
                        onChange={(value) => onRange({ health: value })}
                    />
                </CardHead>
                {health.total > 0
                    ? <HealthDonut health={health} />
                    : <EmptyNote>No payments in this window yet.</EmptyNote>}
            </article>

            <article className="pay-panel pay-card">
                <CardHead icon={CircleAlert} title="Why payments failed">
                    <RangeSelect
                        label="Failure range"
                        value={ranges.failure}
                        options={options.lookback}
                        onChange={(value) => onRange({ failure: value })}
                    />
                </CardHead>
                {(failures.reasons ?? []).length > 0 ? (
                    <ul className="pay-reason-list">
                        {failures.reasons.map((reason) => (
                            <li key={reason.label}>
                                <div className="pay-reason-head">
                                    <span className="pay-reason-label">{reason.label}</span>
                                    <span className="pay-reason-share">{reason.share_label}</span>
                                    <span className="pay-reason-amount">{reason.amount}</span>
                                </div>
                                <div className="pay-bar-track">
                                    <span className="pay-bar-fill" data-tone="bad" style={{ width: `${reason.share}%` }} />
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <EmptyNote>Nothing failed in this window.</EmptyNote>
                )}
            </article>

            <article className="pay-panel pay-card">
                <CardHead icon={CalendarClock} title="Due to be collected">
                    <RangeSelect
                        label="Upcoming range"
                        value={ranges.upcoming}
                        options={options.lookahead}
                        onChange={(value) => onRange({ upcoming: value })}
                    />
                </CardHead>
                {(upcoming.days ?? []).length > 0 ? (
                    <>
                        <p className="pay-card-lede">
                            {upcoming.total_amount} across {upcoming.total_count}{' '}
                            {upcoming.total_count === 1 ? 'payment' : 'payments'}
                        </p>
                        <ul className="pay-upcoming-list">
                            {upcoming.days.map((day) => (
                                <li key={day.date}>
                                    <span className="pay-upcoming-day">{day.label}</span>
                                    <div className="pay-bar-track">
                                        <span className="pay-bar-fill" data-tone="info" style={{ width: `${day.share}%` }} />
                                    </div>
                                    <span className="pay-upcoming-count">{day.count}</span>
                                    <span className="pay-upcoming-amount">{day.amount}</span>
                                </li>
                            ))}
                        </ul>
                    </>
                ) : (
                    <EmptyNote>Nothing scheduled in this window.</EmptyNote>
                )}
            </article>

            <article className="pay-panel pay-card">
                <CardHead icon={Activity} title="Latest activity" />
                {activity.length > 0 ? (
                    <ul className="pay-activity-list">
                        {activity.map((entry) => (
                            <li key={entry.id}>
                                <span className="pay-dot" data-tone={entry.tone} aria-hidden="true" />
                                <a className="pay-activity-title" href={entry.url}>{entry.title}</a>
                                <span className="pay-activity-member">{entry.member}</span>
                                <span className="pay-activity-amount">{entry.amount}</span>
                                <span className="pay-activity-when">{entry.when}</span>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <EmptyNote>No payments recorded yet.</EmptyNote>
                )}
            </article>
        </section>
    );
}
