import React from 'react';
import { CalendarDays, Clock3, Code2, Layers, UserRound } from 'lucide-react';
import { fieldErrors, SectionCard } from './fields';

const formatDateTime = (iso, timezone) => {
    if (!iso) {
        return '—';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    try {
        return new Intl.DateTimeFormat('en-GB', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            timeZone: timezone || undefined,
        }).format(date);
    } catch {
        return date.toLocaleString();
    }
};

const ENV_TONES = {
    production: 'is-green',
    staging: 'is-blue',
    preview: 'is-blue',
    local: 'is-amber',
    testing: 'is-amber',
    development: 'is-amber',
};

const titleCase = (value) => (value ? value.charAt(0).toUpperCase() + value.slice(1) : value);

const runtimeLabel = (system) => {
    const parts = [];
    if (system.phpVersion) {
        parts.push(`PHP ${system.phpVersion}`);
    }
    if (system.laravelVersion) {
        parts.push(`Laravel ${system.laravelVersion}`);
    }
    return parts.length > 0 ? parts.join(' · ') : null;
};

export default function SystemInformationCard({ form, errors, system, timezone, limits, onChange }) {
    const notesLength = (form.notes || '').length;
    const notesErrors = fieldErrors(errors, 'notes');
    const runtime = runtimeLabel(system);
    const envTone = system.environment ? (ENV_TONES[system.environment] ?? 'is-neutral') : 'is-neutral';

    const rows = [
        { icon: CalendarDays, label: 'Created At', value: formatDateTime(system.createdAt, timezone) },
        { icon: UserRound, label: 'Created By', value: system.createdBy?.name || 'System', title: system.createdBy?.email },
        { icon: Clock3, label: 'Last Updated', value: formatDateTime(system.updatedAt, timezone) },
        { icon: UserRound, label: 'Updated By', value: system.updatedBy?.name || 'System', title: system.updatedBy?.email },
        { icon: Code2, label: 'Node Runtime', value: runtime || 'Awaiting heartbeat', muted: !runtime },
        {
            icon: Layers,
            label: 'Environment',
            value: system.environment
                ? <span className={`sne-badge sne-badge-xs ${envTone}`}>{titleCase(system.environment)}</span>
                : <span className="sne-badge sne-badge-xs is-neutral">Unknown</span>,
        },
    ];

    return (
        <SectionCard step="3" title="System Information" subtitle="Additional notes and system metadata">
            <div className={`sne-field ${notesErrors.length ? 'has-error' : ''}`}>
                <label className="sne-label" htmlFor="notes">Notes</label>
                <div className="sne-control sne-textarea-wrap">
                    <textarea
                        id="notes"
                        name="notes"
                        rows={5}
                        value={form.notes}
                        maxLength={limits.notesMax}
                        onChange={(event) => onChange('notes', event.target.value)}
                        placeholder="Anything the team should know about this node."
                        aria-describedby="notes-count"
                    />
                    <span className="sne-textarea-count" id="notes-count">{notesLength} / {limits.notesMax}</span>
                </div>
                {notesErrors.length ? <p className="sne-error" role="alert">{notesErrors[0]}</p> : null}
            </div>

            <dl className="sne-meta-list">
                {rows.map((row) => {
                    const Icon = row.icon;
                    return (
                        <div className="sne-meta-row" key={row.label}>
                            <dt>
                                <Icon size={14} aria-hidden="true" />
                                {row.label}
                            </dt>
                            <dd className={row.muted ? 'is-muted' : ''} title={row.title || undefined}>{row.value}</dd>
                        </div>
                    );
                })}
            </dl>
        </SectionCard>
    );
}
