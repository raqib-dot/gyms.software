import React from 'react';
import { ArrowLeft, Link2 } from 'lucide-react';

export default function HeaderBar({ urls, health }) {
    const attention = health?.status === 'attention';

    return (
        <header className="gcw-header">
            <div className="gcw-header-title">
                <span className="gcw-header-icon" aria-hidden="true"><Link2 size={22} /></span>
                <div>
                    <div className="gcw-header-row">
                        <h1>GoCardless Webhook Diagnostics</h1>
                        <span className={`gcw-health-pill ${attention ? 'is-attention' : 'is-healthy'}`}>
                            <span className="gcw-health-dot" aria-hidden="true" />
                            {attention ? 'Needs attention' : 'Endpoint healthy'}
                        </span>
                    </div>
                    <p>
                        Monitor recent webhook deliveries to your GoCardless endpoint, including signature
                        validation outcome and processing details to ensure reliable integrations.
                    </p>
                </div>
            </div>
            <div className="gcw-header-actions">
                <a className="gcw-btn" href={urls?.overview}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to GoCardless
                </a>
                <a className="gcw-btn" href={urls?.billing}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    Back to Platform Billing
                </a>
            </div>
        </header>
    );
}
