import React from 'react';
import { Boxes, Clock3, Cpu, Database, GitBranch, Globe, HardDrive, Link2, Users } from 'lucide-react';
import { SectionCard } from '../../admin-server-node-edit/components/fields';

export const LAUNCH_STEPS = [
    { title: 'Create the Vultr server', body: 'The instance is ordered on the selected account, region and plan.' },
    { title: 'Set up the site in NodePanel', body: 'System user, database and site are created and the domain routed through Cloudflare.' },
    { title: 'Deploy from GitHub', body: 'The repository is cloned, dependencies installed and assets built on the node.' },
    { title: 'Register in the cluster', body: 'The node record, API token and NODE_ID are written and env sync runs.' },
    { title: 'Ready for tenants', body: 'Once the first heartbeat lands, the node can host gyms.' },
];

export default function LaunchSummaryCard({ form, catalog, baseDomain, launchDefaults, repoDefaults, readiness }) {
    const regions = catalog.regions || [];
    const plans = catalog.plans || [];
    const selectedRegion = regions.find((region) => region.id === form.vultr_region);
    const selectedPlan = plans.find((plan) => plan.id === form.vultr_plan);
    const planCost = selectedPlan?.monthly_cost !== null && selectedPlan?.monthly_cost !== undefined ? `$${selectedPlan.monthly_cost}/mo` : null;
    const host = form.node_subdomain ? `${form.node_subdomain}.${baseDomain}` : null;
    const repo = `${form.repo_owner.trim() || repoDefaults.owner || 'owner'}/${form.repo_name.trim() || repoDefaults.name || 'repo'}@${form.repo_branch.trim() || repoDefaults.branch || 'main'}`;
    const maxTenants = form.max_tenants.trim();

    const rows = [
        { icon: Link2, label: 'Node URL', value: host ? `https://${host}` : 'Choose a subdomain', muted: !host, mono: Boolean(host) },
        {
            icon: Globe,
            label: 'Location',
            value: form.vultr_region
                ? `${form.vultr_region}${selectedRegion?.city ? ` · ${selectedRegion.city}` : ''}${form.region ? ` · ${form.region}` : ''}`
                : 'Not selected',
            muted: !form.vultr_region,
        },
        {
            icon: Cpu,
            label: 'Plan',
            value: form.vultr_plan ? `${form.vultr_plan}${planCost ? ` · ${planCost}` : ''}` : 'Not selected',
            muted: !form.vultr_plan,
        },
        { icon: Users, label: 'Max Tenants', value: maxTenants === '' ? 'Unlimited' : maxTenants },
        {
            icon: Boxes,
            label: 'Default Assignment',
            value: <span className={`sne-badge sne-badge-xs ${form.is_default_assignment ? 'is-green' : 'is-neutral'}`}>{form.is_default_assignment ? 'Eligible' : 'Not eligible'}</span>,
        },
        {
            icon: HardDrive,
            label: 'Hardware Follow-up',
            value: <span className={`sne-badge sne-badge-xs ${form.hardware_required ? 'is-amber' : 'is-neutral'}`}>{form.hardware_required ? 'Required' : 'Not required'}</span>,
        },
        { icon: GitBranch, label: 'Deploys', value: repo, mono: true },
        {
            icon: Database,
            label: 'Stack',
            value: [launchDefaults.siteType, launchDefaults.phpVersion ? `PHP ${launchDefaults.phpVersion}` : null, launchDefaults.databaseEngine].filter(Boolean).join(' · ') || '—',
        },
        { icon: Clock3, label: 'Estimated time', value: '8–12 minutes' },
    ];

    return (
        <SectionCard
            step="3"
            title="Launch Summary"
            subtitle="What will be built from this form"
            action={(
                <span className={`sne-badge ${readiness.ready ? 'is-green' : 'is-neutral'}`}>
                    {readiness.ready ? 'Ready to launch' : `${readiness.done} of ${readiness.total} required fields`}
                </span>
            )}
        >
            <dl className="sne-meta-list">
                {rows.map((row) => {
                    const Icon = row.icon;
                    return (
                        <div className="sne-meta-row" key={row.label}>
                            <dt><Icon size={14} aria-hidden="true" />{row.label}</dt>
                            <dd className={`${row.muted ? 'is-muted' : ''} ${row.mono ? 'is-mono' : ''}`} title={typeof row.value === 'string' ? row.value : undefined}>{row.value}</dd>
                        </div>
                    );
                })}
            </dl>

            <ol className="sne-steps">
                {LAUNCH_STEPS.map((step, index) => (
                    <li key={step.title}>
                        <span className="sne-steps-num" aria-hidden="true">{index + 1}</span>
                        <div>
                            <p className="sne-steps-title">{step.title}</p>
                            <p className="sne-steps-body">{step.body}</p>
                        </div>
                    </li>
                ))}
            </ol>
        </SectionCard>
    );
}
