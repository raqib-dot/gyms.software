import React, { useEffect, useRef, useState } from 'react';
import { Calendar, CalendarClock, ChevronDown, Download, FileText } from 'lucide-react';

const PRESETS = [
    { value: 'today', label: 'Today' },
    { value: '7d', label: '7 Days' },
    { value: '30d', label: '30 Days' },
    { value: 'month', label: 'This Month' },
];

const REPORT_TYPES = [
    { value: 'all', label: 'All Report Types' },
    { value: 'revenue', label: 'Revenue' },
    { value: 'attendance', label: 'Attendance' },
    { value: 'memberships', label: 'Memberships' },
    { value: 'classes', label: 'Classes' },
];

function FilterSelect({ value, onChange, ariaLabel, children }) {
    return (
        <span className="ro-select">
            <select value={value} onChange={(event) => onChange(event.target.value)} aria-label={ariaLabel}>
                {children}
            </select>
            <span className="ro-select-chevron" aria-hidden="true">
                <ChevronDown size={14} />
            </span>
        </span>
    );
}

/**
 * Date range + presets on the left, filters in the middle, exports and the
 * schedule button on the right — matching the mockup's single filter row.
 */
export default function Toolbar({
    filters,
    section,
    onSectionChange,
    onPreset,
    onCustomRange,
    onScopeChange,
    exportCsvUrl,
    exportPdfUrl,
    onSchedule,
}) {
    const [rangeOpen, setRangeOpen] = useState(false);
    const [customFrom, setCustomFrom] = useState(filters.from);
    const [customTo, setCustomTo] = useState(filters.to);
    const rangeRef = useRef(null);

    useEffect(() => {
        setCustomFrom(filters.from);
        setCustomTo(filters.to);
    }, [filters.from, filters.to]);

    useEffect(() => {
        if (!rangeOpen) {
            return undefined;
        }
        const onClick = (event) => {
            if (rangeRef.current && !rangeRef.current.contains(event.target)) {
                setRangeOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);

        return () => document.removeEventListener('mousedown', onClick);
    }, [rangeOpen]);

    // The scope select folds locations and trainers into one control, like the
    // mockup's "All Locations & Staff" dropdown. Values are prefixed to keep
    // the two lists apart.
    const scopeValue = filters.location
        ? `location:${filters.location}`
        : (filters.trainer ? `trainer:${filters.trainer}` : 'all');

    return (
        <div className="ro-toolbar">
            <span className="ro-range" ref={rangeRef}>
                <button
                    type="button"
                    className="ro-button"
                    onClick={() => setRangeOpen((open) => !open)}
                    aria-expanded={rangeOpen}
                >
                    <Calendar size={14} />
                    {filters.range_label}
                    <ChevronDown size={13} />
                </button>
                {rangeOpen && (
                    <span className="ro-range-pop">
                        <label>
                            From
                            <input
                                type="date"
                                value={customFrom}
                                max={customTo}
                                onChange={(event) => setCustomFrom(event.target.value)}
                            />
                        </label>
                        <label>
                            To
                            <input
                                type="date"
                                value={customTo}
                                min={customFrom}
                                onChange={(event) => setCustomTo(event.target.value)}
                            />
                        </label>
                        <span className="ro-range-actions">
                            <button type="button" className="ro-button" onClick={() => setRangeOpen(false)}>
                                Cancel
                            </button>
                            <button
                                type="button"
                                className="ro-button is-primary"
                                disabled={!customFrom || !customTo}
                                onClick={() => {
                                    setRangeOpen(false);
                                    onCustomRange(customFrom, customTo);
                                }}
                            >
                                Apply
                            </button>
                        </span>
                    </span>
                )}
            </span>

            <span className="ro-presets" role="group" aria-label="Date range presets">
                {PRESETS.map((preset) => (
                    <button
                        key={preset.value}
                        type="button"
                        className={`ro-preset${filters.preset === preset.value ? ' is-active' : ''}`}
                        onClick={() => onPreset(preset.value)}
                    >
                        {preset.label}
                    </button>
                ))}
            </span>

            <FilterSelect value={section} onChange={onSectionChange} ariaLabel="Report type">
                {REPORT_TYPES.map((type) => (
                    <option key={type.value} value={type.value}>{type.label}</option>
                ))}
            </FilterSelect>

            <FilterSelect
                value={scopeValue}
                onChange={(value) => {
                    if (value === 'all') {
                        onScopeChange(null, null);
                    } else if (value.startsWith('location:')) {
                        onScopeChange(value.slice('location:'.length), null);
                    } else {
                        onScopeChange(null, Number(value.slice('trainer:'.length)));
                    }
                }}
                ariaLabel="Location and staff filter"
            >
                <option value="all">All Locations & Staff</option>
                {filters.options.locations.length > 0 && (
                    <optgroup label="Locations">
                        {filters.options.locations.map((location) => (
                            <option key={location} value={`location:${location}`}>{location}</option>
                        ))}
                    </optgroup>
                )}
                {filters.options.trainers.length > 0 && (
                    <optgroup label="Staff">
                        {filters.options.trainers.map((trainer) => (
                            <option key={trainer.id} value={`trainer:${trainer.id}`}>{trainer.name}</option>
                        ))}
                    </optgroup>
                )}
            </FilterSelect>

            <span className="ro-toolbar-spacer" />

            <a className="ro-button" href={exportCsvUrl}>
                <Download size={14} />
                Export CSV
            </a>
            <a className="ro-button" href={exportPdfUrl}>
                <FileText size={14} />
                Export PDF
            </a>
            <button type="button" className="ro-button is-primary" onClick={onSchedule}>
                <CalendarClock size={14} />
                Schedule Report
            </button>
        </div>
    );
}
