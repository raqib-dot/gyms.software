import React, { useEffect, useRef, useState } from 'react';
import { ChevronDown, Clock3, Filter, RotateCcw, Save, Search, X } from 'lucide-react';
import { formatDateTime } from '../lib/format';

const SAVED_FILTERS_KEY = 'admin-mail-history:saved-filters';

const readSavedFilters = () => {
    try {
        const parsed = JSON.parse(localStorage.getItem(SAVED_FILTERS_KEY) ?? '[]');
        return Array.isArray(parsed) ? parsed.filter((item) => item?.name && item?.filters) : [];
    } catch {
        return [];
    }
};

const writeSavedFilters = (sets) => {
    try {
        localStorage.setItem(SAVED_FILTERS_KEY, JSON.stringify(sets));
    } catch {
        // Storage unavailable; saved filters silently disabled.
    }
};

export default function FiltersPanel({ form, onChange, options, windowStart, applying, onApply, onReset }) {
    const [savedSets, setSavedSets] = useState(readSavedFilters);
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!menuOpen) {
            return undefined;
        }
        const close = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [menuOpen]);

    const setField = (field, value) => onChange({ ...form, [field]: value });

    const saveCurrent = () => {
        // eslint-disable-next-line no-alert
        const name = window.prompt('Name this filter set:');
        if (!name?.trim()) {
            return;
        }
        const next = [
            ...savedSets.filter((set) => set.name !== name.trim()),
            { name: name.trim(), filters: { ...form } },
        ];
        setSavedSets(next);
        writeSavedFilters(next);
    };

    const applySaved = (set) => {
        setMenuOpen(false);
        onChange({ ...form, ...set.filters });
        onApply({ ...form, ...set.filters });
    };

    const removeSaved = (name) => {
        const next = savedSets.filter((set) => set.name !== name);
        setSavedSets(next);
        writeSavedFilters(next);
    };

    const textField = (field, label, placeholder = '', type = 'text', icon = null) => (
        <div className="amh-field">
            <label htmlFor={`amh-${field}`}>{label}</label>
            <div className={`amh-input-wrap${icon ? ' has-icon' : ''}`}>
                <input
                    id={`amh-${field}`}
                    type={type}
                    value={form[field]}
                    placeholder={placeholder}
                    onChange={(event) => setField(field, event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            onApply(form);
                        }
                    }}
                />
                {icon ? <span className="amh-input-icon">{icon}</span> : null}
            </div>
        </div>
    );

    const selectField = (field, label, choices, allLabel) => (
        <div className="amh-field">
            <label htmlFor={`amh-${field}`}>{label}</label>
            <div className="amh-input-wrap">
                <select
                    id={`amh-${field}`}
                    value={form[field]}
                    onChange={(event) => setField(field, event.target.value)}
                >
                    <option value="">{allLabel}</option>
                    {choices.map((choice) => (
                        <option key={choice.value} value={choice.value}>{choice.label}</option>
                    ))}
                </select>
            </div>
        </div>
    );

    return (
        <section className="amh-card amh-panel">
            <div className="amh-filters-grid">
                {textField('search', 'Search', 'Subject, recipient, sender, source...', 'text', <Search size={14} aria-hidden="true" />)}
                {selectField('status', 'Status', options.statuses ?? [], 'All statuses')}
                {selectField('email_type', 'Email type', options.emailTypes ?? [], 'All types')}
                {selectField('source_type', 'Source type', options.sourceTypes ?? [], 'All sources')}
                {selectField(
                    'gym_id',
                    'Gym',
                    (options.gyms ?? []).map((gym) => ({ value: String(gym.id), label: gym.name })),
                    'All gyms'
                )}
                {textField('recipient_email', 'Recipient', 'recipient@example.com')}
                {textField('sender_email', 'Sender', 'sender@example.com')}
                {textField('date_from', 'From', '', 'date')}
                {textField('date_to', 'To', '', 'date')}
                <div className="amh-field">
                    <label htmlFor="amh-per_page">Per page</label>
                    <div className="amh-input-wrap">
                        <select
                            id="amh-per_page"
                            value={form.per_page}
                            onChange={(event) => setField('per_page', event.target.value)}
                        >
                            {(options.perPage ?? [20, 50, 100, 200]).map((size) => (
                                <option key={size} value={String(size)}>{size}</option>
                            ))}
                        </select>
                    </div>
                </div>
            </div>

            <div className="amh-filters-foot">
                <div className="amh-filters-foot-left">
                    <button type="button" className="amh-btn is-primary" onClick={() => onApply(form)} disabled={applying}>
                        <Filter size={14} aria-hidden="true" />
                        Apply Filters
                    </button>
                    <button type="button" className="amh-btn" onClick={onReset} disabled={applying}>
                        <RotateCcw size={14} aria-hidden="true" />
                        Reset
                    </button>
                    <span className="amh-window-note">
                        <Clock3 size={13} aria-hidden="true" />
                        Window start: {formatDateTime(windowStart) ?? '—'}
                    </span>
                </div>

                <div className="amh-saved" ref={menuRef}>
                    <button type="button" className="amh-btn" onClick={() => setMenuOpen((open) => !open)} aria-expanded={menuOpen}>
                        Saved Filters
                        <ChevronDown size={14} aria-hidden="true" />
                    </button>
                    <button type="button" className="amh-btn is-icon" onClick={saveCurrent} aria-label="Save current filters" title="Save current filters">
                        <Save size={14} aria-hidden="true" />
                    </button>

                    {menuOpen ? (
                        <div className="amh-saved-menu" role="menu">
                            {savedSets.length === 0 ? (
                                <p className="amh-saved-empty">No saved filters yet. Use the save button to keep the current set.</p>
                            ) : savedSets.map((set) => (
                                <div key={set.name} className="amh-saved-item" role="menuitem">
                                    <button
                                        type="button"
                                        style={{ all: 'unset', cursor: 'pointer', flex: 1 }}
                                        onClick={() => applySaved(set)}
                                    >
                                        {set.name}
                                    </button>
                                    <button
                                        type="button"
                                        className="amh-saved-item-remove"
                                        aria-label={`Delete saved filter ${set.name}`}
                                        onClick={() => removeSaved(set.name)}
                                    >
                                        <X size={13} aria-hidden="true" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    ) : null}
                </div>
            </div>
        </section>
    );
}
