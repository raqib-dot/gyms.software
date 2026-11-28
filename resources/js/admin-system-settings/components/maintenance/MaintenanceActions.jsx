import React from 'react';
import {
    Activity,
    AlertTriangle,
    Database,
    KeyRound,
    PauseCircle,
    PlayCircle,
    RotateCcw,
    Wrench,
} from 'lucide-react';
import { Badge, Spinner } from '../ui.jsx';

export function MaintenanceQuickActions({ pending, queuePaused, onHealthCheck, onClearCache, onPauseQueue, onResumeServices }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-quick-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-quick-title">Quick Actions</h2>
                </div>
            </header>
            <div className="sys-sec-quick-grid">
                <button type="button" className="sys-sec-quick-card" onClick={onHealthCheck} disabled={pending.healthCheck}>
                    {pending.healthCheck ? <Spinner size={16} /> : <Activity size={16} aria-hidden="true" />}
                    <strong>Run Health Check</strong>
                    <span>Check the app URL, database, cache, queue and storage</span>
                </button>

                <button type="button" className="sys-sec-quick-card" onClick={onClearCache} disabled={pending.clearCache}>
                    {pending.clearCache ? <Spinner size={16} /> : <Database size={16} aria-hidden="true" />}
                    <strong>Clear Cache</strong>
                    <span>Clear all application caches</span>
                </button>

                <button
                    type="button"
                    className="sys-sec-quick-card is-amber"
                    onClick={onPauseQueue}
                    disabled={pending.queuePause || queuePaused}
                >
                    {pending.queuePause ? <Spinner size={16} /> : <PauseCircle size={16} aria-hidden="true" />}
                    <strong>Pause Queue</strong>
                    <span>{queuePaused ? 'Workers are already paused' : 'Hold all queued jobs'}</span>
                </button>

                <button
                    type="button"
                    className="sys-sec-quick-card"
                    onClick={onResumeServices}
                    disabled={pending.queuePause || !queuePaused}
                >
                    {pending.queuePause ? <Spinner size={16} /> : <PlayCircle size={16} aria-hidden="true" />}
                    <strong>Resume Services</strong>
                    <span>{queuePaused ? 'Resume queue processing' : 'Workers are running'}</span>
                </button>
            </div>
        </section>
    );
}

export function MaintenanceChecklist({ checklist }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-mnt-checklist-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-mnt-checklist-title">Maintenance Checklist</h2>
                </div>
            </header>
            <ul className="sys-mnt-checklist">
                {checklist.map((item) => (
                    <li key={item.key} className={`is-${item.status}`} title={item.detail || undefined}>
                        <span className="sys-mnt-check-dot" aria-hidden="true" />
                        <strong>{item.label}</strong>
                        <span>{item.status === 'complete' ? 'Complete' : 'Pending'}</span>
                    </li>
                ))}
            </ul>
        </section>
    );
}

export function MaintenanceDangerZone({ ops, pending, onForceEnter, onRollbackInfo, onRevokeTokens }) {
    return (
        <section className="sys-panel sys-sec-dangerzone" aria-labelledby="sys-mnt-danger-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title sys-danger-title">
                    <AlertTriangle size={16} aria-hidden="true" />
                    <h2 id="sys-mnt-danger-title">Danger Zone</h2>
                </div>
            </header>

            <div className="sys-sec-danger-grid">
                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><Wrench size={15} aria-hidden="true" /></span>
                    <strong>Force Enter Maintenance</strong>
                    <p>Immediately put the site into maintenance mode, skipping the schedule.</p>
                    <button
                        type="button"
                        className="sys-button-danger is-solid sys-sec-small-button"
                        onClick={onForceEnter}
                        disabled={pending.forceEnter || ops.maintenance}
                    >
                        {pending.forceEnter ? <Spinner size={13} /> : null}
                        {ops.maintenance ? 'Already in maintenance' : 'Enter Now'}
                    </button>
                </div>

                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><RotateCcw size={15} aria-hidden="true" /></span>
                    <strong>Emergency Rollback</strong>
                    <p>Restore the cluster registry from the last backup. Runs from the server console only.</p>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onRollbackInfo}>
                        How to roll back
                    </button>
                </div>

                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><KeyRound size={15} aria-hidden="true" /></span>
                    <strong>
                        Revoke Bypass Tokens
                        {!ops.bypass_token_set ? <Badge tone="neutral">None set</Badge> : null}
                    </strong>
                    <p>Invalidate the bypass token so no one can skip the maintenance page.</p>
                    <button
                        type="button"
                        className="sys-button-danger is-solid sys-sec-small-button"
                        onClick={onRevokeTokens}
                        disabled={pending.revokeToken || !ops.bypass_token_set}
                    >
                        {pending.revokeToken ? <Spinner size={13} /> : null}
                        Revoke
                    </button>
                </div>
            </div>
        </section>
    );
}
