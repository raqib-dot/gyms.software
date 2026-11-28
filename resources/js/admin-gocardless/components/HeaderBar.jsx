import React from 'react';
import { ArrowLeft, Loader2, Webhook, Zap } from 'lucide-react';

export default function HeaderBar({ urls, testing, onTestConnection }) {
    return (
        <header className="gcp-header">
            <div className="gcp-header-title">
                <span className="gcp-header-icon" aria-hidden="true">G</span>
                <div>
                    <h1>GoCardless Partner Overview</h1>
                    <p>Manage the GoCardless partner app and all connected gym merchant accounts.</p>
                </div>
            </div>
            <div className="gcp-header-actions">
                <a className="gcp-btn" href={urls.webhooks}>
                    <Webhook size={14} aria-hidden="true" />
                    Webhook Diagnostics
                </a>
                <button type="button" className="gcp-btn" onClick={onTestConnection} disabled={testing}>
                    {testing
                        ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" />
                        : <Zap size={14} aria-hidden="true" />}
                    Test Connection
                </button>
                <a className="gcp-btn" href={urls.billing}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to Platform Billing
                </a>
            </div>
        </header>
    );
}
