import React from 'react';
import { Check, ChevronRight, RotateCcw } from 'lucide-react';
import { Spinner } from './ui.jsx';

export default function PageHeader({
    overviewUrl,
    canEdit,
    saving,
    resetting,
    dirty,
    onSave,
    onReset,
}) {
    return (
        <div>
            <nav className="gs-crumbs" aria-label="Breadcrumb">
                <a href={overviewUrl}>Settings</a>
                <ChevronRight size={13} aria-hidden="true" />
                <span aria-current="page">General</span>
            </nav>

            <div className="gs-head">
                <div>
                    <h1>General Settings</h1>
                    <p>Your gym's details, contact information, opening hours and defaults.</p>
                </div>

                {canEdit ? (
                    <div className="gs-head-actions">
                        <button type="button" className="gs-btn" onClick={onReset} disabled={resetting || saving}>
                            {resetting ? <Spinner /> : <RotateCcw size={15} aria-hidden="true" />}
                            Reset to defaults
                        </button>
                        <button
                            type="button"
                            className="gs-btn gs-btn-primary"
                            onClick={onSave}
                            disabled={saving || resetting || !dirty}
                        >
                            {saving ? <Spinner /> : <Check size={16} aria-hidden="true" />}
                            Save changes
                        </button>
                    </div>
                ) : null}
            </div>
        </div>
    );
}
