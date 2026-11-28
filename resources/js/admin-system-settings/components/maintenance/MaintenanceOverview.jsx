import React from 'react';
import { CalendarClock, DatabaseBackup, History, ListChecks, ShieldCheck } from 'lucide-react';
import { SecurityMetricCard } from '../security/SecurityOverview.jsx';

const dateFormatter = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
const timeFormatter = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false });

const formatDate = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? null : dateFormatter.format(date);
};

const formatDateTime = (iso) => {
    if (!iso) {
        return null;
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return `${dateFormatter.format(date)}, ${timeFormatter.format(date)}`;
};

// Scheduled-window times are shown in the window's own timezone, not the
// browser's, so they match what was entered in the Scheduling card.
const formatInZone = (iso, timezone, options) => {
    try {
        return new Intl.DateTimeFormat('en-GB', { ...options, timeZone: timezone }).format(new Date(iso));
    } catch {
        return null;
    }
};

export default function MaintenanceOverview({ overview }) {
    const mode = overview.mode || {};
    const schedule = overview.schedule || null;
    const queue = overview.queue || {};

    const modeCard = mode.enabled
        ? { tone: 'amber', value: 'Enabled', support: 'Visitors see the maintenance page' }
        : (mode.readOnly
            ? { tone: 'amber', value: 'Read-only', support: 'Browsing works, changes are blocked' }
            : { tone: 'green', value: 'Disabled', support: 'Site is live' });

    const scheduleCard = schedule
        ? {
            tone: 'blue',
            value: formatInZone(schedule.startAt, schedule.timezone, { day: 'numeric', month: 'short', year: 'numeric' }) || 'Scheduled',
            support: `${formatInZone(schedule.startAt, schedule.timezone, { hour: '2-digit', minute: '2-digit', hour12: false })} – ${formatInZone(schedule.endAt, schedule.timezone, { hour: '2-digit', minute: '2-digit', hour12: false })} ${schedule.timezone}`,
        }
        : { tone: 'neutral', value: 'Not scheduled', support: 'No maintenance window is set' };

    const queueCard = queue.paused
        ? { tone: 'amber', value: 'Paused', support: queue.pending != null ? `${queue.pending} job(s) waiting` : 'Workers are paused' }
        : {
            tone: 'green',
            value: 'Running',
            support: queue.pending != null && queue.pending > 0 ? `${queue.pending} job(s) pending` : 'All workers active',
        };

    const backupCard = overview.lastBackupAt
        ? { tone: 'green', value: formatDate(overview.lastBackupAt), support: formatDateTime(overview.lastBackupAt) }
        : { tone: 'red', value: 'Never', support: 'No registry backup exists yet' };

    const lastRunCard = overview.lastWindowCompletedAt
        ? { tone: 'blue', value: formatDate(overview.lastWindowCompletedAt), support: formatDateTime(overview.lastWindowCompletedAt) }
        : { tone: 'neutral', value: 'Never', support: 'No maintenance has run yet' };

    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-overview-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-overview-title">Maintenance Overview</h2>
                </div>
            </header>
            <div className="sys-sec-metrics">
                <SecurityMetricCard icon={ShieldCheck} label="Maintenance Mode" {...modeCard} />
                <SecurityMetricCard icon={CalendarClock} label="Scheduled Window" {...scheduleCard} />
                <SecurityMetricCard icon={ListChecks} label="Queue Status" {...queueCard} />
                <SecurityMetricCard icon={DatabaseBackup} label="Last Backup" {...backupCard} />
                <SecurityMetricCard icon={History} label="Last Maintenance Run" {...lastRunCard} />
            </div>
        </section>
    );
}
