import React from 'react';
import { Star } from 'lucide-react';

export function Avatar({ trainer, size = 44 }) {
    const dimensions = { width: size, height: size };

    return (
        <span className="trn-avatar" style={dimensions} data-status={trainer.status.key}>
            {trainer.photo_url
                ? <img src={trainer.photo_url} alt="" width={size} height={size} loading="lazy" />
                : <span aria-hidden="true">{trainer.initials}</span>}
            <span className="trn-avatar-dot" />
        </span>
    );
}

export function StatusPill({ status }) {
    return <span className="trn-pill" data-status={status.key}>{status.label}</span>;
}

/**
 * Ratings come from member feedback, so a trainer nobody has rated shows a dash
 * rather than a made-up score.
 */
export function Rating({ rating, showCount = false }) {
    if (!rating || rating.average === null) {
        return <span className="trn-rating trn-rating-empty">—</span>;
    }

    return (
        <span className="trn-rating">
            {rating.average.toFixed(1)}
            <Star size={12} aria-hidden="true" />
            {showCount && <span className="trn-rating-count">({rating.reviews})</span>}
        </span>
    );
}

export function Specialties({ items = [], limit = 3 }) {
    if (items.length === 0) {
        return <span className="trn-faint">No specialties set</span>;
    }

    const shown = items.slice(0, limit);
    const rest = items.length - shown.length;

    return (
        <span className="trn-tags">
            {shown.map((item) => <span className="trn-tag" key={item}>{item}</span>)}
            {rest > 0 && <span className="trn-tag trn-tag-more">+{rest}</span>}
        </span>
    );
}

export function WeekStrip({ days = [] }) {
    return (
        <div className="trn-week" role="list" aria-label="Sessions each day this week">
            {days.map((day) => (
                <div
                    className="trn-week-day"
                    role="listitem"
                    key={day.date}
                    data-today={day.is_today ? 'true' : 'false'}
                    data-busy={day.count > 0 ? 'true' : 'false'}
                >
                    <span className="trn-week-name">{day.weekday}</span>
                    <span className="trn-week-count">{day.count}</span>
                </div>
            ))}
        </div>
    );
}
