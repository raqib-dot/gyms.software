import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChevronDown, ChevronLeft, Download, FileText, Printer, RefreshCw, Server } from 'lucide-react';
import useThemeMode, { chartPalette } from './hooks/useThemeMode';
import { timeAgo } from './formatters';
import KpiCard from './components/KpiCard';
import NodesPanel from './components/NodesPanel';
import NodeDetail from './components/NodeDetail';
import AlertsCard from './components/AlertsCard';
import IncidentsCard from './components/IncidentsCard';
import ClusterTrendCard from './components/ClusterTrendCard';
import DiskByNodeCard from './components/DiskByNodeCard';
import TenantsByNodeCard from './components/TenantsByNodeCard';

const REFRESH_INTERVAL_MS = 60000;

function DownloadMenu({ exportHref }) {
    const [open, setOpen] = useState(false);
    const containerRef = useRef(null);

    const onBlur = (event) => {
        if (!containerRef.current?.contains(event.relatedTarget)) {
            setOpen(false);
        }
    };

    return (
        <div className="asr-download" ref={containerRef} onBlur={onBlur}>
            <button type="button" className="asr-ghost-btn" onClick={() => setOpen((value) => !value)} aria-expanded={open}>
                <Download size={14} aria-hidden="true" />
                Download
                <ChevronDown size={13} aria-hidden="true" />
            </button>
            {open && (
                <div className="asr-menu">
                    <a href={exportHref} onClick={() => setOpen(false)}>
                        <FileText size={13} aria-hidden="true" />
                        CSV report
                    </a>
                    <button
                        type="button"
                        onClick={() => {
                            setOpen(false);
                            window.print();
                        }}
                    >
                        <Printer size={13} aria-hidden="true" />
                        Print
                    </button>
                </div>
            )}
        </div>
    );
}

export default function ServerReportsApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);
    const [selectedNodeId, setSelectedNodeId] = useState(initialPayload?.nodes?.[0]?.id ?? null);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const abortRef = useRef(null);
    const mode = useThemeMode();
    const palette = useMemo(() => chartPalette(mode), [mode]);

    const dataUrl = payload?.urls?.data;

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
                console.error('Server reports refresh failed.', fetchError);
                setError('Could not refresh the report data. Showing the last loaded figures.');
            }
        } finally {
            if (abortRef.current === controller) {
                setLoading(false);
            }
        }
    }, [dataUrl]);

    useEffect(() => {
        const refresh = setInterval(() => {
            if (document.visibilityState === 'visible') {
                load();
            }
        }, REFRESH_INTERVAL_MS);
        const clock = setInterval(() => setNowMs(Date.now()), 15000);

        return () => {
            clearInterval(refresh);
            clearInterval(clock);
        };
    }, [load]);

    if (!payload) {
        return (
            <div className="admin-server-reports">
                <div className="asr-card asr-panel">
                    <h2>Server Reports</h2>
                    <p className="asr-empty">The report data could not be loaded. Refresh the page to try again.</p>
                </div>
            </div>
        );
    }

    const nodes = payload.nodes ?? [];
    const selectedNode = nodes.find((node) => node.id === selectedNodeId) ?? nodes[0] ?? null;
    const generatedAgo = timeAgo(payload.generatedAt, nowMs);

    return (
        <div className={`admin-server-reports${loading ? ' is-loading' : ''}`}>
            <header className="asr-header">
                <div className="asr-header-titles">
                    <span className="asr-header-icon" aria-hidden="true">
                        <Server size={22} />
                    </span>
                    <div>
                        <h1>Server Reports</h1>
                        <p>Node status, resource usage, uptime, and incidents across the cluster.</p>
                    </div>
                </div>
                <div className="asr-header-actions">
                    <button type="button" className="asr-ghost-btn" onClick={load} disabled={loading}>
                        <RefreshCw size={14} aria-hidden="true" className={loading ? 'asr-spin' : ''} />
                        Refresh
                    </button>
                    <DownloadMenu exportHref={payload.urls.export} />
                    <a className="asr-ghost-btn" href={payload.urls.reports}>
                        <ChevronLeft size={14} aria-hidden="true" />
                        Back to reports
                    </a>
                </div>
            </header>

            {error && <div className="asr-card asr-panel asr-error" role="alert">{error}</div>}

            <div className="asr-kpi-grid">
                {payload.kpis.map((kpi) => <KpiCard key={kpi.key} kpi={kpi} />)}
            </div>

            <div className="asr-row-main">
                <NodesPanel nodes={nodes} selectedId={selectedNode?.id ?? null} onSelect={setSelectedNodeId} />
                {selectedNode ? (
                    <NodeDetail
                        node={selectedNode}
                        heartbeat={payload.heartbeat}
                        serverBaseUrl={payload.urls.serverBase}
                        nowMs={nowMs}
                    />
                ) : (
                    <section className="asr-card asr-panel asr-detail-panel">
                        <h2>No server nodes</h2>
                        <p className="asr-empty">
                            No nodes are registered yet. Add one under <a href={payload.urls.servers}>Server Nodes</a>.
                        </p>
                    </section>
                )}
            </div>

            <div className="asr-row-lower">
                <AlertsCard alerts={payload.alerts} onSelectNode={setSelectedNodeId} />
                <IncidentsCard incidents={payload.incidents} />
                <ClusterTrendCard trend={payload.clusterTrend} palette={palette} />
                <DiskByNodeCard nodes={nodes} onSelectNode={setSelectedNodeId} />
                <TenantsByNodeCard nodes={nodes} onSelectNode={setSelectedNodeId} />
            </div>

            <p className="asr-footnote">
                Updated {generatedAgo ?? 'just now'} · auto-refreshes every 60s
            </p>
        </div>
    );
}
