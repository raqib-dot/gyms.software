import React from 'react';
import { Download, Info, Loader2, RotateCcw, SlidersHorizontal } from 'lucide-react';

export default function HeaderBar({ activeFilterCount, filtersOpen, onToggleFilters, loading, onRefresh, onExport }) {
    return (
        <header className="amh-header">
            <div className="amh-header-title">
                <h1>
                    Email History
                    <span
                        className="amh-header-info"
                        title="Records are kept for 30 days, then purged automatically the next time this page loads."
                    >
                        <Info size={15} aria-hidden="true" />
                    </span>
                </h1>
                <p>Outbound email audit for the last 30 days (older records are automatically purged).</p>
            </div>
            <div className="amh-header-actions">
                <button type="button" className="amh-btn" onClick={onExport}>
                    <Download size={14} aria-hidden="true" />
                    Export
                </button>
                <button type="button" className="amh-btn" onClick={onRefresh} disabled={loading}>
                    {loading
                        ? <Loader2 size={14} className="amh-spin" aria-hidden="true" />
                        : <RotateCcw size={14} aria-hidden="true" />}
                    Refresh
                </button>
                <button
                    type="button"
                    className={`amh-btn${filtersOpen ? ' is-primary' : ''}`}
                    aria-expanded={filtersOpen}
                    onClick={onToggleFilters}
                >
                    <SlidersHorizontal size={14} aria-hidden="true" />
                    Advanced Filters
                    <span className="amh-badge-count">{activeFilterCount}</span>
                </button>
            </div>
        </header>
    );
}
