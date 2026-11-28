import React, { useState } from 'react';
import { Check, Copy, Globe, Link2, ListChecks, Loader2, Send, Webhook, Zap } from 'lucide-react';
import { copyText } from '../lib/format';

export default function RegistrationCard({
    registration,
    testEnvironment,
    onTestEnvironmentChange,
    testing,
    onRunTest,
    onCopied,
}) {
    const [copiedCallback, setCopiedCallback] = useState(false);

    if (!registration) {
        return null;
    }

    const rows = [
        { key: 'homepage', icon: <Globe size={14} aria-hidden="true" />, label: 'Homepage URL', value: registration.homepage_url },
        { key: 'callback', icon: <Link2 size={14} aria-hidden="true" />, label: 'Redirect URL (OAuth callback)', value: registration.oauth_redirect_url },
        {
            key: 'whitelist',
            icon: <ListChecks size={14} aria-hidden="true" />,
            label: 'Whitelisted redirect URLs',
            value: null,
            list: registration.oauth_redirect_urls ?? [],
        },
        { key: 'post-onboarding', icon: <Send size={14} aria-hidden="true" />, label: 'Post-onboarding URL', value: registration.post_onboarding_url },
        { key: 'webhook', icon: <Webhook size={14} aria-hidden="true" />, label: 'Webhook URL', value: registration.webhook_url },
    ];

    return (
        <section className="gcp-card gcp-panel">
            <div className="gcp-card-head">
                <div>
                    <h2>
                        <span className="gcp-head-icon"><Globe size={13} aria-hidden="true" /></span>
                        GoCardless App Registration Values
                    </h2>
                    <p className="gcp-subtle">Use these values when registering the partner app with GoCardless.</p>
                </div>
            </div>

            <div className="gcp-registration">
                <dl className="gcp-registration-list">
                    {rows.map((row) => (
                        <div key={row.key} className="gcp-registration-row">
                            <dt>
                                <span className="gcp-registration-icon">{row.icon}</span>
                                {row.label}
                            </dt>
                            <dd>
                                {row.list
                                    ? (row.list.length
                                        ? row.list.map((url) => <span key={url} className="gcp-mono">{url}</span>)
                                        : <span className="gcp-mono">No node URLs registered yet</span>)
                                    : <span className="gcp-mono">{row.value || '—'}</span>}
                            </dd>
                        </div>
                    ))}
                </dl>

                <div className="gcp-registration-side">
                    <button
                        type="button"
                        className="gcp-btn"
                        onClick={async () => {
                            if (await copyText(registration.oauth_redirect_url)) {
                                setCopiedCallback(true);
                                onCopied?.();
                                setTimeout(() => setCopiedCallback(false), 1500);
                            }
                        }}
                    >
                        {copiedCallback ? <Check size={14} aria-hidden="true" /> : <Copy size={14} aria-hidden="true" />}
                        Copy Callback URL
                    </button>

                    <div className="gcp-field">
                        <label htmlFor="gcp-test-environment">Test Environment</label>
                        <div className="gcp-input-wrap">
                            <select
                                id="gcp-test-environment"
                                value={testEnvironment}
                                onChange={(event) => onTestEnvironmentChange(event.target.value)}
                            >
                                <option value="sandbox">Sandbox</option>
                                <option value="live">Live</option>
                            </select>
                        </div>
                    </div>

                    <button
                        type="button"
                        className="gcp-btn is-soft"
                        onClick={onRunTest}
                        disabled={testing}
                    >
                        {testing
                            ? <Loader2 size={14} className="gcp-spin" aria-hidden="true" />
                            : <Zap size={14} aria-hidden="true" />}
                        Test GoCardless
                    </button>
                </div>
            </div>

            <p className="gcp-field-hint">
                Member billing hosted return URL (not the partner OAuth redirect URL):{' '}
                <span className="gcp-mono">{registration.billing_return_url || '—'}</span>
            </p>
        </section>
    );
}
