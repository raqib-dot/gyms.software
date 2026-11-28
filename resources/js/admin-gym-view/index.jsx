import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowLeft,
    ArrowRight,
    BadgeCheck,
    BarChart3,
    Building2,
    CalendarDays,
    CheckCircle2,
    CircleDollarSign,
    Database,
    Edit3,
    ExternalLink,
    Globe2,
    HardDrive,
    Info,
    KeyRound,
    Link2,
    Mail,
    MoreHorizontal,
    RefreshCw,
    Server,
    ShieldCheck,
    UserRound,
    UsersRound,
    X,
    XCircle,
} from 'lucide-react';
import { MagicSsoModal } from '../admin-shared/MagicSsoModal.jsx';
import '../../css/admin-gym-view.css';

const asArray = (value) => (Array.isArray(value) ? value : []);

const readPayload = () => {
    const payloadNode = document.getElementById('admin-gym-view-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch {
        return {};
    }
};

const buildPoints = (series, width = 390, height = 110) => {
    const values = asArray(series).map((point) => Number(point.value || 0));
    const cleanValues = values.length > 0 ? values : [0];
    const max = Math.max(...cleanValues, 1);
    const min = Math.min(...cleanValues, 0);
    const range = Math.max(max - min, 1);
    const padding = 10;
    const step = cleanValues.length > 1 ? (width - padding * 2) / (cleanValues.length - 1) : 0;

    return cleanValues.map((value, index) => {
        const x = padding + index * step;
        const y = height - padding - ((value - min) / range) * (height - padding * 2);

        return `${x.toFixed(2)},${y.toFixed(2)}`;
    }).join(' ');
};

const formatRole = (value) => String(value || 'Owner').replace(/_/g, ' ').replace(/\b\w/g, (char) => char.toUpperCase());

const cleanUnset = (value) => {
    const text = String(value || '').trim();
    return text === 'Not set' || text === 'Not assigned' ? '' : text;
};

const buildViewMagicSsoRequest = (payload, loginUrl) => {
    const gym = payload.gym || {};
    const owner = payload.owner || {};
    const hosting = payload.hosting || {};
    const status = payload.status || {};
    const tenantUrl = cleanUnset(gym.tenantBaseUrl) || (cleanUnset(gym.primaryDomain) ? `https://${cleanUnset(gym.primaryDomain)}` : '');

    return {
        loginUrl,
        gymName: gym.name || payload.meta?.title || 'Selected Gym',
        gymInitials: gym.initials || 'GY',
        ownerName: cleanUnset(owner.name),
        ownerEmail: cleanUnset(owner.email) || cleanUnset(gym.email),
        tenantHostname: cleanUnset(gym.primaryDomain) || cleanUnset(gym.platformHostname) || cleanUnset(gym.customDomain),
        tenantUrl,
        serverName: hosting.server || 'Admin (local)',
        serverHealth: hosting.database || 'No data available',
        region: hosting.region || gym.location || 'No data available',
        statusLabel: status.pill || 'Active',
        loginAsName: 'Software Admin',
        loginRoleLabel: 'Super Admin',
    };
};

function ButtonLink({ href, children, icon: Icon, primary = false, disabled = false, ...props }) {
    const className = primary ? 'agv-button agv-button-primary' : 'agv-button';

    if (!href || disabled) {
        return (
            <button type="button" className={`${className} is-disabled`} disabled {...props}>
                {Icon ? <Icon size={16} aria-hidden="true" /> : null}
                <span>{children}</span>
            </button>
        );
    }

    return (
        <a className={className} href={href} {...props}>
            {Icon ? <Icon size={16} aria-hidden="true" /> : null}
            <span>{children}</span>
        </a>
    );
}

function Panel({ title, icon: Icon, children, action, className = '' }) {
    return (
        <section className={`agv-panel ${className}`}>
            <header className="agv-panel-head">
                <div>
                    {Icon ? <Icon size={18} aria-hidden="true" /> : null}
                    <h2>{title}</h2>
                </div>
                {action}
            </header>
            {children}
        </section>
    );
}

function Header({ payload, openMagicSso }) {
    const routes = payload.routes || {};

    return (
        <header className="agv-page-head">
            <div>
                <nav className="agv-breadcrumb" aria-label="Breadcrumb">
                    <a href={routes.index || '/admin/gyms'}>All Gyms</a>
                    <span>/</span>
                    <span>{payload.gym?.name || 'Gym Details'}</span>
                </nav>
                <h1>{payload.gym?.name || payload.meta?.title || 'Gym Details'}</h1>
                <p>{payload.meta?.subtitle || 'Gym Details'}</p>
            </div>
            <div className="agv-page-actions">
                <ButtonLink href={routes.edit} icon={Edit3} primary>Edit Gym</ButtonLink>
                <ButtonLink
                    href={routes.magicLogin}
                    icon={ExternalLink}
                    onClick={(event) => openMagicSso(event, routes.magicLogin)}
                >
                    Magic Login
                </ButtonLink>
                <ButtonLink href={routes.index || '/admin/gyms'} icon={ArrowLeft}>Back to Gyms</ButtonLink>
            </div>
        </header>
    );
}

function Notice({ notice }) {
    const [visible, setVisible] = useState(Boolean(notice));
    if (!notice || !visible) {
        return null;
    }

    return (
        <div className="agv-notice" role="status">
            <Info size={20} aria-hidden="true" />
            <div>
                <strong>{notice.title}</strong>
                <span>{notice.body}</span>
            </div>
            <button type="button" aria-label="Dismiss notice" onClick={() => setVisible(false)}>
                <X size={18} aria-hidden="true" />
            </button>
        </div>
    );
}

function InfoPanel({ gym }) {
    const topFields = [
        ['Gym Name', gym?.name],
        ['Subdomain', gym?.subdomain],
        ['Custom Domain', gym?.customDomain],
        ['Email', gym?.email],
        ['Phone', gym?.phone],
        ['Address', gym?.address],
    ];
    const bottomFields = [
        ['Timezone', gym?.timezone],
        ['Currency', gym?.currency],
        ['Language', gym?.language],
        ['Created', gym?.created],
        ['Gym ID', gym?.gymId],
    ];

    return (
        <Panel title="Gym Information" icon={Building2}>
            <div className="agv-info-grid">
                <div className="agv-gym-avatar">{gym?.initials || 'GY'}</div>
                <div className="agv-info-fields">
                    {topFields.map(([label, value]) => (
                        <div className="agv-field" key={label}>
                            <span>{label}</span>
                            <strong>{value || 'Not set'}</strong>
                        </div>
                    ))}
                </div>
            </div>
            <div className="agv-divider" />
            <div className="agv-compact-fields">
                {bottomFields.map(([label, value]) => (
                    <div className="agv-field" key={label}>
                        <span>{label}</span>
                        <strong>{value || 'Not set'}</strong>
                    </div>
                ))}
            </div>
        </Panel>
    );
}

function DomainPanel({ domain, routes }) {
    const completion = Math.max(0, Math.min(Number(domain?.setupCompletion || 0), 100));
    const dnsRecordsHref = routes?.edit ? `${routes.edit}#domain-dns` : null;

    return (
        <Panel title="Domain & DNS / BYOD Setup" icon={Globe2}>
            <div className="agv-domain-layout">
                <div className="agv-domain-list">
                    <InfoRow label="Custom Domain" value={domain?.customDomain || 'Not configured'} link={domain?.customDomain ? `https://${domain.customDomain}` : null} />
                    <InfoRow label="SSL Certificate" value={domain?.sslCertificate || 'Platform managed'} />
                    <InfoRow label="DNS Status" value={domain?.dnsStatus || 'Platform records active'} strong />
                    <ButtonLink href={dnsRecordsHref} icon={Database}>View DNS Records</ButtonLink>
                </div>
                <div className="agv-domain-progress">
                    <div>
                        <span>BYOD (Bring Your Own Domain)</span>
                        <strong>{completion}%</strong>
                    </div>
                    <p>Setup Completion</p>
                    <div className="agv-progress">
                        <span style={{ width: `${completion}%` }} />
                    </div>
                    <small>{domain?.completedTasks || 0} / {domain?.totalTasks || 19} tasks completed</small>
                    <div className="agv-domain-pairs">
                        <InfoRow label="Primary Domain" value={domain?.primaryDomain || 'Not configured'} />
                        <InfoRow label="CDN / Proxy" value={domain?.cdnProxy || 'Platform routing'} />
                    </div>
                </div>
            </div>
        </Panel>
    );
}

function InfoRow({ label, value, link, strong = false }) {
    return (
        <div className="agv-info-row">
            <span>{label}</span>
            {link ? (
                <a href={link} target="_blank" rel="noreferrer">{value}</a>
            ) : (
                <strong className={strong ? 'is-strong' : ''}>{value}</strong>
            )}
        </div>
    );
}

function StatsPanel({ stats }) {
    const points = buildPoints(stats?.series);

    return (
        <Panel
            title="Statistics"
            icon={BarChart3}
            action={<span className="agv-range-pill">Last 30 Days</span>}
        >
            <div className="agv-stats-layout">
                <div className="agv-stat-grid">
                    {asArray(stats?.cards).map((card) => (
                        <div className="agv-stat-cell" key={card.label}>
                            <span>{card.label}</span>
                            <strong>{card.value}</strong>
                            <small className={`is-${card.direction || 'flat'}`}>{card.trend ? `+ ${card.trend}` : 'No trend data'}</small>
                        </div>
                    ))}
                </div>
                <div className="agv-chart">
                    <span>{stats?.chartLabel || 'Active Members'}</span>
                    <svg viewBox="0 0 390 110" role="img" aria-label="Active members trend">
                        <polygon points={`10,100 ${points} 380,100`} aria-hidden="true" />
                        <polyline points={points} />
                    </svg>
                    <div>
                        {asArray(stats?.series).map((point) => <small key={point.label}>{point.label}</small>)}
                    </div>
                </div>
            </div>
        </Panel>
    );
}

function TimelinePanel({ timeline }) {
    const rows = asArray(timeline);

    return (
        <Panel title="Recent Activity / Timeline" icon={CalendarDays}>
            <div className="agv-timeline">
                {rows.length === 0 ? (
                    <p className="agv-empty-copy">No recent activity available.</p>
                ) : rows.map((item) => (
                    <div className="agv-timeline-row" key={`${item.time}-${item.label}`}>
                        <time>{item.time}</time>
                        <span>{item.label}</span>
                        <em className={`tone-${item.tone || 'blue'}`}>{item.tag}</em>
                    </div>
                ))}
            </div>
            <a className="agv-panel-link" href="#activity">View full activity logs <ArrowRight size={15} aria-hidden="true" /></a>
        </Panel>
    );
}

function NetworkPanel({ network, routes }) {
    const networkHref = routes?.edit ? `${routes.edit}#network-relations` : null;

    return (
        <Panel title="Linked Gyms / Network Relations" icon={UsersRound}>
            <div className="agv-network">
                <div>
                    <span>This gym is part of a network</span>
                    <strong>{network?.name || 'Standalone Gym'}</strong>
                    <small>{network?.summary || '1 gym in network'}</small>
                </div>
                <div className="agv-related">
                    <span>Related Gyms</span>
                    <div>
                        {asArray(network?.related).map((gym) => <em key={gym.name}>{gym.initials}</em>)}
                        {Number(network?.extraCount || 0) > 0 ? <b>+{network.extraCount}</b> : null}
                    </div>
                </div>
                <div>
                    <span>Network Owner</span>
                    <strong>{network?.ownerDomain || 'Not configured'}</strong>
                </div>
                <ButtonLink href={networkHref} icon={Link2}>View Network</ButtonLink>
            </div>
        </Panel>
    );
}

function StatusPanel({ status, routes }) {
    return (
        <Panel title="Status" icon={ShieldCheck} action={<span className={`agv-status-pill is-${status?.tone || 'active'}`}>{status?.pill || 'Active'}</span>}>
            <div className="agv-side-list">
                {asArray(status?.rows).map((row) => (
                    <div className="agv-status-row" key={row.label}>
                        <span className={`dot-${row.tone || 'neutral'}`} />
                        <small>{row.label}</small>
                        <strong>{row.value}</strong>
                    </div>
                ))}
            </div>
            <ButtonLink href={routes?.billing} icon={CircleDollarSign}>View Subscription</ButtonLink>
        </Panel>
    );
}

function HostingPanel({ hosting, routes }) {
    return (
        <Panel title="Server / Hosting" icon={Server}>
            <div className="agv-hosting-grid">
                <InfoRow label="Server" value={hosting?.server || 'Admin (local)'} />
                <InfoRow label="Region" value={hosting?.region || 'Global'} />
                <InfoRow label="Server Type" value={hosting?.serverType || 'Admin Local'} />
                <InfoRow label="Uptime (30 Days)" value={hosting?.uptime || 'No data available'} />
                <InfoRow label="Last Backup" value={hosting?.lastBackup || 'No data available'} />
                <InfoRow label="Database" value={hosting?.database || 'No data available'} strong />
            </div>
            <ButtonLink href={routes?.serverManagement} icon={HardDrive}>Server Management</ButtonLink>
        </Panel>
    );
}

function OwnerPanel({ owner, routes }) {
    return (
        <Panel title="Owner" icon={UserRound}>
            {owner?.fetchError ? <p className="agv-warning">{owner.fetchError}</p> : null}
            <div className="agv-owner">
                <span className="agv-owner-avatar">{owner?.initials || 'OW'}</span>
                <div className="agv-owner-fields">
                    <InfoRow label="Owner Name" value={owner?.name || 'No owner assigned'} />
                    <InfoRow label="Email" value={owner?.email || 'Not assigned'} />
                    <InfoRow label="Role" value={formatRole(owner?.role)} />
                    <InfoRow label="Status" value={owner?.status || 'Pending'} strong />
                    <InfoRow label="Member Since" value={owner?.memberSince || 'Unknown'} />
                </div>
            </div>
            <ButtonLink href={routes?.ownerProfile} icon={UserRound}>View Owner Profile</ButtonLink>
        </Panel>
    );
}

function ActionButton({ action, csrf, openMagicSso }) {
    const iconMap = {
        blue: KeyRound,
        slate: MoreHorizontal,
        red: XCircle,
        green: CheckCircle2,
    };
    const Icon = iconMap[action.tone] || MoreHorizontal;

    if (action.href && action.method === 'GET') {
        const isMagicLogin = action.label?.includes('Magic');

        return (
            <a
                className={`agv-action-row tone-${action.tone || 'slate'}`}
                href={action.href}
                onClick={isMagicLogin ? (event) => openMagicSso(event, action.href) : undefined}
            >
                <Icon size={17} aria-hidden="true" />
                <span>
                    <strong>{action.label}</strong>
                    <small>{action.description}</small>
                </span>
            </a>
        );
    }

    if (action.href && ['POST', 'PUT', 'DELETE'].includes(action.method)) {
        return (
            <form className={`agv-action-row tone-${action.tone || 'slate'}`} action={action.href} method="POST">
                <input type="hidden" name="_token" value={csrf || ''} />
                {action.method !== 'POST' ? <input type="hidden" name="_method" value={action.method} /> : null}
                {Object.entries(action.payload || {}).map(([name, value]) => (
                    <input type="hidden" name={name} value={value} key={name} />
                ))}
                <button type="submit">
                    <Icon size={17} aria-hidden="true" />
                    <span>
                        <strong>{action.label}</strong>
                        <small>{action.description}</small>
                    </span>
                </button>
            </form>
        );
    }

    return (
        <button type="button" className={`agv-action-row tone-${action.tone || 'slate'} is-disabled`} disabled>
            <Icon size={17} aria-hidden="true" />
            <span>
                <strong>{action.label}</strong>
                <small>{action.description}</small>
            </span>
        </button>
    );
}

function ActionsPanel({ actions, csrf, openMagicSso }) {
    return (
        <Panel title="Actions" icon={RefreshCw}>
            <div className="agv-action-grid">
                {asArray(actions).map((action) => <ActionButton action={action} csrf={csrf} openMagicSso={openMagicSso} key={action.label} />)}
            </div>
        </Panel>
    );
}

function IntegrationsPanel({ integrations, routes }) {
    return (
        <Panel title="Integrations & Health" icon={BadgeCheck}>
            <div className="agv-integration-list">
                {asArray(integrations).map((item) => (
                    <div className="agv-integration-row" key={item.label}>
                        <Mail size={15} aria-hidden="true" />
                        <span>{item.label}</span>
                        <strong>{item.provider}</strong>
                        <em className={`tone-${item.tone || 'neutral'}`}>{item.status}</em>
                    </div>
                ))}
            </div>
            <a className="agv-panel-link" href={routes?.integrations || '/admin/settings/integrations'}>View All Integrations <ArrowRight size={15} aria-hidden="true" /></a>
        </Panel>
    );
}

function MigrationPanel({ migration, routes, csrf }) {
    if (!migration?.canMove && asArray(migration?.history).length === 0) {
        return null;
    }

    return (
        <Panel title={migration?.label || 'Migrate Tenant Data'} icon={Server}>
            {migration?.canMove ? (
                <form className="agv-migration-form" action={routes?.moveTenant || '#'} method="POST">
                    <input type="hidden" name="_token" value={csrf || ''} />
                    <label>
                        <span>Target Server</span>
                        {/* Name comes from the payload so it cannot drift from what moveTenant validates. */}
                        <select name={migration.targetField || 'target_server_id'} defaultValue="" required>
                            <option value="" disabled>Choose a server</option>
                            {asArray(migration.serverTargets).map((target) => (
                                <option value={target.value} key={target.value}>{target.label}</option>
                            ))}
                        </select>
                    </label>
                    <button type="submit">Migrate Tenant Data</button>
                </form>
            ) : null}
            {asArray(migration?.history).length > 0 ? (
                <div className="agv-migration-history">
                    {asArray(migration.history).map((item) => (
                        <div className="agv-migration-row" key={item.id}>
                            <span>{item.status}</span>
                            <strong>{item.from} to {item.to}</strong>
                            <small>{item.created}</small>
                            {item.canResume ? (
                                <form action={item.resumeUrl} method="POST">
                                    <input type="hidden" name="_token" value={csrf || ''} />
                                    <button type="submit">Resume</button>
                                </form>
                            ) : null}
                        </div>
                    ))}
                </div>
            ) : null}
        </Panel>
    );
}

function AdminGymViewPage({ payload = {} }) {
    const [magicSsoRequest, setMagicSsoRequest] = useState(null);
    const openMagicSso = (event, loginUrl = payload.routes?.magicLogin) => {
        event.preventDefault();

        if (!loginUrl) {
            return;
        }

        setMagicSsoRequest(buildViewMagicSsoRequest(payload, loginUrl));
    };

    return (
        <div className="admin-gym-view-react">
            <Header payload={payload} openMagicSso={openMagicSso} />
            <Notice notice={payload.meta?.notice} />
            <div className="agv-layout">
                <main className="agv-main-stack">
                    <InfoPanel gym={payload.gym || {}} />
                    <DomainPanel domain={payload.domain || {}} routes={payload.routes || {}} />
                    <StatsPanel stats={payload.stats || {}} />
                    <TimelinePanel timeline={payload.timeline || []} />
                    <NetworkPanel network={payload.network || {}} routes={payload.routes || {}} />
                    <MigrationPanel migration={payload.migration || {}} routes={payload.routes || {}} csrf={payload.csrf} />
                </main>
                <aside className="agv-side-stack">
                    <StatusPanel status={payload.status || {}} routes={payload.routes || {}} />
                    <HostingPanel hosting={payload.hosting || {}} routes={payload.routes || {}} />
                    <OwnerPanel owner={payload.owner || {}} routes={payload.routes || {}} />
                    <ActionsPanel actions={payload.actions || []} csrf={payload.csrf} openMagicSso={openMagicSso} />
                    <IntegrationsPanel integrations={payload.integrations || []} routes={payload.routes || {}} />
                </aside>
            </div>
            <MagicSsoModal request={magicSsoRequest} onClose={() => setMagicSsoRequest(null)} />
        </div>
    );
}

export const mountAdminGymView = (mountNode = document.getElementById('admin-gym-view-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminGymViewPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminGymView());
} else {
    mountAdminGymView();
}
