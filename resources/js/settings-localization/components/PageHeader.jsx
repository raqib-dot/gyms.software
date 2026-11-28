import React from 'react';
import { Check, ChevronRight } from 'lucide-react';
import { Spinner } from './ui.jsx';

export default function PageHeader({ overviewUrl, canEdit, saving, dirty, onSave }) {
    return (
        <div>
            <nav className="lz-crumbs" aria-label="Breadcrumb">
                <a href={overviewUrl}>Settings</a>
                <ChevronRight size={13} aria-hidden="true" />
                <span aria-current="page">Localization</span>
            </nav>

            <div className="lz-head">
                <div>
                    <h1>Localization</h1>
                    <p>Language, date, time, number and currency formats for your gym.</p>
                </div>

                {canEdit ? (
                    <div className="lz-head-actions">
                        <button
                            type="button"
                            className="lz-btn lz-btn-primary"
                            onClick={onSave}
                            disabled={saving || !dirty}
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
