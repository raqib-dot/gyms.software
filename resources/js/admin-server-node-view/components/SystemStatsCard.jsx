import React from 'react';
import {
    BarChart3, CircleDollarSign, Cpu, Database, Gauge, Layers, MemoryStick, SquareTerminal, TerminalSquare, Wrench,
} from 'lucide-react';
import { formatNumber, formatPct } from '../../admin-server-nodes/formatters';

function StatItem({ icon: Icon, tone = 'blue', label, value, note, valueTone = null }) {
    return (
        <div className="snv-stat-item">
            <span className={`snv-stat-icon is-${tone}`} aria-hidden="true"><Icon size={15} /></span>
            <div>
                <span className="snv-stat-label">{label}</span>
                <span className={`snv-stat-value${valueTone ? ` is-${valueTone}` : ''}`}>{value}</span>
                {note ? <span className="snv-stat-note">{note}</span> : null}
            </div>
        </div>
    );
}

export default function SystemStatsCard({ stats }) {
    if (!stats.present) {
        return (
            <section className="snv-card snv-panel">
                <header className="snv-card-head">
                    <h2><BarChart3 size={16} aria-hidden="true" /> System Stats</h2>
                </header>
                <p className="snv-empty">No stats received yet. Use “Poll Stats” to fetch a live snapshot from this node.</p>
            </section>
        );
    }

    return (
        <section className="snv-card snv-panel">
            <header className="snv-card-head">
                <h2><BarChart3 size={16} aria-hidden="true" /> System Stats</h2>
            </header>

            <div className="snv-stat-grid">
                {stats.stripe ? (
                    <StatItem
                        icon={CircleDollarSign}
                        tone="violet"
                        label="Stripe Keys Pushed"
                        value={stats.stripe.keysPresent ? 'Yes' : 'No'}
                        valueTone={stats.stripe.keysPresent ? 'ok' : 'risk'}
                        note={`Billing: ${stats.stripe.billingEnabled ? 'enabled' : 'disabled'} · Webhook: ${stats.stripe.webhookPresent ? 'present' : 'missing'}`}
                    />
                ) : null}
                <StatItem
                    icon={Database}
                    tone="blue"
                    label="DB Connections"
                    value={stats.activeConnections != null ? formatNumber(stats.activeConnections) : '—'}
                    note="Active connections"
                />
                <StatItem
                    icon={SquareTerminal}
                    tone="green"
                    label="Shell Exec"
                    value={stats.shellExec == null ? '—' : (stats.shellExec ? 'Enabled' : 'Disabled')}
                    valueTone={stats.shellExec == null ? null : (stats.shellExec ? 'ok' : 'risk')}
                    note="Status"
                />
                <StatItem
                    icon={TerminalSquare}
                    tone="amber"
                    label="Proc Open"
                    value={stats.procOpen == null ? '—' : (stats.procOpen ? 'Enabled' : 'Disabled')}
                    valueTone={stats.procOpen == null ? null : (stats.procOpen ? 'ok' : 'risk')}
                    note="Status"
                />

                <StatItem icon={Layers} tone="blue" label="PHP Version" value={stats.phpVersion ?? '—'} />
                <StatItem icon={Layers} tone="rose" label="Laravel Version" value={stats.laravelVersion ?? '—'} />
                <StatItem icon={Database} tone="green" label="MySQL Version" value={stats.mysqlVersion ?? '—'} />
                <StatItem icon={SquareTerminal} tone="violet" label="PHP SAPI" value={stats.phpSapi ?? '—'} />

                <StatItem
                    icon={Cpu}
                    tone="blue"
                    label="CPU Usage"
                    value={stats.cpuPct != null ? formatPct(stats.cpuPct, 1) : '—'}
                    note={stats.load1m != null ? `load ${stats.load1m}` : null}
                />
                <StatItem
                    icon={MemoryStick}
                    tone="green"
                    label="Memory Usage"
                    value={stats.memUsedMb != null && stats.memTotalMb != null
                        ? `${formatNumber(stats.memUsedMb)} / ${formatNumber(stats.memTotalMb)} MB`
                        : '—'}
                    note={stats.ramPct != null ? formatPct(stats.ramPct, 0) : null}
                />
                <StatItem
                    icon={Gauge}
                    tone="amber"
                    label="Load Average (1m)"
                    value={stats.load1m != null ? String(stats.load1m) : '—'}
                    note={stats.diskFreeGb != null ? `${stats.diskFreeGb} GB disk free` : null}
                />
                <StatItem
                    icon={Wrench}
                    tone="violet"
                    label="Stats Version"
                    value={stats.statsVersion != null ? `v${stats.statsVersion}` : '—'}
                    note="Current"
                />
            </div>

            {stats.disableFunctions ? (
                <p className="snv-disable-functions">
                    <span>disable_functions:</span> <code>{stats.disableFunctions}</code>
                </p>
            ) : null}
        </section>
    );
}
