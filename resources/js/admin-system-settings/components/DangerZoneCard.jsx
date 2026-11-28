import React from 'react';
import { AlertTriangle, Trash2 } from 'lucide-react';
import { Spinner } from './ui.jsx';

export default function DangerZoneCard({ purgeText, setPurgeText, purging, onPurge }) {
    const armed = purgeText === 'PURGE';

    return (
        <section className="sys-panel sys-danger-panel" aria-labelledby="sys-danger-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title sys-danger-title">
                    <AlertTriangle size={17} aria-hidden="true" />
                    <h2 id="sys-danger-title">Danger Zone</h2>
                </div>
            </header>

            <p className="sys-danger-copy">
                Permanently delete all soft-deleted rows across the entire database (any table with
                a <code>deleted_at</code> column). This cannot be undone. Useful when migrations/imports
                fail due to unique constraints held by soft-deleted data.
            </p>

            <div className="sys-danger-controls">
                <label className="sys-field sys-danger-confirm">
                    <span className="sys-field-label">Type PURGE to confirm</span>
                    <input
                        type="text"
                        value={purgeText}
                        placeholder="PURGE"
                        autoComplete="off"
                        aria-describedby="sys-purge-helper"
                        onChange={(event) => setPurgeText(event.target.value)}
                    />
                    <small className="sys-helper" id="sys-purge-helper">
                        The button stays disabled until the exact uppercase word PURGE is entered.
                    </small>
                </label>
                <button
                    type="button"
                    className="sys-button-danger is-solid"
                    disabled={!armed || purging}
                    onClick={onPurge}
                >
                    {purging ? <Spinner size={14} /> : <Trash2 size={15} aria-hidden="true" />}
                    Purge soft-deleted rows
                </button>
            </div>
        </section>
    );
}
