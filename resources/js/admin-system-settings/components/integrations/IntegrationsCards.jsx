import React from 'react';
import {
    Banknote,
    Copy,
    KeyRound,
    Landmark,
    MessageCircle,
    RefreshCcw,
    Server,
    ShieldCheck,
    Webhook,
} from 'lucide-react';
import { Badge, showToast } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';

const CATEGORY_ICONS = {
    communication: MessageCircle,
    payments: Banknote,
    marketing: Landmark,
    security: ShieldCheck,
    infrastructure: Server,
};

export function IntegrationCategoriesCard({ categories, activeFilter, onFilter }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-int-categories-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-categories-title">Integration Categories</h2>
                </div>
            </header>
            <ul className="sys-int-category-list">
                {categories.map((category) => {
                    const Icon = CATEGORY_ICONS[category.key] || MessageCircle;
                    const selected = activeFilter === category.key;
                    return (
                        <li key={category.key}>
                            <button
                                type="button"
                                className={selected ? 'is-active' : ''}
                                aria-pressed={selected}
                                onClick={() => onFilter(selected ? 'all' : category.key)}
                            >
                                <Icon size={14} aria-hidden="true" />
                                <span>{category.label}</span>
                                <em>{category.count}</em>
                            </button>
                        </li>
                    );
                })}
            </ul>
            <p className="sys-int-card-note">Select a category to filter the integrations table.</p>
        </section>
    );
}

export function WebhookOverviewCard({ webhooks }) {
    const stats = [
        { label: 'Endpoints', value: webhooks.totalEndpoints },
        { label: 'Signed', value: webhooks.activeEndpoints },
        { label: `Events (${webhooks.windowDays}d)`, value: Number(webhooks.events || 0).toLocaleString() },
        { label: 'Failed', value: Number(webhooks.failed || 0).toLocaleString() },
        {
            label: 'Success Rate',
            value: webhooks.successRate === null || webhooks.successRate === undefined ? '—' : `${webhooks.successRate}%`,
        },
    ];

    return (
        <section className="sys-panel" aria-labelledby="sys-int-webhooks-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-webhooks-title"><Webhook size={15} aria-hidden="true" /> Webhook Overview</h2>
                </div>
            </header>

            <div className="sys-int-webhook-stats">
                {stats.map(({ label, value }) => (
                    <div key={label}>
                        <span>{label}</span>
                        <strong>{value}</strong>
                    </div>
                ))}
            </div>

            <div className="sys-int-webhook-table-wrap">
                <table className="sys-int-webhook-table">
                    <thead>
                        <tr>
                            <th scope="col">Endpoint</th>
                            <th scope="col">Events</th>
                            <th scope="col">Success</th>
                            <th scope="col">Last Delivery</th>
                            <th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {(webhooks.endpoints || []).map((endpoint) => (
                            <tr key={endpoint.key}>
                                <td title={endpoint.url || undefined}>{endpoint.label}</td>
                                <td>{endpoint.events === null || endpoint.events === undefined ? '—' : endpoint.events}</td>
                                <td>{endpoint.successRate === null || endpoint.successRate === undefined ? '—' : `${endpoint.successRate}%`}</td>
                                <td>{endpoint.lastDeliveryAt ? relativeTime(endpoint.lastDeliveryAt) : '—'}</td>
                                <td>
                                    {endpoint.secretSet === null
                                        ? <Badge tone="neutral">Per gym</Badge>
                                        : <Badge tone={endpoint.secretSet ? 'green' : 'amber'}>{endpoint.secretSet ? 'Signed' : 'Unsigned'}</Badge>}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

export function ApiKeysCard({ apiKeys, managed, onRotate }) {
    const copy = async (value) => {
        try {
            await navigator.clipboard.writeText(value);
            showToast('Copied to clipboard.');
        } catch {
            showToast('Copying is not available in this browser.', 'error');
        }
    };

    return (
        <section className="sys-panel" aria-labelledby="sys-int-keys-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-keys-title"><KeyRound size={15} aria-hidden="true" /> API Keys &amp; Credentials</h2>
                    <p>{managed?.issued_api_keys?.reason}</p>
                </div>
            </header>

            <ul className="sys-int-key-list">
                {apiKeys.map((entry) => (
                    <li key={entry.key}>
                        <div className="sys-int-key-info">
                            <strong>{entry.label}</strong>
                            <code>
                                {entry.kind === 'public' && entry.value
                                    ? `${entry.value.slice(0, 11)}…`
                                    : (entry.set ? '••••••••••••••••' : 'Not set')}
                            </code>
                        </div>
                        <div className="sys-int-key-meta">
                            {entry.updatedAt ? <small>updated {relativeTime(entry.updatedAt)}</small> : <small>from server config</small>}
                            {entry.kind === 'public' && entry.value ? (
                                <button type="button" className="sys-int-iconbtn" title="Copy key" onClick={() => copy(entry.value)}>
                                    <Copy size={14} aria-hidden="true" />
                                </button>
                            ) : null}
                            <button
                                type="button"
                                className="sys-int-iconbtn"
                                title="Rotate — enter a new value"
                                onClick={() => onRotate(entry.integration)}
                            >
                                <RefreshCcw size={14} aria-hidden="true" />
                            </button>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}
