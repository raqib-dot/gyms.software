import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { timeAgo } from '../admin-server-nodes/formatters';
import HeaderBar from './components/HeaderBar';
import FlashBanners from './components/FlashBanners';
import HeroStats from './components/HeroStats';
import NodeOverviewCard from './components/NodeOverviewCard';
import ConfigCard from './components/ConfigCard';
import HeartbeatCard from './components/HeartbeatCard';
import SystemStatsCard from './components/SystemStatsCard';
import TenantsCard from './components/TenantsCard';
import SyncQueueCard from './components/SyncQueueCard';
import { NetworkCard, DiagnosticsCard, LoginActivityCard, NodeEventsCard } from './components/RailCards';
import DiagnosticsModal from './components/DiagnosticsModal';

export default function ServerNodeViewApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [autoRefresh, setAutoRefresh] = useState(true);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [diagnosticsOpen, setDiagnosticsOpen] = useState(false);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);

    // Verify results only exist on the initial server render; keep them stable
    // so background polls do not wipe the panel mid-read. Success/error flash
    // banners are rendered by the app shell, not here.
    const flashRef = useRef({
        clusterVerify: initialPayload?.clusterVerify ?? null,
    });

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
                console.error('Server node refresh failed.', fetchError);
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

    const updatedAgo = useMemo(() => timeAgo(payload?.generatedAt, nowMs), [payload?.generatedAt, nowMs]);

    if (!payload) {
        return (
            <div className="admin-server-node-view">
                <section className="snv-card snv-panel">
                    <h2>Server node</h2>
                    <p className="snv-empty">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const { node, heartbeat, stats, urls, csrf } = payload;

    return (
        <div className={`admin-server-node-view${loading ? ' is-loading' : ''}`}>
            <HeaderBar
                node={node}
                heartbeat={heartbeat}
                urls={urls}
                csrf={csrf}
                danger={payload.danger}
                updatedAgo={updatedAgo}
                onOpenDiagnostics={() => setDiagnosticsOpen(true)}
            />

            <FlashBanners pollError={error} />

            <HeroStats payload={payload} />

            <div className="snv-main-grid">
                <div className="snv-main-col">
                    <NodeOverviewCard payload={payload} csrf={csrf} onOpenDiagnostics={() => setDiagnosticsOpen(true)} />

                    <div className="snv-split">
                        <ConfigCard
                            node={node}
                            config={payload.config}
                            urls={urls}
                            csrf={csrf}
                            clusterVerify={flashRef.current.clusterVerify}
                        />
                        <HeartbeatCard
                            node={node}
                            heartbeat={heartbeat}
                            metricSamples={payload.metricSamples}
                            outages={payload.outages}
                            diagnostics={payload.diagnostics}
                            autoRefresh={autoRefresh}
                            onToggleAutoRefresh={() => setAutoRefresh((value) => !value)}
                            onOpenDiagnostics={() => setDiagnosticsOpen(true)}
                            nowMs={nowMs}
                        />
                    </div>

                    <SystemStatsCard stats={stats} />

                    <div className="snv-bottom">
                        <TenantsCard node={node} tenants={payload.tenants} urls={urls} csrf={csrf} />
                        <SyncQueueCard syncQueue={payload.syncQueue} urls={urls} nowMs={nowMs} />
                    </div>
                </div>

                <aside className="snv-rail">
                    <NetworkCard network={payload.network} node={node} nowMs={nowMs} />
                    <DiagnosticsCard diagnostics={payload.diagnostics} />
                    <LoginActivityCard logins={payload.logins} urls={urls} nowMs={nowMs} />
                    <NodeEventsCard events={payload.events} nowMs={nowMs} />
                </aside>
            </div>

            <p className="snv-footnote">
                Auto-refresh every {heartbeat.interval}s for live heartbeat state; a node counts as stale after {heartbeat.staleAfter}s without a heartbeat.
            </p>

            {diagnosticsOpen ? (
                <DiagnosticsModal diagnostics={payload.diagnostics} node={node} onClose={() => setDiagnosticsOpen(false)} />
            ) : null}
        </div>
    );
}
