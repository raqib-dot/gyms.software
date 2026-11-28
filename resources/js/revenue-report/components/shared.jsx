import React from 'react';
import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react';

/**
 * Movement badge: arrow + percentage. `invert` flips the colors for values
 * where going up is bad (refunds).
 */
export function Delta({ delta, invert = false, compareLabel = null }) {
    if (!delta) {
        return compareLabel ? <span className="rr-delta-note">{compareLabel}</span> : null;
    }

    const good = invert ? delta.direction === 'down' : delta.direction === 'up';
    const tone = delta.direction === 'flat' ? 'is-flat' : (good ? 'is-good' : 'is-bad');
    const Icon = delta.direction === 'up' ? ArrowUpRight : (delta.direction === 'down' ? ArrowDownRight : Minus);

    return (
        <>
            <span className={`rr-delta ${tone}`}>
                <Icon size={13} />
                {delta.pct}{delta.unit}
            </span>
            {compareLabel && <span className="rr-delta-note">{compareLabel}</span>}
        </>
    );
}
