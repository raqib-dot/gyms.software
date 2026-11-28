import React from 'react';
import { Search } from 'lucide-react';

export default function FiltersBar({ form, onChange, options, applying, onApply, onReset }) {
    const setField = (field) => (event) => {
        onChange({ ...form, [field]: event.target.value });
    };

    const submit = (event) => {
        event.preventDefault();
        onApply(form);
    };

    return (
        <form className="amq-card amq-panel amq-filters" onSubmit={submit}>
            <div className="amq-filters-grid">
                <div className="amq-field amq-field-search">
                    <div className="amq-input-wrap has-icon">
                        <input
                            type="text"
                            value={form.search}
                            onChange={setField('search')}
                            placeholder="Search by job, recipient, subject or payload…"
                            aria-label="Search queued mail jobs"
                        />
                        <span className="amq-input-icon"><Search size={14} aria-hidden="true" /></span>
                    </div>
                </div>

                <div className="amq-field">
                    <div className="amq-input-wrap">
                        <select value={form.queue} onChange={setField('queue')} aria-label="Queue">
                            <option value="">All Queues</option>
                            {(options.queues ?? []).map((queue) => (
                                <option key={queue} value={queue}>{queue}</option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="amq-field">
                    <div className="amq-input-wrap">
                        <select value={form.state} onChange={setField('state')} aria-label="State">
                            <option value="">All States</option>
                            {(options.states ?? []).map((state) => (
                                <option key={state.value} value={state.value}>{state.label}</option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="amq-field">
                    <div className="amq-input-wrap">
                        <select value={form.per_page} onChange={setField('per_page')} aria-label="Rows per page">
                            {(options.perPage ?? [25, 50, 100, 200]).map((count) => (
                                <option key={count} value={String(count)}>{`Per page ${count}`}</option>
                            ))}
                        </select>
                    </div>
                </div>

                <div className="amq-field amq-field-dates">
                    <div className="amq-input-wrap">
                        <input
                            type="date"
                            value={form.date_from}
                            onChange={setField('date_from')}
                            aria-label="Created from"
                        />
                    </div>
                    <span className="amq-date-sep">–</span>
                    <div className="amq-input-wrap">
                        <input
                            type="date"
                            value={form.date_to}
                            onChange={setField('date_to')}
                            aria-label="Created to"
                        />
                    </div>
                </div>
            </div>

            <div className="amq-filters-foot">
                <button type="submit" className="amq-btn is-primary" disabled={applying}>Apply Filters</button>
                <button type="button" className="amq-btn" onClick={onReset} disabled={applying}>Reset</button>
            </div>
        </form>
    );
}
