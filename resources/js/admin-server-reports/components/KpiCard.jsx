import React from 'react';
import { Activity, CircleCheck, CircleX, Clock, Server, TriangleAlert } from 'lucide-react';
import { formatNumber } from '../formatters';

const meta = {
    totalServers: { icon: Server, tone: 'blue' },
    onlineNodes: { icon: CircleCheck, tone: 'green' },
    warningNodes: { icon: TriangleAlert, tone: 'amber' },
    offlineNodes: { icon: CircleX, tone: 'rose' },
    avgUptime: { icon: Clock, tone: 'blue' },
    avgResponse: { icon: Activity, tone: 'violet' },
};

export default function KpiCard({ kpi }) {
    const { icon: Icon, tone } = meta[kpi.key] ?? meta.totalServers;
    const value = kpi.value == null
        ? '—'
        : `${formatNumber(kpi.value)}${kpi.suffix ?? ''}`;

    return (
        <div className="asr-card asr-kpi">
            <span className={`asr-kpi-icon tone-${tone}`}>
                <Icon size={20} aria-hidden="true" />
            </span>
            <div className="asr-kpi-body">
                <p className="asr-kpi-label">{kpi.label}</p>
                <p className="asr-kpi-value">{value}</p>
                {kpi.note && <p className="asr-kpi-note">{kpi.note}</p>}
            </div>
        </div>
    );
}
