import React from 'react';
import { Bug, Code2, HardDrive, Layers, ListChecks, Package, Server } from 'lucide-react';
import { Badge, SectionCard } from './ui.jsx';

const EM_DASH = '—';

export function OverviewRow({ icon: Icon, label, value, badge = null }) {
    return (
        <li className="sys-overview-row">
            <span className="sys-overview-icon">
                <Icon size={15} aria-hidden="true" />
            </span>
            <span className="sys-overview-label">{label}</span>
            <span className="sys-overview-value">
                {badge || (value ? String(value) : EM_DASH)}
            </span>
        </li>
    );
}

export default function SystemOverviewCard({ overview }) {
    const debugBadge = (
        <Badge tone={overview.debugMode ? 'amber' : 'green'}>
            {overview.debugMode ? 'Enabled' : 'Disabled'}
        </Badge>
    );

    return (
        <SectionCard labelId="sys-overview-title" title="System Overview">
            <ol className="sys-overview-rows">
                <OverviewRow icon={Code2} label="PHP Version" value={overview.phpVersion} />
                <OverviewRow icon={Package} label="Laravel Version" value={overview.laravelVersion} />
                <OverviewRow icon={Server} label="Environment" value={overview.environment} />
                <OverviewRow icon={Bug} label="Debug Mode" badge={debugBadge} />
                <OverviewRow icon={Layers} label="Cache Driver" value={overview.cacheDriver} />
                <OverviewRow icon={ListChecks} label="Queue Connection" value={overview.queueConnection} />
                <OverviewRow icon={HardDrive} label="Storage Driver" value={overview.storageDriver} />
            </ol>
        </SectionCard>
    );
}
