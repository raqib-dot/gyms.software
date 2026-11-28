import React, { useState } from 'react';
import { Activity, FileText, LayoutDashboard, ListChecks, ServerCog } from 'lucide-react';
import { Badge } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthGauge } from '../email/EmailRail.jsx';
import { formatCount, formatDateTime } from './advancedShared.jsx';

const toneForCheck = (status) => {
    switch (status) {
        case 'pass':
            return 'green';
        case 'warn':
            return 'amber';
        case 'fail':
            return 'red';
        default:
            return 'neutral';
    }
};

const stateLabel = (status) => {
    switch (status) {
        case 'pass':
            return 'Healthy';
        case 'warn':
            return 'Warning';
        case 'fail':
            return 'Critical';
        default:
            return 'Unknown';
    }
};

export function AdvancedHealthCard({ health, onViewReport }) {
    const hasScore = health && health.score !== null && health.score !== undefined;

    return (
        <section className="sys-panel" aria-labelledby="sys-adv-health-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-adv-health-title">Advanced Health</h2>
                </div>
            </header>

            {hasScore ? (
                <>
                    <HealthGauge score={Number(health.score) || 0} level={health.level || ''} label="Advanced health" />
                    <ul className="sys-sec-health-list sys-eml-health-list">
                        {(health.checks || []).map((check) => (
                            <li key={check.key} className={`is-${toneForCheck(check.status)}`} title={check.message}>
                                <span className="sys-sec-health-dot" aria-hidden="true" />
                                <span className="sys-eml-health-label">{check.label}</span>
                                <span className="sys-eml-health-state">{stateLabel(check.status)}</span>
                            </li>
                        ))}
                    </ul>
                    <button type="button" className="sys-sec-link" onClick={onViewReport}>
                        View Health Report &rarr;
                    </button>
                </>
            ) : (
                <div className="sys-sec-health-empty">
                    <p><strong>Not yet assessed</strong></p>
                    <p>Health is computed from live scheduler, queue, cache, backup and database checks.</p>
                </div>
            )}
        </section>
    );
}

export function RecentAdvancedActivityCard({ activity, viewAllUrl }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-adv-activity-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-adv-activity-title">Recent Advanced Activity</h2>
                </div>
                {viewAllUrl ? <a className="sys-sec-link" href={viewAllUrl}>View All</a> : null}
            </header>

            {(activity || []).length === 0 ? (
                <p className="sys-int-card-note">No advanced settings activity has been recorded yet.</p>
            ) : (
                <ul className="sys-int-activity sys-adv-activity">
                    {activity.map((entry) => (
                        <li key={entry.id}>
                            <span className={`sys-event-dot is-${entry.tone || 'blue'}`} aria-hidden="true" />
                            <div>
                                <strong>{entry.title}</strong>
                                {entry.detail ? <p>{entry.detail}</p> : null}
                            </div>
                            <time title={entry.createdAt ? formatDateTime(entry.createdAt) : ''}>
                                {entry.createdAt ? relativeTime(entry.createdAt) : ''}
                            </time>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function ResourceBar({ label, pct, detail }) {
    const tone = pct === null || pct === undefined
        ? 'neutral'
        : (pct >= 90 ? 'red' : (pct >= 75 ? 'amber' : 'green'));

    return (
        <li className="sys-adv-resource">
            <div className="sys-adv-resource-head">
                <span>{label}</span>
                <em>{pct === null || pct === undefined ? (detail || 'Not available') : `${pct}%`}</em>
            </div>
            {pct === null || pct === undefined ? null : (
                <div
                    className={`sys-adv-resource-bar is-${tone}`}
                    role="progressbar"
                    aria-valuenow={pct}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-label={`${label} ${pct}%`}
                >
                    <span style={{ width: `${Math.max(2, Math.min(100, pct))}%` }} />
                </div>
            )}
        </li>
    );
}

export function SystemResourcesCard({ resources }) {
    const nodes = resources.nodes || [];
    const [scope, setScope] = useState('local');

    const selectedNode = scope === 'local' ? null : nodes.find((node) => String(node.id) === scope) || null;

    const local = resources.local || {};
    const view = selectedNode
        ? {
            cpuPct: selectedNode.cpuPct,
            memoryPct: selectedNode.memTotalMb
                ? Math.round((selectedNode.memUsedMb / selectedNode.memTotalMb) * 100)
                : null,
            diskPct: null,
            diskFree: selectedNode.diskFreeGb !== null && selectedNode.diskFreeGb !== undefined
                ? `${selectedNode.diskFreeGb} GB free`
                : null,
            queuePending: null,
            lastDeployAt: null,
        }
        : local;

    return (
        <section className="sys-panel" aria-labelledby="sys-adv-resources-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-adv-resources-title">System Resources</h2>
                </div>
            </header>

            {nodes.length > 1 ? (
                <label className="sys-field sys-adv-node-scope">
                    <span className="sys-field-label">Server scope</span>
                    <select
                        className="sys-mnt-select"
                        value={scope}
                        onChange={(event) => setScope(event.target.value)}
                    >
                        <option value="local">This node (live)</option>
                        {nodes.map((node) => (
                            <option key={node.id} value={String(node.id)}>
                                {node.name}{node.isAdmin ? ' (admin)' : ''}{node.online ? '' : ' — offline'}
                            </option>
                        ))}
                    </select>
                </label>
            ) : null}

            <ul className="sys-adv-resources">
                <ResourceBar label="CPU Load" pct={view.cpuPct} />
                <ResourceBar label="Memory Usage" pct={view.memoryPct} />
                <ResourceBar label="Disk Usage" pct={view.diskPct} detail={view.diskFree} />
                <li className="sys-adv-resource is-row">
                    <span>Queue Backlog</span>
                    <em>{view.queuePending === null || view.queuePending === undefined
                        ? 'Not available'
                        : `${formatCount(view.queuePending)} pending`}</em>
                </li>
                <li className="sys-adv-resource is-row">
                    <span>Last Deploy</span>
                    <em>{view.lastDeployAt ? formatDateTime(view.lastDeployAt) : 'Not available'}</em>
                </li>
                {selectedNode ? (
                    <li className="sys-adv-resource is-row">
                        <span>Heartbeat</span>
                        <em>{selectedNode.lastHeartbeatAt ? relativeTime(selectedNode.lastHeartbeatAt) : 'Never'}</em>
                    </li>
                ) : null}
            </ul>
            {selectedNode ? (
                <p className="sys-adv-note">Metrics reported by this node&apos;s last heartbeat.</p>
            ) : null}
        </section>
    );
}

export function DeveloperShortcutsCard({ routes, managed, onInspectQueue, onEnvironmentReport }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-adv-shortcuts-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-adv-shortcuts-title">Developer Shortcuts</h2>
                </div>
            </header>

            <div className="sys-adv-shortcut-grid">
                <a className="sys-adv-shortcut" href={routes.errorReports}>
                    <FileText size={16} aria-hidden="true" />
                    <span>View Logs</span>
                </a>
                <button
                    type="button"
                    className="sys-adv-shortcut is-disabled"
                    disabled
                    title={managed.horizon}
                >
                    <LayoutDashboard size={16} aria-hidden="true" />
                    <span>Horizon not configured</span>
                </button>
                <button type="button" className="sys-adv-shortcut" onClick={onInspectQueue}>
                    <ListChecks size={16} aria-hidden="true" />
                    <span>Inspect Queue</span>
                </button>
                <button type="button" className="sys-adv-shortcut" onClick={onEnvironmentReport}>
                    <ServerCog size={16} aria-hidden="true" />
                    <span>Environment Report</span>
                </button>
            </div>
        </section>
    );
}

export function SafeModeBanner({ safeMode, onExit, pending }) {
    if (!safeMode?.enabled) {
        return null;
    }

    return (
        <div className="sys-adv-safemode-banner" role="status">
            <Activity size={15} aria-hidden="true" />
            <div>
                <strong>Emergency Safe Mode is on.</strong>{' '}
                Non-essential automation is paused ({(safeMode.pausedTasks || []).join(', ')}).
                {safeMode.reason ? ` Reason: ${safeMode.reason}` : ''}
                {safeMode.enabledAt ? ` Since ${formatDateTime(safeMode.enabledAt)}.` : ''}
            </div>
            <button type="button" className="sys-button sys-sec-small-button" onClick={onExit} disabled={pending}>
                Exit Safe Mode
            </button>
        </div>
    );
}

export function ManagedNoteBadge({ children }) {
    return <Badge tone="neutral">{children}</Badge>;
}
