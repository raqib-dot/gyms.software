import React from 'react';
import { ExternalLink, ShieldCheck } from 'lucide-react';
import { formatDateTime } from '../../admin-gocardless/lib/format';

const FLOW_STEPS = [
    'Receive webhook with signature',
    'Validate signature using secret',
    'Process event if valid',
    'Return 2xx to GoCardless',
];

export default function SecretCard({ secret, webhooksGuideUrl }) {
    const configured = Boolean(secret?.configured);
    const lastUpdated = formatDateTime(secret?.lastUpdatedAt);
    const configuredKeys = Object.entries(secret?.keys ?? {})
        .filter(([, isSet]) => isSet)
        .map(([key]) => key);

    return (
        <section className="gcw-card gcw-panel">
            <div className="gcw-panel-head">
                <span className="gcw-panel-icon" aria-hidden="true"><ShieldCheck size={16} /></span>
                <div>
                    <h2>Signature Validation &amp; Webhook Secret</h2>
                    <p className="gcw-subtle">Ensure your webhook secret is configured correctly to validate incoming signatures.</p>
                </div>
            </div>

            <div className="gcw-panel-grid">
                <div className="gcw-box">
                    <div className="gcw-box-row gcw-box-title">
                        <span>Webhook Secret Status</span>
                        <span className={`gcw-pill ${configured ? 'is-green' : 'is-rose'}`}>
                            {configured ? 'Configured' : 'Not configured'}
                        </span>
                    </div>
                    <div className="gcw-box-row">
                        <span className="gcw-box-label">Secret</span>
                        <span className="gcw-secret-mask" aria-label={configured ? 'Secret configured, value hidden' : 'No secret configured'}>
                            {configured ? '••••••••••••••••••' : '—'}
                        </span>
                    </div>
                    {configuredKeys.length ? (
                        <div className="gcw-box-row">
                            <span className="gcw-box-label">Keys set</span>
                            <span className="gcw-box-value">{configuredKeys.join(', ')}</span>
                        </div>
                    ) : null}
                    <div className="gcw-box-row">
                        <span className="gcw-box-label">Last updated</span>
                        <span className="gcw-box-value">{lastUpdated ?? '—'}</span>
                    </div>
                </div>

                <div className="gcw-box is-blue">
                    <p className="gcw-flow-title">Validation flow</p>
                    <ol className="gcw-flow">
                        {FLOW_STEPS.map((step, index) => (
                            <li key={step}>
                                <span className="gcw-flow-step" aria-hidden="true">{index + 1}</span>
                                {step}
                            </li>
                        ))}
                    </ol>
                    <a className="gcw-link" href={webhooksGuideUrl} target="_blank" rel="noreferrer">
                        View signature validation guide
                        <ExternalLink size={12} aria-hidden="true" />
                    </a>
                </div>
            </div>
        </section>
    );
}
