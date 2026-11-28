import React from 'react';
import { RotateCcw } from 'lucide-react';
import DateRangePicker from './DateRangePicker';
import { formatRelativeTime } from '../formatters';

export default function FiltersBar({ filters, options, loading, generatedAt, dirty, onChange, onReset }) {
    return (
        <section className="aur-card aur-filters" aria-label="Report filters">
            <DateRangePicker filters={filters} disabled={loading} onChange={onChange} />

            <label className="aur-select">
                <span className="aur-sr">Gym</span>
                <select value={filters.gym} disabled={loading} onChange={(event) => onChange({ gym: event.target.value })}>
                    <option value="all">All gyms</option>
                    {options.gyms.map((gym) => (
                        <option key={gym.value} value={gym.value}>{gym.label}</option>
                    ))}
                </select>
            </label>

            <label className="aur-select">
                <span className="aur-sr">Role</span>
                <select value={filters.role} disabled={loading} onChange={(event) => onChange({ role: event.target.value })}>
                    <option value="all">All roles</option>
                    {options.roles.map((role) => (
                        <option key={role.value} value={role.value}>{role.label}</option>
                    ))}
                </select>
            </label>

            <label className="aur-select">
                <span className="aur-sr">Account status</span>
                <select value={filters.status} disabled={loading} onChange={(event) => onChange({ status: event.target.value })}>
                    <option value="all">All statuses</option>
                    {options.statuses.map((status) => (
                        <option key={status.value} value={status.value}>{status.label}</option>
                    ))}
                </select>
            </label>

            <label className="aur-toggle">
                <input
                    type="checkbox"
                    checked={filters.compare}
                    disabled={loading}
                    onChange={(event) => onChange({ compare: event.target.checked })}
                />
                <span className="aur-toggle-track" aria-hidden="true"><span className="aur-toggle-thumb" /></span>
                Compare previous period
            </label>

            <button type="button" className="aur-reset" disabled={loading || !dirty} onClick={onReset}>
                <RotateCcw size={13} aria-hidden="true" />
                Reset
            </button>

            <p className="aur-updated">
                <span className="aur-live-dot" aria-hidden="true" />
                Updated {formatRelativeTime(generatedAt)}
            </p>
        </section>
    );
}
