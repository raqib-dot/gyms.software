import React from 'react';
import { ListTree, Settings2 } from 'lucide-react';
import { Badge, ProviderMark } from './ui.jsx';

export default function ProviderCards({ providers = [] }) {
    if (providers.length === 0) {
        return null;
    }

    return (
        <div className="gb-providers">
            {providers.map((provider) => (
                <section key={provider.key} className="gb-card gb-provider">
                    <header>
                        <ProviderMark provider={provider.key} />
                        <div className="gb-provider-title">
                            <h2>{provider.name}</h2>
                            <Badge tone={provider.status.tone}>{provider.status.label}</Badge>
                        </div>
                    </header>

                    <p className="gb-provider-text">{provider.description}</p>

                    <dl className="gb-provider-rows">
                        <div>
                            <dt>Accepted</dt>
                            <dd>{provider.accepted}</dd>
                        </div>
                        {provider.rows.map((row) => (
                            <div key={row.label}>
                                <dt>{row.label}</dt>
                                <dd title={row.note || undefined}>
                                    {row.value}
                                    {row.note ? <span className="gb-provider-note">{row.note}</span> : null}
                                </dd>
                            </div>
                        ))}
                    </dl>

                    <div className="gb-provider-actions">
                        <a className="gb-btn gb-btn-sm" href={provider.configureUrl}>
                            <Settings2 size={14} aria-hidden="true" />
                            Configure
                        </a>
                        <a className="gb-btn gb-btn-sm" href={provider.logsUrl}>
                            <ListTree size={14} aria-hidden="true" />
                            View logs
                        </a>
                    </div>
                </section>
            ))}
        </div>
    );
}
