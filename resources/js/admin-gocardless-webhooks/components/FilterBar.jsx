import React, { useEffect, useRef, useState } from 'react';
import { Calendar, ChevronDown, Download, Loader2, RefreshCw } from 'lucide-react';

const HOURS_OPTIONS = [
    { value: 1, label: 'Last hour' },
    { value: 24, label: 'Last 24 hours' },
    { value: 168, label: 'Last 7 days' },
    { value: 720, label: 'Last 30 days' },
    { value: 0, label: 'All time' },
];

const STATUS_OPTIONS = [
    { value: '', label: 'All statuses' },
    { value: 'verified', label: 'Verified' },
    { value: 'invalid_signature', label: 'Invalid signature' },
    { value: 'processing_failed', label: 'Processing failed' },
    { value: 'missing_secret', label: 'Missing secret' },
    { value: 'error', label: 'Error' },
];

const ENVIRONMENT_OPTIONS = [
    { value: '', label: 'All environments' },
    { value: 'sandbox', label: 'Sandbox' },
    { value: 'live', label: 'Live' },
    { value: 'unknown', label: 'Unknown' },
];

export default function FilterBar({ filters, eventTypes, loading, onChange, onRefresh, exportUrl }) {
    const [exportOpen, setExportOpen] = useState(false);
    const exportRef = useRef(null);

    useEffect(() => {
        if (!exportOpen) {
            return undefined;
        }
        const close = (event) => {
            if (!exportRef.current?.contains(event.target)) {
                setExportOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [exportOpen]);

    return (
        <div className="gcw-card gcw-filterbar">
            <div className="gcw-filters">
                <label className="gcw-filter">
                    <Calendar size={14} aria-hidden="true" />
                    <span className="gcw-sr-only">Time range</span>
                    <select
                        value={filters.hours}
                        onChange={(event) => onChange({ hours: Number(event.target.value) })}
                    >
                        {HOURS_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </label>

                <label className="gcw-filter">
                    <span className="gcw-filter-label">Environment</span>
                    <select
                        value={filters.environment}
                        onChange={(event) => onChange({ environment: event.target.value })}
                    >
                        {ENVIRONMENT_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </label>

                <label className="gcw-filter">
                    <span className="gcw-filter-label">Status</span>
                    <select
                        value={filters.status}
                        onChange={(event) => onChange({ status: event.target.value })}
                    >
                        {STATUS_OPTIONS.map((option) => (
                            <option key={option.value} value={option.value}>{option.label}</option>
                        ))}
                    </select>
                </label>

                <label className="gcw-filter">
                    <span className="gcw-filter-label">Event type</span>
                    <select
                        value={filters.eventType}
                        onChange={(event) => onChange({ eventType: event.target.value })}
                    >
                        <option value="">All events</option>
                        {eventTypes.map((type) => (
                            <option key={type} value={type}>{type}</option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="gcw-filterbar-actions">
                <button type="button" className="gcw-btn" onClick={onRefresh} disabled={loading}>
                    {loading
                        ? <Loader2 size={14} className="gcw-spin" aria-hidden="true" />
                        : <RefreshCw size={14} aria-hidden="true" />}
                    Refresh
                </button>

                <div className="gcw-export" ref={exportRef}>
                    <button
                        type="button"
                        className="gcw-btn"
                        aria-haspopup="menu"
                        aria-expanded={exportOpen}
                        onClick={() => setExportOpen((open) => !open)}
                    >
                        <Download size={14} aria-hidden="true" />
                        Export
                        <ChevronDown size={13} aria-hidden="true" />
                    </button>
                    {exportOpen ? (
                        <div className="gcw-menu" role="menu">
                            <a role="menuitem" href={exportUrl('csv')} onClick={() => setExportOpen(false)}>
                                Download CSV
                            </a>
                        </div>
                    ) : null}
                </div>
            </div>
        </div>
    );
}
