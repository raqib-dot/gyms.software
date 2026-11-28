import React from 'react';
import { Banknote, CreditCard, Landmark, TriangleAlert } from 'lucide-react';

const ICONS = {
    stripe: CreditCard,
    gocardless: Landmark,
    cash_at_reception: Banknote,
};

function Toggle({ provider, method, busy, onToggle }) {
    const blocked = Boolean(method) && !method.supported;
    const checked = Boolean(method?.enabled);

    return (
        <label className="pay-toggle" data-disabled={blocked || busy ? 'true' : 'false'}>
            <input
                type="checkbox"
                checked={checked}
                disabled={blocked || busy}
                onChange={(event) => onToggle(provider.key, event.target.checked)}
            />
            <span className="pay-toggle-track" aria-hidden="true"><span className="pay-toggle-thumb" /></span>
            <span className="pay-sr-only">
                {checked ? `Turn ${provider.label} off` : `Turn ${provider.label} on`}
            </span>
        </label>
    );
}

/**
 * How each way of taking money did today, and the switch that turns it off.
 */
export default function ProviderStrip({ providers = [], methods = [], canManage, busyId, onToggle }) {
    if (providers.length === 0) {
        return null;
    }

    const methodFor = (key) => methods.find((method) => method.key === key);

    return (
        <section className="pay-panel pay-provider-strip" aria-label="How payments are doing today">
            <header className="pay-provider-intro">
                <h2>Today so far</h2>
                <p>Each way you take money, and whether it is switched on.</p>
            </header>

            <div className="pay-provider-cards">
                {providers.map((provider) => {
                    const Icon = ICONS[provider.key] ?? CreditCard;
                    const method = methodFor(provider.key);
                    const busy = busyId === `method:${provider.key}`;
                    const needsSetup = provider.enabled && !provider.connected;

                    return (
                        <article
                            className="pay-provider-card"
                            key={provider.key}
                            data-off={provider.enabled ? 'false' : 'true'}
                        >
                            <div className="pay-provider-head">
                                <span className="pay-provider-mark" data-provider={provider.key} aria-hidden="true">
                                    <Icon size={16} />
                                </span>
                                <span className="pay-provider-name">{provider.label}</span>
                                <span className="pay-health" data-health={provider.health.key}>
                                    {provider.health.label}
                                </span>
                                {canManage && (
                                    <Toggle
                                        provider={provider}
                                        method={method}
                                        busy={busy}
                                        onToggle={onToggle}
                                    />
                                )}
                            </div>

                            <div className="pay-provider-figures">
                                <div>
                                    <span className="pay-provider-label">Taken today</span>
                                    <span className="pay-provider-value">{provider.volume}</span>
                                </div>
                                <div>
                                    <span className="pay-provider-label">{provider.count_label}</span>
                                    <span className="pay-provider-value">{provider.transactions}</span>
                                </div>
                            </div>

                            {provider.success_rate !== null && (
                                <div className="pay-provider-rate">
                                    <div className="pay-rate-track">
                                        <span
                                            className="pay-rate-fill"
                                            data-health={provider.health.key}
                                            style={{ width: `${provider.success_rate}%` }}
                                        />
                                    </div>
                                    <span>{provider.success_rate_label} went through</span>
                                </div>
                            )}

                            {needsSetup && (
                                <p className="pay-provider-warn">
                                    <TriangleAlert size={13} aria-hidden="true" />
                                    {method?.connection_note ?? 'This provider is not connected yet.'}
                                </p>
                            )}

                            {method && !method.supported && (
                                <p className="pay-provider-warn">
                                    <TriangleAlert size={13} aria-hidden="true" />
                                    {method.unsupported_reason}
                                </p>
                            )}
                        </article>
                    );
                })}
            </div>
        </section>
    );
}
