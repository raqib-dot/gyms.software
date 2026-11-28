import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    Cpu,
    HardDrive,
    MemoryStick,
    MoreHorizontal,
    Search,
    Server,
    ShieldCheck,
    Globe,
} from 'lucide-react';
import { formatPct, formatNumber, stateLabel, timeAgo } from '../formatters';

const PAGE_SIZE = 8;

const STATE_ORDER = ['healthy', 'attention', 'maintenance', 'offline'];

function ResourceChip({ icon: Icon, label, value }) {
    if (value == null) {
        return (
            <span className="srv-res is-empty" title={`${label}: no stats yet`}>
                <Icon size={13} aria-hidden="true" />
                <strong>—</strong>
                <small>{label}</small>
            </span>
        );
    }

    const tone = value >= 90 ? 'is-risk' : value >= 75 ? 'is-warn' : '';

    return (
        <span className={`srv-res ${tone}`} title={`${label} at ${formatPct(value)}`}>
            <Icon size={13} aria-hidden="true" />
            <strong>{formatPct(value)}</strong>
            <small>{label}</small>
        </span>
    );
}

function RowMenu({ node }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onClick = (event) => {
            if (ref.current && !ref.current.contains(event.target)) {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);
        return () => document.removeEventListener('mousedown', onClick);
    }, [open]);

    return (
        <div className="srv-row-menu" ref={ref}>
            <button
                type="button"
                className="srv-icon-btn"
                onClick={() => setOpen((value) => !value)}
                aria-haspopup="true"
                aria-expanded={open}
                aria-label={`More actions for ${node.name}`}
            >
                <MoreHorizontal size={16} aria-hidden="true" />
            </button>
            {open ? (
                <div className="srv-menu" role="menu">
                    <a role="menuitem" href={node.urls.show}>Health &amp; config</a>
                    {node.urls.edit ? <a role="menuitem" href={node.urls.edit}>Edit node</a> : null}
                    {node.url ? (
                        <a role="menuitem" href={node.url} target="_blank" rel="noreferrer">Open node URL</a>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function StatusBars({ graph, uptimePct24h }) {
    return (
        <div className="srv-status-cell">
            <div
                className="srv-bars"
                role="img"
                aria-label={`Heartbeat over the last hour, oldest to newest; uptime last 24h ${formatPct(uptimePct24h, 2)}`}
                title="Last hour, 5-minute segments"
            >
                {(graph ?? []).map((point, index) => (
                    // eslint-disable-next-line react/no-array-index-key
                    <span key={index} className={point ? 'is-up' : 'is-down'} />
                ))}
            </div>
            <small>
                {uptimePct24h != null ? `${formatPct(uptimePct24h, 2)} uptime (24h)` : 'No uptime data yet'}
            </small>
        </div>
    );
}

function NodeRow({ node, nowMs }) {
    const heartbeatAgo = timeAgo(node.lastHeartbeatAt, nowMs);
    const capacityPct = node.maxTenants ? Math.round((node.tenants / node.maxTenants) * 100) : null;

    let healthNote = heartbeatAgo;
    if (node.isAdmin) {
        healthNote = 'Serving this page';
    } else if (!node.lastHeartbeatAt) {
        healthNote = 'No heartbeat yet';
    }

    return (
        <tr>
            <td>
                <div className="srv-node-cell">
                    <span className={`srv-node-icon ${node.isAdmin ? 'is-admin' : ''}`} aria-hidden="true">
                        {node.isAdmin ? <ShieldCheck size={17} /> : <Server size={17} />}
                    </span>
                    <div>
                        <div className="srv-node-name">
                            <a href={node.urls.show}>{node.name}</a>
                            {node.isAdmin ? <span className="srv-tag is-blue">Admin</span> : <span className="srv-tag">Client</span>}
                            {node.isCurrentServer ? <span className="srv-tag is-green">Local</span> : null}
                            {node.isDefaultAssignment && !node.isAdmin ? <span className="srv-tag">Default pool</span> : null}
                        </div>
                        <p className="srv-node-sub">
                            <Globe size={12} aria-hidden="true" />
                            {node.region ?? 'No region'}
                            {node.host ? <span> · {node.host}</span> : null}
                        </p>
                    </div>
                </div>
            </td>

            <td>
                <span className={`srv-health is-${node.state}`}>
                    <span className="srv-dot" aria-hidden="true" />
                    {stateLabel(node.state)}
                </span>
                <p className="srv-cell-note">{healthNote}</p>
                {node.activeOutageSince ? (
                    <p className="srv-cell-note is-risk">Outage since {timeAgo(node.activeOutageSince, nowMs)}</p>
                ) : null}
            </td>

            <td>
                {node.hostsTenants ? (
                    <div className="srv-tenants">
                        <p>
                            <strong>{formatNumber(node.tenants)}</strong>
                            <span> / {node.maxTenants != null ? formatNumber(node.maxTenants) : '—'}</span>
                            {capacityPct != null ? <em>{capacityPct}% used</em> : null}
                        </p>
                        {capacityPct != null ? (
                            <span className="srv-meter" role="presentation">
                                <span style={{ width: `${Math.min(100, capacityPct)}%` }} />
                            </span>
                        ) : null}
                    </div>
                ) : (
                    <div className="srv-tenants">
                        <p><strong>{formatNumber(node.tenants)}</strong><span> / —</span></p>
                        <p className="srv-cell-note">Control only</p>
                    </div>
                )}
            </td>

            <td>
                <div className="srv-res-row">
                    <ResourceChip icon={Cpu} label="CPU" value={node.cpuPct} />
                    <ResourceChip icon={MemoryStick} label="RAM" value={node.ramPct} />
                    <ResourceChip icon={HardDrive} label="Disk" value={node.diskUsedPct} />
                </div>
            </td>

            <td>
                {node.laravelVersion ? (
                    <>
                        <p className="srv-version">v{node.laravelVersion}</p>
                        <p className="srv-cell-note">
                            {node.phpVersion ? `PHP ${node.phpVersion}` : ''}
                        </p>
                        {node.versionOutOfSync ? <span className="srv-tag is-amber">Differs from admin</span> : null}
                    </>
                ) : (
                    <p className="srv-cell-note">No stats yet</p>
                )}
            </td>

            <td>
                <StatusBars graph={node.graph} uptimePct24h={node.uptimePct24h} />
            </td>

            <td className="srv-actions-cell">
                <a className="srv-btn srv-btn-outline" href={node.urls.show}>Manage</a>
                <RowMenu node={node} />
            </td>
        </tr>
    );
}

export default function NodeFleet({ nodes, urls, nowMs }) {
    const [search, setSearch] = useState('');
    const [state, setState] = useState('all');
    const [region, setRegion] = useState('all');
    const [role, setRole] = useState('all');
    const [page, setPage] = useState(1);

    const regions = useMemo(
        () => [...new Set(nodes.map((node) => node.region).filter(Boolean))].sort(),
        [nodes]
    );

    const stateCounts = useMemo(() => {
        const counts = {};
        for (const node of nodes) {
            counts[node.state] = (counts[node.state] ?? 0) + 1;
        }
        return counts;
    }, [nodes]);

    const filtered = useMemo(() => {
        const query = search.trim().toLowerCase();

        return nodes.filter((node) => {
            if (state !== 'all' && node.state !== state) {
                return false;
            }
            if (region !== 'all' && (node.region ?? '') !== region) {
                return false;
            }
            if (role === 'admin' && !node.isAdmin) {
                return false;
            }
            if (role === 'client' && node.isAdmin) {
                return false;
            }
            if (query === '') {
                return true;
            }

            return [node.name, node.url, node.host, node.region, node.uuid]
                .some((value) => value && value.toLowerCase().includes(query));
        });
    }, [nodes, search, state, region, role]);

    const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
    const safePage = Math.min(page, pageCount);
    const pageRows = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE);

    const setFilter = (setter) => (value) => {
        setter(value);
        setPage(1);
    };

    return (
        <section className="srv-card srv-fleet">
            <header className="srv-fleet-head">
                <div>
                    <h2>
                        Node fleet
                        <span className="srv-count-chip">{filtered.length} shown</span>
                    </h2>
                    <p>Live infrastructure health, tenant load and software version status.</p>
                </div>
            </header>

            <div className="srv-fleet-toolbar">
                <label className="srv-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        placeholder="Search nodes, URL or region..."
                        value={search}
                        onChange={(event) => setFilter(setSearch)(event.target.value)}
                        aria-label="Search nodes"
                    />
                </label>

                <div className="srv-chip-row" role="group" aria-label="Filter by health">
                    <button
                        type="button"
                        className={`srv-chip ${state === 'all' ? 'is-active' : ''}`}
                        onClick={() => setFilter(setState)('all')}
                    >
                        All <strong>{nodes.length}</strong>
                    </button>
                    {STATE_ORDER.filter((key) => (stateCounts[key] ?? 0) > 0).map((key) => (
                        <button
                            key={key}
                            type="button"
                            className={`srv-chip ${state === key ? 'is-active' : ''}`}
                            onClick={() => setFilter(setState)(key)}
                        >
                            {stateLabel(key)} <strong>{stateCounts[key]}</strong>
                        </button>
                    ))}
                </div>

                <select
                    value={region}
                    onChange={(event) => setFilter(setRegion)(event.target.value)}
                    aria-label="Filter by region"
                >
                    <option value="all">All regions</option>
                    {regions.map((value) => <option key={value} value={value}>{value}</option>)}
                </select>

                <select
                    value={role}
                    onChange={(event) => setFilter(setRole)(event.target.value)}
                    aria-label="Filter by role"
                >
                    <option value="all">All roles</option>
                    <option value="admin">Admin</option>
                    <option value="client">Client</option>
                </select>
            </div>

            <div className="srv-table-wrap">
                <table className="srv-table">
                    <thead>
                        <tr>
                            <th>Server node</th>
                            <th>Health</th>
                            <th>Tenants</th>
                            <th>Live resources</th>
                            <th>Version</th>
                            <th>Last hour</th>
                            <th className="srv-actions-cell">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pageRows.map((node) => <NodeRow key={node.id} node={node} nowMs={nowMs} />)}
                        {pageRows.length === 0 ? (
                            <tr>
                                <td colSpan={7}>
                                    <div className="srv-empty">
                                        {nodes.length === 0 ? (
                                            <>
                                                <h3>No server nodes yet</h3>
                                                <p>Add a client server to start distributing tenants.</p>
                                                <a className="srv-btn srv-btn-primary" href={urls.create}>Register existing node</a>
                                            </>
                                        ) : (
                                            <>
                                                <h3>No nodes match these filters</h3>
                                                <p>Clear the search or filters to see the full fleet.</p>
                                            </>
                                        )}
                                    </div>
                                </td>
                            </tr>
                        ) : null}
                    </tbody>
                </table>
            </div>

            <footer className="srv-fleet-footer">
                <span>Showing {pageRows.length} of {filtered.length} nodes</span>
                {pageCount > 1 ? (
                    <nav className="srv-pager" aria-label="Node pages">
                        <button type="button" disabled={safePage <= 1} onClick={() => setPage(safePage - 1)}>
                            Previous
                        </button>
                        {Array.from({ length: pageCount }, (_, index) => index + 1).map((value) => (
                            <button
                                key={value}
                                type="button"
                                className={value === safePage ? 'is-active' : ''}
                                onClick={() => setPage(value)}
                            >
                                {value}
                            </button>
                        ))}
                        <button type="button" disabled={safePage >= pageCount} onClick={() => setPage(safePage + 1)}>
                            Next
                        </button>
                    </nav>
                ) : null}
            </footer>
        </section>
    );
}
