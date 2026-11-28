import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    ExternalLink,
    ListFilter,
    MoreHorizontal,
    Plug2,
    Plus,
    ScrollText,
    Search,
    Settings2,
    Zap,
} from 'lucide-react';
import { Spinner, Switch } from '../ui.jsx';
import { relativeTime } from '../security/securityPrimitives.jsx';
import { HealthBadge, IntegrationIcon, StatusBadge } from './integrationsShared.jsx';

const STATUS_FILTERS = [
    { key: 'all', label: 'All statuses' },
    { key: 'active', label: 'Active' },
    { key: 'inactive', label: 'Inactive' },
    { key: 'not_configured', label: 'Not configured' },
];

function RowMenu({ row, pending, onConfigure, onTest, onToggle, onLogs, legacyUrl }) {
    const [open, setOpen] = useState(false);
    const menuRef = useRef(null);

    useEffect(() => {
        if (!open) {
            return undefined;
        }
        const onClick = (event) => {
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setOpen(false);
            }
        };
        const onKey = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
            }
        };
        document.addEventListener('mousedown', onClick);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onClick);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    const item = (label, icon, onSelect, { disabled = false } = {}) => (
        <button
            type="button"
            role="menuitem"
            disabled={disabled}
            onClick={() => {
                setOpen(false);
                onSelect();
            }}
        >
            {icon}
            {label}
        </button>
    );

    return (
        <div className="sys-int-rowmenu" ref={menuRef}>
            <button
                type="button"
                className="sys-int-iconbtn"
                aria-label={`More actions for ${row.name}`}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((current) => !current)}
            >
                <MoreHorizontal size={15} aria-hidden="true" />
            </button>
            {open ? (
                <div className="sys-int-menu" role="menu" aria-label={`${row.name} actions`}>
                    {item('Configure', <Settings2 size={13} aria-hidden="true" />, onConfigure)}
                    {item('Test connection', <Zap size={13} aria-hidden="true" />, onTest, { disabled: Boolean(pending) })}
                    {row.canToggle
                        ? item(row.enabled ? 'Disable' : 'Enable', <Plug2 size={13} aria-hidden="true" />, () => onToggle(!row.enabled))
                        : null}
                    {item('View logs', <ScrollText size={13} aria-hidden="true" />, onLogs)}
                    <a role="menuitem" href={`${legacyUrl}`} target="_blank" rel="noreferrer">
                        <ExternalLink size={13} aria-hidden="true" />
                        Advanced (legacy page)
                    </a>
                </div>
            ) : null}
        </div>
    );
}

export default function IntegrationsTable({
    integrations,
    categories,
    categoryFilter,
    onCategoryFilter,
    pending,
    legacyUrl,
    onConfigure,
    onTest,
    onToggle,
    onLogs,
    onAdd,
}) {
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');

    const filtered = useMemo(() => {
        const query = search.trim().toLowerCase();
        return integrations.filter((row) => {
            if (categoryFilter !== 'all' && row.category !== categoryFilter) {
                return false;
            }
            if (statusFilter !== 'all' && row.status !== statusFilter) {
                return false;
            }
            if (query === '') {
                return true;
            }
            return `${row.name} ${row.description} ${row.categoryLabel}`.toLowerCase().includes(query);
        });
    }, [integrations, search, statusFilter, categoryFilter]);

    const lastSync = (row) => {
        const at = row.lastActivityAt || row.lastTest?.testedAt || row.lastConfiguredAt;
        return at ? relativeTime(at) : '—';
    };

    return (
        <section className="sys-panel sys-int-table-panel" aria-labelledby="sys-int-table-title">
            <header className="sys-panel-head sys-int-table-head">
                <div className="sys-panel-title">
                    <h2 id="sys-int-table-title">Integrations</h2>
                    <p>Connect and manage the third-party services used by the platform.</p>
                </div>
                <div className="sys-int-table-tools">
                    <label className="sys-int-search">
                        <Search size={14} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Search integrations…"
                            value={search}
                            aria-label="Search integrations"
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </label>
                    <label className="sys-int-filter">
                        <ListFilter size={14} aria-hidden="true" />
                        <select
                            value={statusFilter}
                            aria-label="Filter by status"
                            onChange={(event) => setStatusFilter(event.target.value)}
                        >
                            {STATUS_FILTERS.map(({ key, label }) => (
                                <option key={key} value={key}>{label}</option>
                            ))}
                        </select>
                    </label>
                    <label className="sys-int-filter">
                        <select
                            value={categoryFilter}
                            aria-label="Filter by category"
                            onChange={(event) => onCategoryFilter(event.target.value)}
                        >
                            <option value="all">All categories</option>
                            {categories.map((category) => (
                                <option key={category.key} value={category.key}>{category.label}</option>
                            ))}
                        </select>
                    </label>
                    <button type="button" className="sys-button sys-button-primary sys-int-add" onClick={onAdd}>
                        <Plus size={14} aria-hidden="true" />
                        Add Integration
                    </button>
                </div>
            </header>

            <div className="sys-int-table-wrap">
                <table className="sys-int-table">
                    <thead>
                        <tr>
                            <th scope="col">Integration</th>
                            <th scope="col">Category</th>
                            <th scope="col">Status</th>
                            <th scope="col">Health</th>
                            <th scope="col">Last Sync</th>
                            <th scope="col" className="sys-int-actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {filtered.length === 0 ? (
                            <tr>
                                <td colSpan={6} className="sys-int-empty">
                                    No integrations match this search or filter.
                                </td>
                            </tr>
                        ) : filtered.map((row) => (
                            <tr key={row.key}>
                                <td data-label="Integration">
                                    <button
                                        type="button"
                                        className="sys-int-name"
                                        onClick={() => onConfigure(row.key)}
                                    >
                                        <IntegrationIcon icon={row.icon} accent={row.accent} />
                                        <span>
                                            <strong>{row.name}</strong>
                                            <small>{row.description}</small>
                                        </span>
                                    </button>
                                </td>
                                <td data-label="Category">
                                    <span className={`sys-int-category is-${row.accent}`}>{row.categoryLabel}</span>
                                </td>
                                <td data-label="Status">
                                    {row.canToggle ? (
                                        <span className="sys-int-status-toggle">
                                            {pending[`toggle:${row.key}`] ? <Spinner size={13} /> : (
                                                <Switch
                                                    checked={Boolean(row.enabled)}
                                                    onChange={(next) => onToggle(row.key, next)}
                                                    labelledBy={undefined}
                                                />
                                            )}
                                            <StatusBadge status={row.status} />
                                        </span>
                                    ) : (
                                        <StatusBadge status={row.status} />
                                    )}
                                </td>
                                <td data-label="Health">
                                    {pending[`test:${row.key}`]
                                        ? <span className="sys-int-health is-neutral"><Spinner size={13} /> Testing…</span>
                                        : <HealthBadge health={row.health} lastTest={row.lastTest} />}
                                </td>
                                <td data-label="Last Sync">{lastSync(row)}</td>
                                <td data-label="Actions" className="sys-int-actions-col">
                                    <div className="sys-int-actions">
                                        <button
                                            type="button"
                                            className="sys-int-iconbtn"
                                            title="Test connection"
                                            aria-label={`Test ${row.name} connection`}
                                            disabled={Boolean(pending[`test:${row.key}`])}
                                            onClick={() => onTest(row.key)}
                                        >
                                            <Zap size={15} aria-hidden="true" />
                                        </button>
                                        <button
                                            type="button"
                                            className="sys-int-iconbtn"
                                            title="Configure"
                                            aria-label={`Configure ${row.name}`}
                                            onClick={() => onConfigure(row.key)}
                                        >
                                            <Settings2 size={15} aria-hidden="true" />
                                        </button>
                                        <RowMenu
                                            row={row}
                                            pending={pending[`test:${row.key}`]}
                                            legacyUrl={legacyUrl}
                                            onConfigure={() => onConfigure(row.key)}
                                            onTest={() => onTest(row.key)}
                                            onToggle={(next) => onToggle(row.key, next)}
                                            onLogs={() => onLogs(row.key)}
                                        />
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
