import React from 'react';
import { CalendarDays, ChartPie, Ticket, TrendingDown, TrendingUp, Users } from 'lucide-react';
import { IconTile } from './bits';

function Trend({ value }) {
    if (value === null || value === undefined || value === 0) {
        return null;
    }

    const direction = value > 0 ? 'up' : 'down';
    const Icon = value > 0 ? TrendingUp : TrendingDown;

    return (
        <span className="csd-metric-trend" data-direction={direction}>
            <Icon size={13} aria-hidden="true" />
            {value > 0 ? `${value}%` : `${Math.abs(value)}%`}
            <span className="csd-metric-trend-note">vs last month</span>
        </span>
    );
}

function MetricCard({ icon, tone, label, value, trend }) {
    return (
        <article className="csd-metric">
            <IconTile icon={icon} tone={tone} size={17} />
            <div>
                <p className="csd-metric-label" style={{ margin: '0 0 5px' }}>{label}</p>
                <p className="csd-metric-value" style={{ margin: 0 }}>{value}</p>
            </div>
            <Trend value={trend} />
        </article>
    );
}

export default function MetricCards({ metrics }) {
    return (
        <div className="csd-metrics">
            <MetricCard
                icon={CalendarDays}
                tone="blue"
                label="Sessions This Month"
                value={metrics.sessions.value}
                trend={metrics.sessions.trend}
            />
            <MetricCard
                icon={Users}
                tone="green"
                label="Avg. Attendance"
                value={metrics.avgAttendance.value ?? '—'}
                trend={metrics.avgAttendance.trend}
            />
            <MetricCard
                icon={ChartPie}
                tone="orange"
                label="Occupancy Rate"
                value={metrics.occupancy.value !== null ? `${metrics.occupancy.value}%` : '—'}
                trend={metrics.occupancy.trend}
            />
            <MetricCard
                icon={Ticket}
                tone="purple"
                label="Active Bookings"
                value={metrics.activeBookings.value}
                trend={metrics.activeBookings.trend}
            />
        </div>
    );
}
