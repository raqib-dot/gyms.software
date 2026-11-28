import React, { useEffect, useRef, useState } from 'react';
import { Calendar, Download, Search } from 'lucide-react';
import { daysAgoInTimezone, formatRangeLabel, todayInTimezone } from '../formatters';

const PRESETS = [
    { key: 'today', label: 'Today' },
    { key: 'yesterday', label: 'Yesterday' },
    { key: '7d', label: '7 Days' },
    { key: '30d', label: '30 Days' },
];

const presetRange = (key, timezone) => {
    const today = todayInTimezone(timezone);
    switch (key) {
        case 'today':
            return { from: today, to: today };
        case 'yesterday': {
            const yesterday = daysAgoInTimezone(timezone, 1);
            return { from: yesterday, to: yesterday };
        }
        case '7d':
            return { from: daysAgoInTimezone(timezone, 6), to: today };
        case '30d':
            return { from: daysAgoInTimezone(timezone, 29), to: today };
        default:
            return { from: today, to: today };
    }
};

const activePreset = (filters, timezone) => {
    const match = PRESETS.find((preset) => {
        const range = presetRange(preset.key, timezone);
        return range.from === filters.from && range.to === filters.to;
    });

    return match?.key ?? 'custom';
};

export default function FiltersBar({ filters, options, timezone, onChange, onExport, exporting }) {
    const [searchText, setSearchText] = useState(filters.search ?? '');
    const debounceRef = useRef(null);
    const preset = activePreset(filters, timezone);
    const [showCustom, setShowCustom] = useState(preset === 'custom');

    useEffect(() => {
        setSearchText(filters.search ?? '');
    }, [filters.search]);

    useEffect(() => () => clearTimeout(debounceRef.current), []);

    const changeSearch = (value) => {
        setSearchText(value);
        clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(() => {
            onChange({ search: value.trim(), page: 1 });
        }, 350);
    };

    const applyPreset = (key) => {
        setShowCustom(false);
        onChange({ ...presetRange(key, timezone), page: 1 });
    };

    const changeDate = (field, value) => {
        if (!value) {
            return;
        }
        onChange({ [field]: value, page: 1 });
    };

    return (
        <div className="act-card act-filters">
            <div className="act-filters-row">
                <div className="act-field act-field-range">
                    <label className="act-field-label" htmlFor="act-range">Date Range</label>
                    <button
                        type="button"
                        id="act-range"
                        className="act-input act-range-display"
                        onClick={() => setShowCustom((open) => !open)}
                        aria-expanded={showCustom}
                    >
                        <Calendar size={14} aria-hidden="true" />
                        <span>{formatRangeLabel(filters.from, filters.to)}</span>
                    </button>
                    <div className="act-preset-row" role="group" aria-label="Date range presets">
                        {PRESETS.map((item) => (
                            <button
                                key={item.key}
                                type="button"
                                className={`act-preset${preset === item.key && !showCustom ? ' is-active' : ''}`}
                                onClick={() => applyPreset(item.key)}
                            >
                                {item.label}
                            </button>
                        ))}
                        <button
                            type="button"
                            className={`act-preset${preset === 'custom' || showCustom ? ' is-active' : ''}`}
                            onClick={() => setShowCustom(true)}
                        >
                            Custom
                        </button>
                    </div>
                    {showCustom && (
                        <div className="act-custom-range">
                            <input
                                type="date"
                                className="act-input"
                                aria-label="From date"
                                value={filters.from}
                                max={filters.to}
                                onChange={(event) => changeDate('from', event.target.value)}
                            />
                            <span className="act-custom-sep">to</span>
                            <input
                                type="date"
                                className="act-input"
                                aria-label="To date"
                                value={filters.to}
                                min={filters.from}
                                onChange={(event) => changeDate('to', event.target.value)}
                            />
                        </div>
                    )}
                </div>

                <div className="act-field">
                    <label className="act-field-label" htmlFor="act-search">Search</label>
                    <div className="act-search-wrap">
                        <Search size={14} aria-hidden="true" />
                        <input
                            id="act-search"
                            type="search"
                            className="act-input act-search-input"
                            placeholder="Search by name or member ID…"
                            value={searchText}
                            onChange={(event) => changeSearch(event.target.value)}
                        />
                    </div>
                </div>

                <div className="act-field">
                    <label className="act-field-label" htmlFor="act-member">Member</label>
                    <select
                        id="act-member"
                        className="act-input"
                        value={filters.member || ''}
                        onChange={(event) => onChange({ member: Number(event.target.value) || 0, page: 1 })}
                    >
                        <option value="">All Members</option>
                        {(options?.members ?? []).map((member) => (
                            <option key={member.value} value={member.value}>
                                {member.label}{member.number ? ` (#${member.number})` : ''}
                            </option>
                        ))}
                    </select>
                </div>

                <div className="act-field">
                    <label className="act-field-label" htmlFor="act-terminal">Terminal</label>
                    <select
                        id="act-terminal"
                        className="act-input"
                        value={filters.terminal ?? ''}
                        onChange={(event) => onChange({ terminal: event.target.value, page: 1 })}
                    >
                        <option value="">All Terminals</option>
                        {(options?.terminals ?? []).map((terminal) => (
                            <option key={terminal.value} value={terminal.value}>{terminal.label}</option>
                        ))}
                    </select>
                </div>

                <div className="act-field">
                    <label className="act-field-label" htmlFor="act-method">Access Method</label>
                    <select
                        id="act-method"
                        className="act-input"
                        value={filters.method ?? ''}
                        onChange={(event) => onChange({ method: event.target.value, page: 1 })}
                    >
                        <option value="">All Methods</option>
                        {(options?.methods ?? []).map((method) => (
                            <option key={method.value} value={method.value}>{method.label}</option>
                        ))}
                    </select>
                </div>

                <div className="act-field">
                    <label className="act-field-label" htmlFor="act-status">Status</label>
                    <select
                        id="act-status"
                        className="act-input"
                        value={filters.status ?? ''}
                        onChange={(event) => onChange({ status: event.target.value, page: 1 })}
                    >
                        <option value="">All Statuses</option>
                        {(options?.statuses ?? []).map((status) => (
                            <option key={status.value} value={status.value}>{status.label}</option>
                        ))}
                    </select>
                </div>

                <div className="act-field act-field-actions">
                    <button type="button" className="act-btn act-btn-primary" onClick={onExport} disabled={exporting}>
                        <Download size={14} aria-hidden="true" />
                        Export
                    </button>
                </div>
            </div>
        </div>
    );
}
