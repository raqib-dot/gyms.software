import React from 'react';

const STATE_META = {
    healthy: { label: 'Healthy', tone: 'green' },
    degraded: { label: 'Degraded', tone: 'amber' },
    maintenance: { label: 'Maintenance', tone: 'blue' },
    offline: { label: 'Offline', tone: 'rose' },
};

export default function NodeHealthCard({ nodes, urls }) {
    const list = Array.isArray(nodes) ? nodes : [];

    return (
        <section className="csq-card csq-panel">
            <header className="csq-card-head">
                <h2>Node Health</h2>
                {urls?.serversIndex ? (
                    <a className="csq-head-link" href={urls.serversIndex}>View all nodes →</a>
                ) : null}
            </header>

            {list.length === 0 ? (
                <p className="csq-empty">No server nodes registered.</p>
            ) : (
                <ul className="csq-node-list">
                    {list.map((node) => {
                        const meta = STATE_META[node.state] ?? { label: node.state, tone: 'blue' };
                        return (
                            <li key={node.id}>
                                <a className="csq-node-row" href={node.showUrl}>
                                    <span className="csq-node-icon" aria-hidden="true">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
                                            <rect x="3" y="4" width="18" height="7" rx="2" />
                                            <rect x="3" y="13" width="18" height="7" rx="2" />
                                            <line x1="7" y1="7.5" x2="7.01" y2="7.5" />
                                            <line x1="7" y1="16.5" x2="7.01" y2="16.5" />
                                        </svg>
                                    </span>
                                    <span className="csq-node-meta">
                                        <span className="csq-node-name">{node.name}</span>
                                        <span className="csq-subtle">{node.url}</span>
                                        {node.queue ? (
                                            <span className="csq-node-queue">
                                                {node.queue.pending} pending · {node.queue.retrying} retrying · {node.queue.failed} failed
                                            </span>
                                        ) : null}
                                        {node.queueError ? (
                                            <span className="csq-error">{node.queueError}</span>
                                        ) : null}
                                    </span>
                                    <span className={`csq-node-state is-${meta.tone}`}>
                                        <span className="csq-status-dot" aria-hidden="true" />
                                        {meta.label}
                                    </span>
                                    <span className="csq-node-chevron" aria-hidden="true">›</span>
                                </a>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
