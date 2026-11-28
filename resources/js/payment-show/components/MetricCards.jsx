import React from 'react';
import { CircleCheck, CircleX, Clock3, Coins, CreditCard, RotateCcw, Loader2 } from 'lucide-react';
import { Chip } from './bits';

const STATUS_ICONS = {
    good: CircleCheck,
    bad: CircleX,
    warn: Clock3,
    info: Loader2,
    muted: RotateCcw,
};

const ICONS = {
    amount: Coins,
    refunded: RotateCcw,
    available: CreditCard,
};

export default function MetricCards({ metrics }) {
    return (
        <div className="ps-metric-grid">
            {metrics.map((metric) => {
                const isStatus = metric.key === 'status';
                const Icon = isStatus
                    ? (STATUS_ICONS[metric.tone] ?? CircleCheck)
                    : (ICONS[metric.key] ?? Coins);

                return (
                    <div
                        key={metric.key}
                        className="ps-metric"
                        data-highlight={isStatus ? metric.tone : undefined}
                    >
                        <span className="ps-metric-icon"><Icon size={17} aria-hidden="true" /></span>
                        <div>
                            <p className="ps-metric-label">{metric.label}</p>
                            <p className="ps-metric-value" data-negative={metric.negative ? 'true' : undefined}>
                                {metric.value}
                                {isStatus && metric.chip && <Chip tone={metric.tone}>{metric.chip}</Chip>}
                            </p>
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
