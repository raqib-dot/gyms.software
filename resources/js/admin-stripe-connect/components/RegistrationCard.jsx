import React, { useState } from 'react';
import { AlertCircle, Check, Code2, Copy, Globe, HelpCircle, Link2, ListChecks, Loader2, Send, ShieldCheck, Webhook, Zap } from 'lucide-react';
import { copyText } from '../lib/format';

const URI_STATUS = {
    registered: { icon: ShieldCheck, className: 'is-registered', label: 'In Stripe' },
    missing: { icon: AlertCircle, className: 'is-missing', label: 'Not in Stripe' },
    unknown: { icon: HelpCircle, className: 'is-unknown', label: 'Not checked' },
};

export default function RegistrationCard({
    registration,
    testEnvironment,
    onTestEnvironmentChange,
    runningProbe,
    onRunProbe,
    onCopied,
}) {
    const [copiedCallback, setCopiedCallback] = useState(false);
    const [copiedRedirects, setCopiedRedirects] = useState(false);
    const [uriResults, setUriResults] = useState(null);

    if (!registration) {
        return null;
    }

    const rows = [
        { key: 'homepage', icon: <Globe size={14} aria-hidden="true" />, label: 'Homepage URL', value: registration.homepage_url },
        { key: 'callback', icon: <Link2 size={14} aria-hidden="true" />, label: 'OAuth callback URL', value: registration.oauth_redirect_url },
        {
            key: 'whitelist',
            icon: <ListChecks size={14} aria-hidden="true" />,
            label: 'Whitelisted callback URLs',
            value: null,
            list: registration.oauth_redirect_urls ?? [],
        },
        { key: 'webhook', icon: <Webhook size={14} aria-hidden="true" />, label: 'Webhook URL', value: registration.webhook_url },
        { key: 'account-events', icon: <Webhook size={14} aria-hidden="true" />, label: 'Account event destination URL', value: registration.account_event_url },
        { key: 'post-onboarding', icon: <Send size={14} aria-hidden="true" />, label: 'Post-onboarding URL', value: registration.post_onboarding_url },
    ];

    return (
        <section className="spc-card spc-panel">
            <div className="spc-card-head">
                <div>
                    <h2>Stripe App Registration Values</h2>
                    <p className="spc-subtle">
                        Generated here from your server registry. Stripe has no API for these, so paste them
                        into the Stripe Dashboard by hand under Connect &rarr; Onboarding options &rarr; OAuth.
                    </p>
                </div>
            </div>

            <div className="spc-registration">
                <dl className="spc-registration-list">
                    {rows.map((row) => (
                        <div key={row.key} className="spc-registration-row">
                            <dt>
                                <span className="spc-registration-icon">{row.icon}</span>
                                {row.label}
                            </dt>
                            <dd>
                                {row.list
                                    ? (row.list.length
                                        ? row.list.map((url) => {
                                            const result = uriResults?.[url];
                                            const state = result ? URI_STATUS[result.status] : null;
                                            const StateIcon = state?.icon;

                                            return (
                                                <span key={url} className="spc-uri-row">
                                                    <span className="spc-mono">{url}</span>
                                                    {state ? (
                                                        <span className={`spc-uri-flag ${state.className}`} title={result.detail}>
                                                            <StateIcon size={12} aria-hidden="true" />
                                                            {state.label}
                                                        </span>
                                                    ) : null}
                                                </span>
                                            );
                                        })
                                        : <span className="spc-mono">No node URLs registered yet</span>)
                                    : <span className="spc-mono">{row.value || '—'}</span>}
                            </dd>
                        </div>
                    ))}
                </dl>

                <div className="spc-registration-side">
                    <button
                        type="button"
                        className="spc-btn"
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

                    <button
                        type="button"
                        className="spc-btn"
                        disabled={!(registration.oauth_redirect_urls ?? []).length}
                        onClick={async () => {
                            const redirects = (registration.oauth_redirect_urls ?? []).join(',');
                            if (redirects && await copyText(redirects)) {
                                setCopiedRedirects(true);
                                onCopied?.();
                                setTimeout(() => setCopiedRedirects(false), 1500);
                            }
                        }}
                    >
                        {copiedRedirects ? <Check size={14} aria-hidden="true" /> : <Copy size={14} aria-hidden="true" />}
                        Copy Redirects
                    </button>

                    <div className="spc-field">
                        <label htmlFor="spc-test-environment">Test Environment</label>
                        <div className="spc-input-wrap">
                            <select
                                id="spc-test-environment"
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
                        className="spc-btn is-soft"
                        onClick={() => onRunProbe('oauth')}
                        disabled={Boolean(runningProbe)}
                    >
                        {runningProbe === 'oauth'
                            ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                            : <Zap size={14} aria-hidden="true" />}
                        Test Stripe OAuth
                    </button>
                    <button
                        type="button"
                        className="spc-btn is-soft"
                        onClick={() => onRunProbe('platform')}
                        disabled={Boolean(runningProbe)}
                    >
                        {runningProbe === 'platform'
                            ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                            : <Code2 size={14} aria-hidden="true" />}
                        Test Stripe API
                    </button>
                    <button
                        type="button"
                        className="spc-btn is-soft"
                        onClick={async () => {
                            const data = await onRunProbe('redirects');
                            if (!data) {
                                return;
                            }
                            const byUri = {};
                            (data.results ?? []).forEach((result) => {
                                byUri[result.uri] = result;
                            });
                            setUriResults(Object.keys(byUri).length ? byUri : null);
                        }}
                        disabled={Boolean(runningProbe)}
                    >
                        {runningProbe === 'redirects'
                            ? <Loader2 size={14} className="spc-spin" aria-hidden="true" />
                            : <ListChecks size={14} aria-hidden="true" />}
                        Validate URIs
                    </button>
                </div>
            </div>
        </section>
    );
}
