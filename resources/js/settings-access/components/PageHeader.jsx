import React from 'react';
import { Check, ChevronRight, MonitorPlay, Stethoscope } from 'lucide-react';
import { Spinner } from './ui.jsx';

export default function PageHeader({ routes, canEdit, saving, testing, dirty, onSave, onTest }) {
    return (
        <div>
            <nav className="ga-crumbs" aria-label="Breadcrumb">
                <a href={routes.overview}>Settings</a>
                <ChevronRight size={13} aria-hidden="true" />
                <span aria-current="page">Access</span>
            </nav>

            <div className="ga-head">
                <div>
                    <h1>Access</h1>
                    <p>Terminals, door hardware and the rules for getting in.</p>
                </div>

                <div className="ga-head-actions">
                    <button type="button" className="ga-btn" onClick={onTest} disabled={testing || saving}>
                        {testing ? <Spinner /> : <Stethoscope size={15} aria-hidden="true" />}
                        Check services
                    </button>

                    <a className="ga-btn" href={routes.monitoring}>
                        <MonitorPlay size={15} aria-hidden="true" />
                        Live entries
                    </a>

                    {canEdit ? (
                        <button
                            type="button"
                            className="ga-btn ga-btn-primary"
                            onClick={onSave}
                            disabled={saving || !dirty}
                        >
                            {saving ? <Spinner /> : <Check size={16} aria-hidden="true" />}
                            Save changes
                        </button>
                    ) : null}
                </div>
            </div>
        </div>
    );
}
