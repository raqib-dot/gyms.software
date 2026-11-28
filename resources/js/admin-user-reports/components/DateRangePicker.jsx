import React, { useEffect, useRef, useState } from 'react';
import { CalendarDays, ChevronDown } from 'lucide-react';
import { formatDateSpan } from '../formatters';

const PRESETS = [
    { value: 'last_7', label: 'Last 7 days' },
    { value: 'last_30', label: 'Last 30 days' },
    { value: 'last_90', label: 'Last 90 days' },
    { value: 'this_month', label: 'This month' },
    { value: 'last_month', label: 'Last month' },
    { value: 'this_year', label: 'This year' },
];

/**
 * Shows the resolved date span, and opens to the presets plus a custom range.
 */
export default function DateRangePicker({ filters, disabled, onChange }) {
    const [open, setOpen] = useState(false);
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const wrapRef = useRef(null);

    useEffect(() => {
        setFrom(filters.from);
        setTo(filters.to);
    }, [filters.from, filters.to]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onDocumentClick = (event) => {
            if (!wrapRef.current?.contains(event.target)) {
                setOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocumentClick);
        document.addEventListener('keydown', onKey);

        return () => {
            document.removeEventListener('mousedown', onDocumentClick);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    const pick = (range) => {
        setOpen(false);
        onChange({ range });
    };

    const applyCustom = () => {
        setOpen(false);
        onChange({ range: 'custom', from, to });
    };

    return (
        <div className="aur-range" ref={wrapRef}>
            <button
                type="button"
                className="aur-select-btn"
                disabled={disabled}
                aria-expanded={open}
                aria-haspopup="dialog"
                onClick={() => setOpen((current) => !current)}
            >
                <CalendarDays size={14} aria-hidden="true" />
                <span>{formatDateSpan(filters.from, filters.to)}</span>
                <ChevronDown size={14} aria-hidden="true" className="aur-caret" />
            </button>

            {open && (
                <div className="aur-range-panel" role="dialog" aria-label="Choose a date range">
                    <ul className="aur-range-presets">
                        {PRESETS.map((preset) => (
                            <li key={preset.value}>
                                <button
                                    type="button"
                                    className={filters.range === preset.value ? 'is-active' : undefined}
                                    onClick={() => pick(preset.value)}
                                >
                                    {preset.label}
                                </button>
                            </li>
                        ))}
                    </ul>

                    <div className="aur-range-custom">
                        <label>
                            From
                            <input type="date" value={from} max={to} onChange={(event) => setFrom(event.target.value)} />
                        </label>
                        <label>
                            To
                            <input type="date" value={to} min={from} onChange={(event) => setTo(event.target.value)} />
                        </label>
                        <button type="button" className="aur-range-apply" onClick={applyCustom}>
                            Apply dates
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
