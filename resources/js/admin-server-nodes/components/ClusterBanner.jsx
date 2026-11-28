import React from 'react';
import { ShieldCheck, ShieldAlert, Globe, Server, Clock } from 'lucide-react';
import { timeAgo } from '../formatters';

export default function ClusterBanner({ cluster, heartbeat, nowMs }) {
    const monitor = cluster.monitor ?? {};
    const offline = cluster.offlineCount ?? 0;
    const allGood = offline === 0 && monitor.running;

    let statusText = 'All cluster services operational';
    if (offline > 0) {
        statusText = offline === 1 ? '1 node is offline' : `${offline} nodes are offline`;
    } else if (!monitor.running) {
        statusText = 'Heartbeat monitor has not run recently';
    }

    const lastRunAgo = timeAgo(monitor.lastRunAt, nowMs);

    return (
        <section className={`srv-card srv-banner ${allGood ? 'is-ok' : 'is-warn'}`}>
            <div className="srv-banner-main">
                <span className="srv-banner-icon" aria-hidden="true">
                    {allGood ? <ShieldCheck size={22} /> : <ShieldAlert size={22} />}
                </span>
                <div>
                    <p className="srv-banner-status">
                        <span className={`srv-dot ${allGood ? 'is-green' : 'is-amber'}`} aria-hidden="true" />
                        {statusText}
                    </p>
                    <h2>{cluster.name} cluster</h2>
                    <div className="srv-banner-meta">
                        {cluster.adminHost ? (
                            <span><Globe size={13} aria-hidden="true" /> {cluster.adminHost}</span>
                        ) : null}
                        {cluster.adminNodeName ? (
                            <span><Server size={13} aria-hidden="true" /> {cluster.adminNodeName}</span>
                        ) : null}
                        <span><Clock size={13} aria-hidden="true" /> {heartbeat.interval}s heartbeat</span>
                    </div>
                </div>
            </div>

            <div className="srv-banner-facts">
                <div>
                    <span className="srv-fact-label">Monitor scheduler</span>
                    <span className={`srv-fact-value ${monitor.running ? 'is-green' : 'is-amber'}`}>
                        <span className={`srv-dot ${monitor.running ? 'is-green' : 'is-amber'}`} aria-hidden="true" />
                        {monitor.running ? 'Running' : 'Not running'}
                    </span>
                    <span className="srv-fact-note">
                        {monitor.lastRunAt ? `Last sweep ${lastRunAgo}` : 'No run recorded yet'}
                    </span>
                </div>
                <div>
                    <span className="srv-fact-label">Last sweep</span>
                    <span className="srv-fact-value">
                        {monitor.lastResult
                            ? `${monitor.lastResult.alertsSent ?? 0} alerts, ${monitor.lastResult.recoveriesSent ?? 0} recoveries`
                            : '—'}
                    </span>
                    <span className="srv-fact-note">
                        {monitor.lastResult ? `${monitor.lastResult.nodes ?? '?'} nodes checked` : 'Waiting for first sweep'}
                    </span>
                </div>
                <div>
                    <span className="srv-fact-label">Pending tenant moves</span>
                    <span className="srv-fact-value">{cluster.pendingMoves ?? 0}</span>
                    <span className="srv-fact-note">
                        {(cluster.pendingMoves ?? 0) === 0 ? 'No action required' : 'Assignments in progress'}
                    </span>
                </div>
            </div>
        </section>
    );
}
