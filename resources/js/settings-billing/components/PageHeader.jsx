import React from 'react';
import { Check, ChevronRight, PlugZap, ScrollText } from 'lucide-react';
import { Spinner } from './ui.jsx';

export default function PageHeader({
    routes,
    canEdit,
    saving,
    testing,
    dirty,
    onSave,
    onTest,
}) {
    return (
        <div>
            <nav className="gb-crumbs" aria-label="Breadcrumb">
                <a href={routes.overview}>Settings</a>
                <ChevronRight size={13} aria-hidden="true" />
                <span aria-current="page">Member Payments</span>
            </nav>

            <div className="gb-head">
                <div>
                    <h1>Member Payments</h1>
                    <p>How members pay you: payment methods, billing defaults, tax and provider connections.</p>
                </div>

                <div className="gb-head-actions">
                    {canEdit ? (
                        <button type="button" className="gb-btn" onClick={onTest} disabled={testing || saving}>
                            {testing ? <Spinner /> : <PlugZap size={15} aria-hidden="true" />}
                            Test connections
                        </button>
                    ) : null}

                    <a className="gb-btn" href={routes.ledger}>
                        <ScrollText size={15} aria-hidden="true" />
                        Payment logs
                    </a>

                    {canEdit ? (
                        <button
                            type="button"
                            className="gb-btn gb-btn-primary"
                            onClick={onSave}
                            disabled={saving || testing || !dirty}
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
