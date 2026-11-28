import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { PlusCircle, ServerCog } from 'lucide-react';
import { timeAgo } from './formatters';
import ClusterBanner from './components/ClusterBanner';
import SummaryCards from './components/SummaryCards';
import NodeFleet from './components/NodeFleet';
import { OperationalAttention, CapacityByRegion } from './components/AttentionRail';
import ActivityPanel from './components/ActivityPanel';
import ClusterSettingsPanel from './components/ClusterSettingsPanel';

const TABS = [
    { key: 'overview', label: 'Overview' },
    { key: 'nodes', label: 'Nodes' },
    { key: 'activity', label: 'Activity' },
    { key: 'settings', label: 'Cluster settings' },
];

export default function ServerNodesApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [tab, setTab] = useState('overview');
    const [autoRefresh, setAutoRefresh] = useState(true);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);

    const dataUrl = payload?.urls?.data;
    const refreshMs = Math.max(15, payload?.heartbeat?.interval ?? 60) * 1000;

    const load = useCallback(async () => {
        if (!dataUrl) {
            return;
        }
        abortRef.current?.abort();
        const controller = new AbortController();
        abortRef.current = controller;
        setLoading(true);
        setError(null);

        try {
            const response = await fetch(dataUrl, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            setPayload(await response.json());
        } catch (fetchError) {
            if (fetchError.name !== 'AbortError') {
                console.error('Server nodes refresh failed.', fetchError);
                setError('Could not refresh. Showing the last loaded data.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    useEffect(() => {
        if (!autoRefresh) {
            return undefined;
        }
        const refresh = setInterval(() => {
            if (document.visibilityState === 'visible') {
                load();
            }
        }, refreshMs);

        return () => clearInterval(refresh);
    }, [load, autoRefresh, refreshMs]);

    useEffect(() => {
        const clock = setInterval(() => setNowMs(Date.now()), 5000);
        return () => clearInterval(clock);
    }, []);

    const nodes = payload?.nodes ?? [];
    const alerts = payload?.alerts ?? [];
    const updatedAgo = useMemo(() => timeAgo(payload?.generatedAt, nowMs), [payload?.generatedAt, nowMs]);

    if (!payload) {
        return (
            <div className="admin-server-nodes">
                <section className="srv-card srv-panel">
                    <h2>Server Nodes</h2>
                    <p className="srv-rail-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className={`admin-server-nodes${loading ? ' is-loading' : ''}`}>
            <header className="srv-header">
                <div className="srv-header-titles">
                    <p className="srv-breadcrumb">Infrastructure <span aria-hidden="true">›</span> Server nodes</p>
                    <div className="srv-title-row">
                        <h1>Server Nodes</h1>
                        <span className="srv-live-badge">
                            <span className="srv-dot is-green" aria-hidden="true" />
                            Live cluster
                        </span>
                    </div>
                    <p className="srv-subtitle">Monitor health, capacity and tenant distribution across every connected server.</p>
                </div>

                <div className="srv-header-actions">
                    <div className="srv-refresh">
                        <button
                            type="button"
                            role="switch"
                            aria-checked={autoRefresh}
                            className={`srv-switch ${autoRefresh ? 'is-on' : ''}`}
                            onClick={() => setAutoRefresh((value) => !value)}
                        >
                            <span aria-hidden="true" />
                        </button>
                        <div>
                            <span>Auto-refresh</span>
                            <small>{updatedAgo ? `Updated ${updatedAgo}` : 'Waiting for first refresh'}</small>
                        </div>
                    </div>
                    <a className="srv-btn srv-btn-outline" href={payload.urls.create}>
                        <ServerCog size={15} aria-hidden="true" />
                        Register existing
                    </a>
                    <a className="srv-btn srv-btn-primary" href={payload.urls.launchCreate}>
                        <PlusCircle size={15} aria-hidden="true" />
                        Provision new node
                    </a>
                </div>
            </header>

            <nav className="srv-tabs" role="tablist" aria-label="Server node views">
                {TABS.map((entry) => (
                    <button
                        key={entry.key}
                        type="button"
                        role="tab"
                        aria-selected={tab === entry.key}
                        className={`srv-tab ${tab === entry.key ? 'is-active' : ''}`}
                        onClick={() => setTab(entry.key)}
                    >
                        {entry.label}
                        {entry.key === 'nodes' ? <span className="srv-tab-count">{nodes.length}</span> : null}
                        {entry.key === 'activity' && payload.incidents.some((incident) => incident.active) ? (
                            <span className="srv-tab-count is-risk">!</span>
                        ) : null}
                    </button>
                ))}
            </nav>

            {error ? <div className="srv-card srv-panel srv-error" role="alert">{error}</div> : null}

            {tab === 'overview' ? (
                <>
                    <ClusterBanner cluster={payload.cluster} heartbeat={payload.heartbeat} nowMs={nowMs} />
                    <SummaryCards summary={payload.summary} alerts={alerts} />
                    <div className="srv-main-grid">
                        <NodeFleet nodes={nodes} urls={payload.urls} nowMs={nowMs} />
                        <div className="srv-rail">
                            <OperationalAttention alerts={alerts} />
                            <CapacityByRegion
                                regions={payload.regions}
                                currentServer={payload.currentServer}
                                urls={payload.urls}
                            />
                        </div>
                    </div>
                </>
            ) : null}

            {tab === 'nodes' ? (
                <NodeFleet nodes={nodes} urls={payload.urls} nowMs={nowMs} />
            ) : null}

            {tab === 'activity' ? (
                <ActivityPanel launches={payload.launches} incidents={payload.incidents} nowMs={nowMs} />
            ) : null}

            {tab === 'settings' ? (
                <ClusterSettingsPanel
                    currentServer={payload.currentServer}
                    heartbeat={payload.heartbeat}
                    csrf={payload.csrf}
                    urls={payload.urls}
                />
            ) : null}

            <p className="srv-footnote">
                Heartbeats arrive every {payload.heartbeat.interval}s; a node counts as stale after {payload.heartbeat.staleAfter}s without one.
            </p>
        </div>
    );
}
