import React from 'react';
import { ArrowDownRight, ArrowUpRight, Clock3, ShieldX, UserCheck, Users } from 'lucide-react';
import { formatClockDuration, formatNumber, formatShortDuration } from '../formatters';

function Delta({ current, previous, upIsGood = true, formatDiff }) {
    if (previous === null || previous === undefined || current === null || current === undefined) {
        return <span className="act-stat-delta is-flat">— vs yesterday</span>;
    }

    const diff = current - previous;
    if (diff === 0) {
        return <span className="act-stat-delta is-flat">Same as yesterday</span>;
    }

    const up = diff > 0;
    const good = up === upIsGood;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    const label = formatDiff
        ? formatDiff(diff)
        : previous > 0
            ? `${Math.round((Math.abs(diff) / previous) * 100)}%`
            : `${Math.abs(diff)}`;

    return (
        <span className={`act-stat-delta ${good ? 'is-good' : 'is-bad'}`}>
            <Icon size={13} aria-hidden="true" />
            {label} vs yesterday
        </span>
    );
}

export default function StatCards({ stats }) {
    if (!stats) {
        return null;
    }

    const cards = [
        {
            key: 'total',
            label: 'Total Check-Ins Today',
            icon: Users,
            tone: 'blue',
            value: formatNumber(stats.total?.value),
            delta: <Delta current={stats.total?.value} previous={stats.total?.previous} />,
        },
        {
            key: 'unique',
            label: 'Unique Members',
            icon: UserCheck,
            tone: 'green',
            value: formatNumber(stats.unique_members?.value),
            delta: <Delta current={stats.unique_members?.value} previous={stats.unique_members?.previous} />,
        },
        {
            key: 'denied',
            label: 'Denied Access Events',
            icon: ShieldX,
            tone: 'red',
            value: formatNumber(stats.denied?.value),
            delta: (
                <Delta
                    current={stats.denied?.value}
                    previous={stats.denied?.previous}
                    upIsGood={false}
                    formatDiff={(diff) => `${Math.abs(diff)}`}
                />
            ),
        },
        {
            key: 'duration',
            label: 'Average Visit Duration',
            icon: Clock3,
            tone: 'purple',
            value: formatClockDuration(stats.avg_duration_seconds?.value),
            delta: (
                <Delta
                    current={stats.avg_duration_seconds?.value}
                    previous={stats.avg_duration_seconds?.previous}
                    formatDiff={(diff) => formatShortDuration(diff)}
                />
            ),
        },
    ];

    return (
        <div className="act-stat-grid">
            {cards.map(({ key, label, icon: Icon, tone, value, delta }) => (
                <div key={key} className="act-card act-stat-card">
                    <span className={`act-stat-icon is-${tone}`}>
                        <Icon size={20} aria-hidden="true" />
                    </span>
                    <div className="act-stat-body">
                        <span className="act-stat-label">{label}</span>
                        <span className="act-stat-value">{value}</span>
                        {delta}
                    </div>
                </div>
            ))}
        </div>
    );
}
