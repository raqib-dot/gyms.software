import React from 'react';
import { AlertTriangle, CalendarClock, Flag, Gauge, Users } from 'lucide-react';
import { formatCount } from './advancedShared.jsx';

/**
 * Five KPI cards across the top of the Advanced tab. Every value comes
 * from the backend overview payload; metrics the platform cannot measure
 * (e.g. cache hit rate without Redis) render as "Not available".
 */
export default function AdvancedOverview({ overview, onOpenFlags, onOpenFailedJobs, errorReportsUrl }) {
    const flags = overview.featureFlags || {};
    const tasks = overview.scheduledTasks || null;
    const hitRate = overview.cacheHitRate || null;
    const workers = overview.workers || {};

    const cards = [
        {
            key: 'flags',
            icon: Flag,
            accent: 'blue',
            label: 'Feature Flags',
            value: formatCount(flags.total),
            sub: `${formatCount(flags.enabled)} Enabled • ${formatCount(flags.disabled)} Disabled`,
            tooltip: 'Platform feature flags managed on this page. Each one is enforced server-side.',
            onClick: onOpenFlags,
        },
        {
            key: 'scheduled',
            icon: CalendarClock,
            accent: 'purple',
            label: 'Scheduled Jobs',
            value: tasks ? formatCount(tasks.count) : 'Not available',
            sub: tasks ? 'registered with the scheduler' : 'scheduler could not be read',
            tooltip: 'Tasks registered with the Laravel scheduler, read live from the schedule definition.',
        },
        {
            key: 'cache',
            icon: Gauge,
            accent: 'green',
            label: 'Cache Hit Rate',
            value: hitRate ? `${hitRate.ratePct}%` : 'Not available',
            sub: hitRate
                ? `${formatCount(hitRate.hits)} hits • ${formatCount(hitRate.misses)} misses`
                : 'needs a Redis cache store',
            tooltip: 'Redis keyspace hit rate. Only measurable when Redis backs the application cache.',
        },
        {
            key: 'workers',
            icon: Users,
            accent: 'blue',
            label: 'Active Workers',
            value: formatCount(workers.active),
            sub: workers.paused ? 'Workers paused from settings' : (workers.mode || 'Scheduled worker'),
            subTone: workers.paused ? 'is-bad' : '',
            tooltip: 'The self-healing queue worker the scheduler starts every minute on this node.',
        },
        {
            key: 'errors',
            icon: AlertTriangle,
            accent: 'red',
            label: 'Error Alerts',
            value: overview.errorAlerts === null || overview.errorAlerts === undefined
                ? 'Not available'
                : formatCount(overview.errorAlerts),
            sub: 'errors in the latest log',
            tooltip: 'ERROR entries near the end of the newest application log. Click to open Error Reports.',
            href: errorReportsUrl,
        },
    ];

    return (
        <div className="sys-int-metrics sys-adv-metrics" role="list" aria-label="Advanced overview metrics">
            {cards.map(({ key, icon: Icon, accent, label, value, sub, subTone = '', tooltip, onClick, href }) => {
                const body = (
                    <>
                        <span className={`sys-int-metric-icon is-${accent}`} aria-hidden="true">
                            <Icon size={16} />
                        </span>
                        <div className="sys-int-metric-body">
                            <span className="sys-int-metric-label">{label}</span>
                            <span className="sys-int-metric-value">{value}</span>
                            <span className={`sys-int-metric-sub ${subTone}`}>{sub}</span>
                        </div>
                    </>
                );

                if (href) {
                    return (
                        <a key={key} className="sys-int-metric sys-adv-metric-link" role="listitem" title={tooltip} href={href}>
                            {body}
                        </a>
                    );
                }

                if (onClick) {
                    return (
                        <button key={key} type="button" className="sys-int-metric sys-adv-metric-link" role="listitem" title={tooltip} onClick={onClick}>
                            {body}
                        </button>
                    );
                }

                return (
                    <div key={key} className="sys-int-metric" role="listitem" title={tooltip}>
                        {body}
                    </div>
                );
            })}
        </div>
    );
}
