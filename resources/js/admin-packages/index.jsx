import React, { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { createRoot } from 'react-dom/client';
import {
    Archive,
    Building2,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ChevronsUpDown,
    Columns3,
    Download,
    Edit3,
    Eye,
    FileText,
    Filter,
    GripVertical,
    HelpCircle,
    Info,
    Lock,
    Mail,
    MoreHorizontal,
    Package,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    Settings2,
    SlidersHorizontal,
    Table2,
    Users,
    X,
} from 'lucide-react';
import { requestJson } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-packages.css';

const asArray = (value) => (Array.isArray(value) ? value : []);

const iconMap = {
    building: Building2,
    check: CheckCircle2,
    draft: FileText,
    package: Package,
};

const columnOptions = [
    { key: 'order', label: 'Order', sortable: true },
    { key: 'code', label: 'Code', sortable: true },
    { key: 'package', label: 'Package', sortable: true },
    { key: 'price', label: 'Price', sortable: true },
    { key: 'billing', label: 'Billing', sortable: true },
    { key: 'limits', label: 'Limits', sortable: false },
    { key: 'status', label: 'Status', sortable: false },
    { key: 'visibility', label: 'Visibility', sortable: false },
    { key: 'assignedGyms', label: 'Assigned Gyms', sortable: true },
    { key: 'lastUpdated', label: 'Last Updated', sortable: true },
];

const defaultVisibleColumns = columnOptions.map((column) => column.key);
const defaultSortConfig = { key: 'order', direction: 'asc' };

const sortAccessors = {
    order: (pkg) => Number(pkg.order || 0),
    code: (pkg) => pkg.code || '',
    package: (pkg) => pkg.name || '',
    price: (pkg) => Number(String(pkg.price?.amount || '0').replace(/,/g, '')),
    billing: (pkg) => pkg.billing || '',
    assignedGyms: (pkg) => Number(pkg.assignedGyms || 0),
    lastUpdated: (pkg) => {
        const raw = `${pkg.updatedAt?.label || ''} ${pkg.updatedAt?.detail || ''}`.trim();
        const parsed = Date.parse(raw);

        return Number.isNaN(parsed) ? raw : parsed;
    },
};

const readPayload = () => {
    const payloadNode = document.getElementById('admin-packages-props');
    if (!payloadNode?.textContent) {
        return {};
    }

    try {
        return JSON.parse(payloadNode.textContent);
    } catch (error) {
        console.error('Unable to parse admin packages payload.', error);
        return {};
    }
};

const updateQuery = (patch) => {
    const params = new URLSearchParams(window.location.search);

    Object.entries(patch).forEach(([key, value]) => {
        if (value === '' || value === null || value === undefined) {
            params.delete(key);
        } else {
            params.set(key, String(value));
        }
    });

    const query = params.toString();
    window.location.assign(query ? `${window.location.pathname}?${query}` : window.location.pathname);
};

const buildPoints = (values, width = 108, height = 28, padding = 3) => {
    const cleanValues = values.length > 0 ? values : [0];
    const max = Math.max(...cleanValues, 1);
    const min = Math.min(...cleanValues, 0);
    const range = Math.max(max - min, 1);
    const step = cleanValues.length > 1 ? (width - padding * 2) / (cleanValues.length - 1) : 0;

    return cleanValues.map((value, index) => {
        const x = padding + index * step;
        const y = height - padding - ((value - min) / range) * (height - padding * 2);

        return `${x.toFixed(2)},${y.toFixed(2)}`;
    }).join(' ');
};

const compareValues = (left, right) => {
    if (typeof left === 'number' && typeof right === 'number') {
        return left - right;
    }

    return String(left).localeCompare(String(right), undefined, { numeric: true, sensitivity: 'base' });
};

const formatSelectionLabel = (count) => `${count} package${count === 1 ? '' : 's'} selected`;

function formatPrice(price) {
    const amount = Number(String(price?.amount ?? 0).replace(/,/g, ''));
    const currency = price?.currency || 'GBP';

    try {
        return new Intl.NumberFormat('en-GB', {
            style: 'currency',
            currency,
        }).format(Number.isNaN(amount) ? 0 : amount);
    } catch (error) {
        return `${currency} ${Number.isNaN(amount) ? '0.00' : amount.toFixed(2)}`;
    }
}

function formatPeriod(period) {
    const cleanPeriod = String(period || 'month').toLowerCase();

    if (cleanPeriod === 'monthly') {
        return 'month';
    }

    if (cleanPeriod === 'yearly') {
        return 'year';
    }

    return cleanPeriod;
}

function isDefaultSort(sortConfig) {
    return sortConfig.key === defaultSortConfig.key && sortConfig.direction === defaultSortConfig.direction;
}

function SelectionCheckbox({ checked, indeterminate = false, ...props }) {
    const inputRef = useRef(null);

    useEffect(() => {
        if (inputRef.current) {
            inputRef.current.indeterminate = indeterminate;
        }
    }, [indeterminate]);

    return (
        <input
            ref={inputRef}
            className="apk-checkbox"
            type="checkbox"
            checked={checked}
            {...props}
        />
    );
}

function ToolbarButton({ children, icon: Icon, primary = false, className = '', ...props }) {
    return (
        <button type="button" className={`apk-button ${primary ? 'apk-button-primary' : ''} ${className}`} {...props}>
            {Icon ? <Icon size={16} aria-hidden="true" /> : null}
            <span>{children}</span>
        </button>
    );
}

function StatSparkline({ values, tone }) {
    const points = buildPoints(asArray(values));

    return (
        <svg className={`apk-sparkline tone-${tone || 'blue'}`} viewBox="0 0 108 28" role="img" aria-label="Package trend">
            <polyline points={points} />
        </svg>
    );
}

function PackageStats({ stats }) {
    return (
        <section className="apk-stats" aria-label="Package summary">
            {asArray(stats).map((stat) => {
                const Icon = iconMap[stat.icon] || Package;

                return (
                    <article className={`apk-stat tone-${stat.tone || 'blue'}`} key={stat.id}>
                        <div className="apk-stat-main">
                            <span className="apk-stat-icon">
                                <Icon size={20} aria-hidden="true" />
                            </span>
                            <div>
                                <div className="apk-stat-title">
                                    <p>{stat.label}</p>
                                    <Info size={13} aria-hidden="true" />
                                </div>
                                <strong>{stat.value}</strong>
                                <small>{stat.helper}</small>
                            </div>
                        </div>
                        <StatSparkline values={stat.sparkline} tone={stat.tone} />
                    </article>
                );
            })}
        </section>
    );
}

function SelectField({ label, name, value, children, onChange }) {
    return (
        <label className="apk-select">
            <span>{label}</span>
            <select name={name} defaultValue={value || ''} onChange={onChange}>
                {children}
            </select>
            <ChevronDown size={15} aria-hidden="true" />
        </label>
    );
}

function Filters({ payload, hasActiveFilters, onResetView }) {
    const filters = payload.filters || {};
    const routes = payload.routes || {};
    const submitOnChange = (event) => event.currentTarget.form?.requestSubmit();

    return (
        <section className="apk-filters" aria-label="Package filters">
            <form action={routes.index || '/admin/packages'} method="GET">
                <label className="apk-search">
                    <Search size={18} aria-hidden="true" />
                    <input
                        type="search"
                        name="search"
                        defaultValue={filters.search || ''}
                        placeholder="Search packages by name or code..."
                    />
                </label>

                <SelectField label="Status" name="status" value={filters.status} onChange={submitOnChange}>
                    <option value="">All Statuses</option>
                    <option value="active">Active</option>
                    <option value="draft">Draft</option>
                </SelectField>

                <SelectField label="Visibility" name="visibility" value={filters.visibility} onChange={submitOnChange}>
                    <option value="">All Visibility</option>
                    <option value="public">Public</option>
                    <option value="private">Private</option>
                </SelectField>

                <SelectField label="Billing Interval" name="billing_interval" value={filters.billing_interval} onChange={submitOnChange}>
                    <option value="">All Intervals</option>
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </SelectField>

                <SelectField label="Package Type" name="package_type" value={filters.package_type} onChange={submitOnChange}>
                    <option value="">All Types</option>
                    <option value="standard">Standard</option>
                    <option value="enterprise">Enterprise</option>
                </SelectField>

                <ToolbarButton icon={Filter} type="submit" className="apk-more-filters">
                    More Filters
                </ToolbarButton>

                {hasActiveFilters ? (
                    <button type="button" className="apk-clear-filters" onClick={onResetView}>
                        <RefreshCw size={15} aria-hidden="true" />
                        <span>Clear Filters</span>
                    </button>
                ) : null}
            </form>
        </section>
    );
}

function ActionToolbar({
    routes,
    selectedCount,
    density,
    exporting,
    onExport,
    onDensityToggle,
    onOpenTableSettings,
    onOpenHelp,
}) {
    return (
        <section className="apk-action-row" aria-label="Package actions">
            <div className="apk-action-left">
                <ToolbarButton icon={Download} onClick={onExport} disabled={exporting}>
                    {exporting ? 'Exporting...' : 'Export'}
                </ToolbarButton>
                <a className="apk-button" href={routes?.pricingRules || '/admin/addons'}>
                    <Settings2 size={16} aria-hidden="true" />
                    <span>Pricing Rules</span>
                </a>
            </div>
            <div className="apk-action-right">
                {selectedCount > 0 ? <span className="apk-toolbar-count">{formatSelectionLabel(selectedCount)}</span> : null}
                <ToolbarButton icon={SlidersHorizontal} onClick={onOpenTableSettings}>
                    Table Settings
                </ToolbarButton>
                <button
                    type="button"
                    className="apk-icon-button is-active"
                    onClick={onDensityToggle}
                    aria-label={density === 'compact' ? 'Use comfortable density' : 'Use compact density'}
                    title={density === 'compact' ? 'Comfortable density' : 'Compact density'}
                >
                    <Table2 size={17} aria-hidden="true" />
                </button>
                <button
                    type="button"
                    className="apk-icon-button"
                    onClick={onOpenTableSettings}
                    aria-label="Column settings"
                    title="Column settings"
                >
                    <Columns3 size={17} aria-hidden="true" />
                </button>
                <button
                    type="button"
                    className="apk-icon-button"
                    onClick={onOpenHelp}
                    aria-label="Help and tips"
                    title="Help and tips"
                >
                    <HelpCircle size={17} aria-hidden="true" />
                </button>
            </div>
        </section>
    );
}

function TableSettingsPanel({
    open,
    visibleColumns,
    density,
    onToggleColumn,
    onDensityChange,
    onReset,
    onClose,
}) {
    if (!open) {
        return null;
    }

    return (
        <section className="apk-table-settings-panel" aria-label="Table settings">
            <div className="apk-settings-header">
                <div>
                    <h2>Table Settings</h2>
                    <p>Adjust columns and row density for this view.</p>
                </div>
                <button type="button" className="apk-icon-button" onClick={onClose} aria-label="Close table settings">
                    <X size={16} aria-hidden="true" />
                </button>
            </div>

            <div className="apk-settings-group">
                <h3>Column visibility</h3>
                <div className="apk-column-list">
                    {columnOptions.map((column) => (
                        <label key={column.key}>
                            <input
                                type="checkbox"
                                checked={visibleColumns.has(column.key)}
                                onChange={() => onToggleColumn(column.key)}
                            />
                            <span>{column.label}</span>
                        </label>
                    ))}
                </div>
            </div>

            <div className="apk-settings-group">
                <h3>Density</h3>
                <div className="apk-density-options" role="group" aria-label="Table density">
                    <button
                        type="button"
                        className={density === 'comfortable' ? 'is-active' : ''}
                        onClick={() => onDensityChange('comfortable')}
                    >
                        Comfortable
                    </button>
                    <button
                        type="button"
                        className={density === 'compact' ? 'is-active' : ''}
                        onClick={() => onDensityChange('compact')}
                    >
                        Compact
                    </button>
                </div>
            </div>

            <div className="apk-settings-actions">
                <ToolbarButton icon={RotateCcw} onClick={onReset}>Reset table layout</ToolbarButton>
                <ToolbarButton primary onClick={onClose}>Done</ToolbarButton>
            </div>
        </section>
    );
}

function HelpTipsDrawer({ open, routes, onClose }) {
    if (!open) {
        return null;
    }

    return (
        <div className="apk-drawer-layer" role="presentation">
            <button type="button" className="apk-drawer-backdrop" onClick={onClose} aria-label="Close help and tips" />
            <aside className="apk-help-drawer" aria-label="Help and tips">
                <div className="apk-settings-header">
                    <div>
                        <h2>Help & Tips</h2>
                        <p>Package changes apply to future subscriptions unless an existing gym is edited.</p>
                    </div>
                    <button type="button" className="apk-icon-button" onClick={onClose} aria-label="Close help and tips">
                        <X size={16} aria-hidden="true" />
                    </button>
                </div>

                <section className="apk-help-section">
                    <h3>About Gym Packages</h3>
                    <p>Subscription packages define what limits and billing options are available to gym customers.</p>
                </section>

                <section className="apk-help-section">
                    <h3>Quick Tips</h3>
                    <div className="apk-tip tone-blue">
                        <GripVertical size={16} aria-hidden="true" />
                        <p>Drag rows to keep the sign-up order aligned with your sales motion.</p>
                    </div>
                    <div className="apk-tip tone-green">
                        <CheckCircle2 size={16} aria-hidden="true" />
                        <p>Active packages can stay public while drafts remain private.</p>
                    </div>
                    <div className="apk-tip tone-purple">
                        <FileText size={16} aria-hidden="true" />
                        <p>Use Pricing Rules for currency, taxes, and discount policy changes.</p>
                    </div>
                </section>

                <a className="apk-button" href={routes?.pricingRules || '/admin/addons'}>
                    <Settings2 size={16} aria-hidden="true" />
                    <span>View Pricing Rules</span>
                </a>
            </aside>
        </div>
    );
}

function Badge({ value, type }) {
    const Icon = type === 'private' ? Lock : type === 'public' ? Eye : null;

    return (
        <span className={`apk-badge is-${type || 'neutral'}`}>
            {Icon ? <Icon size={12} aria-hidden="true" /> : null}
            {value}
        </span>
    );
}

function CodePill({ value }) {
    return <span className={`apk-code-pill tone-${value || 'standard'}`}>{value}</span>;
}

function PackageLimits({ limits }) {
    const icons = [Users, Mail, Building2];

    return (
        <div className="apk-limit-list">
            {asArray(limits).map((limit, index) => {
                const Icon = icons[index] || Info;

                return (
                    <div className="apk-limit-row" key={limit.label}>
                        <span>
                            <Icon size={12} aria-hidden="true" />
                            {limit.label}
                        </span>
                        <strong>{limit.value}</strong>
                    </div>
                );
            })}
        </div>
    );
}

function RowActionMenu({ pkg, open, anchorRef, busy, onStatusChange, onArchive, onClose }) {
    const menuRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!open) {
            setPosition(null);
            return undefined;
        }

        const place = () => {
            const trigger = anchorRef.current;
            const menu = menuRef.current;

            if (!trigger || !menu) {
                return;
            }

            const rect = trigger.getBoundingClientRect();
            const width = menu.offsetWidth;
            const height = menu.offsetHeight;
            const gap = 8;
            const margin = 12;
            const roomBelow = window.innerHeight - rect.bottom - gap - margin;
            const flipUp = roomBelow < height && rect.top - gap - margin > height;
            const maxLeft = Math.max(margin, window.innerWidth - width - margin);

            setPosition({
                left: Math.min(Math.max(margin, rect.right - width), maxLeft),
                top: flipUp ? rect.top - gap - height : rect.bottom + gap,
            });
        };

        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);

        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
        };
    }, [open, anchorRef]);

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const handlePointerDown = (event) => {
            if (menuRef.current?.contains(event.target) || anchorRef.current?.contains(event.target)) {
                return;
            }

            onClose();
        };
        const handleKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('mousedown', handlePointerDown);
        document.addEventListener('keydown', handleKeyDown);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            document.removeEventListener('keydown', handleKeyDown);
        };
    }, [open, anchorRef, onClose]);

    if (!open || typeof document === 'undefined') {
        return null;
    }

    const isDraft = pkg.status?.label === 'Draft';
    const statusLabel = isDraft ? 'Publish package' : 'Make draft';
    const toggleStatus = () => {
        onStatusChange([pkg.id], { is_active: isDraft });
        onClose();
    };
    const archivePackage = () => {
        onArchive([pkg.id], pkg.name);
        onClose();
    };

    return createPortal(
        <div className="admin-packages-react apk-menu-layer">
            <div
                ref={menuRef}
                className="apk-row-menu"
                role="menu"
                aria-label={`${pkg.name} actions`}
                style={{
                    left: `${position?.left ?? 0}px`,
                    top: `${position?.top ?? 0}px`,
                    visibility: position ? 'visible' : 'hidden',
                }}
            >
                <a role="menuitem" href={pkg.actions?.edit || '#'} onClick={onClose}>
                    Edit package
                </a>
                <button type="button" role="menuitem" onClick={toggleStatus} disabled={busy}>
                    {statusLabel}
                </button>
                <button type="button" role="menuitem" className="is-danger" onClick={archivePackage} disabled={busy}>
                    Archive package
                </button>
            </div>
        </div>,
        document.body,
    );
}

function RowActions({ pkg, isMenuOpen, busy, onToggleMenu, onCloseMenu, onStatusChange, onArchive }) {
    const moreButtonRef = useRef(null);

    return (
        <div className="apk-row-actions">
            <a className="is-edit" href={pkg.actions?.edit || '#'} aria-label={`Edit ${pkg.name}`} title="Edit package">
                <Edit3 size={15} aria-hidden="true" />
            </a>
            <button
                type="button"
                aria-label={`Archive ${pkg.name}`}
                title="Archive package"
                disabled={busy}
                onClick={() => onArchive([pkg.id], pkg.name)}
            >
                <Archive size={15} aria-hidden="true" />
            </button>
            <button
                ref={moreButtonRef}
                type="button"
                aria-label={`More actions for ${pkg.name}`}
                title="More actions"
                aria-haspopup="menu"
                aria-expanded={isMenuOpen}
                onClick={onToggleMenu}
            >
                <MoreHorizontal size={15} aria-hidden="true" />
            </button>
            <RowActionMenu
                pkg={pkg}
                open={isMenuOpen}
                anchorRef={moreButtonRef}
                busy={busy}
                onStatusChange={onStatusChange}
                onArchive={onArchive}
                onClose={onCloseMenu}
            />
        </div>
    );
}

function SortHeader({ label, sortKey, sortConfig, onSort }) {
    const isActive = sortConfig.key === sortKey;

    return (
        <button
            type="button"
            className={`apk-sort-button ${isActive ? `is-active is-${sortConfig.direction}` : ''}`}
            onClick={() => onSort(sortKey)}
            aria-label={`Sort by ${label}`}
        >
            <span>{label}</span>
            <ChevronsUpDown size={13} aria-hidden="true" />
        </button>
    );
}

function SelectedPackagesBar({ count, busy, onClear, onStatusChange, onArchive }) {
    if (count < 1) {
        return null;
    }

    return (
        <div className="apk-selected-bar" role="status">
            <strong>{formatSelectionLabel(count)}</strong>
            <div>
                <button type="button" disabled={busy} onClick={() => onStatusChange(undefined, { is_active: true })}>Activate</button>
                <button type="button" disabled={busy} onClick={() => onStatusChange(undefined, { is_public: false })}>Set Private</button>
                <button type="button" disabled={busy} onClick={() => onArchive()}>Archive</button>
                <button type="button" onClick={onClear}>Clear</button>
            </div>
        </div>
    );
}

function PackagesTable({
    packages,
    pagination,
    selectedIds,
    visibleColumns,
    sortConfig,
    hasActiveFilters,
    createUrl,
    openMenuId,
    onSort,
    onToggleRow,
    onToggleAll,
    onClearSelection,
    onResetView,
    onOpenRowMenu,
    onCloseRowMenu,
    busy,
    onStatusChange,
    onArchive,
}) {
    const rows = asArray(packages);
    const rowIds = rows.map((pkg) => String(pkg.id));
    const allRowsSelected = rowIds.length > 0 && rowIds.every((id) => selectedIds.has(id));
    const shownColumnCount = columnOptions.filter((column) => visibleColumns.has(column.key)).length;
    const emptyColSpan = shownColumnCount + 3;
    const showColumn = (key) => visibleColumns.has(key);

    return (
        <section className="apk-table-panel">
            <div className="apk-table-topline">
                <span>{rows.length} packages in this view</span>
            </div>
            <SelectedPackagesBar
                count={selectedIds.size}
                busy={busy}
                onClear={onClearSelection}
                onStatusChange={onStatusChange}
                onArchive={onArchive}
            />
            <div className="apk-table-scroll">
                <table className="apk-table">
                    <thead>
                        <tr>
                            <th className="apk-check">
                                <SelectionCheckbox
                                    checked={allRowsSelected}
                                    indeterminate={selectedIds.size > 0 && !allRowsSelected}
                                    onChange={() => onToggleAll(rowIds)}
                                    aria-label="Select all packages"
                                />
                            </th>
                            <th className="apk-drag-col" aria-label="Reorder" />
                            {showColumn('order') ? (
                                <th className="apk-order-col"><SortHeader label="Order" sortKey="order" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('code') ? (
                                <th className="apk-code-col"><SortHeader label="Code" sortKey="code" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('package') ? (
                                <th className="apk-package-col"><SortHeader label="Package" sortKey="package" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('price') ? (
                                <th className="apk-price-col"><SortHeader label="Price" sortKey="price" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('billing') ? (
                                <th className="apk-billing-col"><SortHeader label="Billing" sortKey="billing" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('limits') ? <th className="apk-limits-col">Limits</th> : null}
                            {showColumn('status') ? <th className="apk-status-col">Status</th> : null}
                            {showColumn('visibility') ? <th className="apk-visibility-col">Visibility</th> : null}
                            {showColumn('assignedGyms') ? (
                                <th className="apk-assigned-col"><SortHeader label="Assigned Gyms" sortKey="assignedGyms" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            {showColumn('lastUpdated') ? (
                                <th className="apk-updated-col"><SortHeader label="Last Updated" sortKey="lastUpdated" sortConfig={sortConfig} onSort={onSort} /></th>
                            ) : null}
                            <th className="apk-actions-col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.length > 0 ? rows.map((pkg) => {
                            const id = String(pkg.id);
                            const isSelected = selectedIds.has(id);
                            const isPopular = Boolean(pkg.isPopular || pkg.popular || pkg.is_popular);

                            return (
                                <tr className={isSelected ? 'is-selected' : ''} key={id}>
                                    <td className="apk-check">
                                        <SelectionCheckbox
                                            checked={isSelected}
                                            onChange={() => onToggleRow(id)}
                                            aria-label={`Select ${pkg.name}`}
                                        />
                                    </td>
                                    <td className="apk-drag-col">
                                        <GripVertical size={17} aria-hidden="true" />
                                    </td>
                                    {showColumn('order') ? <td className="apk-order-col"><span className="apk-order">{pkg.order}</span></td> : null}
                                    {showColumn('code') ? <td className="apk-code-col"><CodePill value={pkg.code} /></td> : null}
                                    {showColumn('package') ? (
                                        <td className="apk-package-col">
                                            <div className="apk-package-cell">
                                                <div>
                                                    <strong>{pkg.name}</strong>
                                                    {isPopular ? <Badge value="Most Popular" type="popular" /> : null}
                                                </div>
                                                <small>{pkg.description}</small>
                                            </div>
                                        </td>
                                    ) : null}
                                    {showColumn('price') ? (
                                        <td className="apk-price-col">
                                            <div className="apk-price-cell">
                                                <strong>{formatPrice(pkg.price)}</strong>
                                                <small>per {formatPeriod(pkg.price?.period)}</small>
                                                {Array.isArray(pkg.otherPrices) && pkg.otherPrices.length > 0 ? (
                                                    <small className="apk-price-other" data-other-prices>
                                                        {pkg.otherPrices.map((other) => other.label).join(' · ')}
                                                    </small>
                                                ) : null}
                                            </div>
                                        </td>
                                    ) : null}
                                    {showColumn('billing') ? <td className="apk-billing-col">{pkg.billing}</td> : null}
                                    {showColumn('limits') ? <td className="apk-limits-col"><PackageLimits limits={pkg.limits} /></td> : null}
                                    {showColumn('status') ? <td className="apk-status-col"><Badge value={pkg.status?.label} type={pkg.status?.tone} /></td> : null}
                                    {showColumn('visibility') ? <td className="apk-visibility-col"><Badge value={pkg.visibility?.label} type={pkg.visibility?.tone} /></td> : null}
                                    {showColumn('assignedGyms') ? <td className="apk-assigned-col"><strong className="apk-assigned">{pkg.assignedGyms}</strong></td> : null}
                                    {showColumn('lastUpdated') ? (
                                        <td className="apk-updated-col">
                                            <time className="apk-date">
                                                <span>{pkg.updatedAt?.label}</span>
                                                <small>{pkg.updatedAt?.detail}</small>
                                            </time>
                                        </td>
                                    ) : null}
                                    <td className="apk-actions-col">
                                        <RowActions
                                            pkg={pkg}
                                            isMenuOpen={openMenuId === id}
                                            onToggleMenu={() => onOpenRowMenu(openMenuId === id ? null : id)}
                                            onCloseMenu={onCloseRowMenu}
                                            busy={busy}
                                            onStatusChange={onStatusChange}
                                            onArchive={onArchive}
                                        />
                                    </td>
                                </tr>
                            );
                        }) : (
                            <tr>
                                <td colSpan={emptyColSpan}>
                                    <div className="apk-empty">
                                        <strong>No packages found</strong>
                                        <span>Try clearing your filters or create a new package.</span>
                                        <div>
                                            {hasActiveFilters ? (
                                                <button type="button" className="apk-button" onClick={onResetView}>
                                                    <RefreshCw size={15} aria-hidden="true" />
                                                    <span>Clear filters</span>
                                                </button>
                                            ) : null}
                                            <a className="apk-button apk-button-primary" href={createUrl || '/admin/packages/create'}>
                                                <Plus size={15} aria-hidden="true" />
                                                <span>Create package</span>
                                            </a>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <Pagination pagination={pagination} />
        </section>
    );
}

function Pagination({ pagination }) {
    const pages = asArray(pagination?.pages);
    const total = Number(pagination?.total || 0);
    const from = pagination?.from || 0;
    const to = pagination?.to || 0;

    return (
        <div className="apk-pagination">
            <p>Showing {from} to {to} of {total} packages</p>
            <div className="apk-pagination-controls">
                <span>Rows per page</span>
                <select
                    value={pagination?.perPage || 10}
                    onChange={(event) => updateQuery({ per_page: event.target.value, page: 1 })}
                    aria-label="Rows per page"
                >
                    <option value="10">10</option>
                    <option value="20">20</option>
                    <option value="50">50</option>
                </select>
                <nav aria-label="Pagination">
                    <a className={!pagination?.prevUrl ? 'is-disabled' : ''} href={pagination?.prevUrl || '#'} aria-label="Previous page">
                        <ChevronLeft size={16} aria-hidden="true" />
                    </a>
                    {pages.map((page) => (
                        <a className={page.current ? 'is-current' : ''} href={page.url} key={page.page}>{page.page}</a>
                    ))}
                    <a className={!pagination?.nextUrl ? 'is-disabled' : ''} href={pagination?.nextUrl || '#'} aria-label="Next page">
                        <ChevronRight size={16} aria-hidden="true" />
                    </a>
                </nav>
            </div>
        </div>
    );
}

function ToastNotice({ toast, onDismiss }) {
    if (!toast) {
        return null;
    }

    return (
        <div className={`apk-toast is-${toast.tone || 'info'}`} role="status">
            <span>{toast.message}</span>
            <button type="button" onClick={onDismiss} aria-label="Dismiss notification">
                <X size={14} aria-hidden="true" />
            </button>
        </div>
    );
}

function AdminPackagesPage({ payload = {} }) {
    const routes = payload.routes || {};
    const filters = payload.filters || {};
    const packages = useMemo(() => asArray(payload.packages), [payload.packages]);
    const [selectedIds, setSelectedIds] = useState(() => new Set());
    const [sortConfig, setSortConfig] = useState(defaultSortConfig);
    const [density, setDensity] = useState('comfortable');
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [helpOpen, setHelpOpen] = useState(false);
    const [visibleColumns, setVisibleColumns] = useState(() => new Set(defaultVisibleColumns));
    const [openMenuId, setOpenMenuId] = useState(null);
    const [exporting, setExporting] = useState(false);
    const [updatingStatus, setUpdatingStatus] = useState(false);
    const [toast, setToast] = useState(null);
    const hasUrlFilters = Boolean(
        filters.search
        || filters.status
        || filters.visibility
        || filters.billing_interval
        || filters.package_type
        || Number(payload.pagination?.currentPage || 1) > 1
    );
    const hasActiveFilters = hasUrlFilters || !isDefaultSort(sortConfig);

    const sortedPackages = useMemo(() => {
        const accessor = sortAccessors[sortConfig.key];
        if (!accessor) {
            return packages;
        }

        return [...packages].sort((leftPackage, rightPackage) => {
            const result = compareValues(accessor(leftPackage), accessor(rightPackage));
            return sortConfig.direction === 'asc' ? result : result * -1;
        });
    }, [packages, sortConfig]);

    const handleSort = (key) => {
        setSortConfig((current) => ({
            key,
            direction: current.key === key && current.direction === 'asc' ? 'desc' : 'asc',
        }));
        setOpenMenuId(null);
    };

    const handleToggleRow = (id) => {
        setSelectedIds((current) => {
            const next = new Set(current);

            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    };

    const handleToggleAll = (ids) => {
        setSelectedIds((current) => {
            const next = new Set(current);
            const everySelected = ids.length > 0 && ids.every((id) => next.has(id));

            ids.forEach((id) => {
                if (everySelected) {
                    next.delete(id);
                } else {
                    next.add(id);
                }
            });

            return next;
        });
    };

    const handleToggleColumn = (key) => {
        setVisibleColumns((current) => {
            const next = new Set(current);

            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            if (next.size === 0) {
                next.add('package');
            }

            return next;
        });
    };

    const handleResetTable = () => {
        setVisibleColumns(new Set(defaultVisibleColumns));
        setDensity('comfortable');
        setSortConfig(defaultSortConfig);
    };

    const handleResetView = () => {
        setSortConfig(defaultSortConfig);
        setSelectedIds(new Set());
        setOpenMenuId(null);

        if (hasUrlFilters) {
            updateQuery({
                search: '',
                status: '',
                visibility: '',
                billing_interval: '',
                package_type: '',
                sort: '',
                direction: '',
                page: 1,
            });
        }
    };

    // The list is rendered from the server payload, so a status change
    // reloads the page to show the new badges and summary counts.
    const handleStatusChange = async (ids = Array.from(selectedIds), changes = {}) => {
        if (updatingStatus || ids.length < 1) {
            return;
        }

        setUpdatingStatus(true);
        setToast(null);

        try {
            await requestJson(routes.status || '/admin/packages/status', {
                method: 'PATCH',
                data: { ids, ...changes },
            });
            window.location.reload();
        } catch (error) {
            setToast({ tone: 'error', message: error?.message || 'The packages could not be updated. Try again.' });
            setUpdatingStatus(false);
        }
    };

    const handleArchive = (ids = Array.from(selectedIds), name = '') => {
        const question = ids.length === 1
            ? `Archive ${name || '1 package'}? It becomes a private draft, so gyms can no longer choose it. Gyms already on it keep it.`
            : `Archive ${ids.length} packages? They become private drafts, so gyms can no longer choose them. Gyms already on them keep them.`;

        if (ids.length > 0 && window.confirm(question)) {
            handleStatusChange(ids, { is_active: false, is_public: false });
        }
    };

    const handleExport = () => {
        if (exporting) {
            return;
        }

        setExporting(true);
        setToast(null);

        try {
            const params = new URLSearchParams(window.location.search);
            params.set('export', 'csv');

            if (!isDefaultSort(sortConfig)) {
                params.set('sort', sortConfig.key);
                params.set('direction', sortConfig.direction);
            }

            const exportUrl = `${routes.index || '/admin/packages'}?${params.toString() || 'export=csv'}`;
            const link = document.createElement('a');
            link.href = exportUrl;
            link.rel = 'noopener';
            document.body.appendChild(link);
            link.click();
            link.remove();
            setToast({ tone: 'success', message: 'Export started for the current package view.' });
        } catch (error) {
            setToast({ tone: 'error', message: 'Package export could not be started.' });
        } finally {
            window.setTimeout(() => setExporting(false), 700);
        }
    };

    return (
        <div className={`admin-packages-react is-density-${density}`}>
            <header className="apk-page-header">
                <div>
                    <div className="apk-title-row">
                        <h1>{payload.meta?.title || 'Gym Packages'}</h1>
                        <span>{payload.meta?.count ?? packages.length}</span>
                    </div>
                    <p>{payload.meta?.subtitle || 'Create and manage subscription packages available to gyms.'}</p>
                </div>
                <a className="apk-button apk-button-primary" href={routes.create || '/admin/packages/create'}>
                    <Plus size={17} aria-hidden="true" />
                    <span>Create Package</span>
                </a>
            </header>

            <PackageStats stats={payload.stats} />
            <Filters payload={payload} hasActiveFilters={hasActiveFilters} onResetView={handleResetView} />

            <div className="apk-toolbar-wrap">
                <ActionToolbar
                    routes={routes}
                    selectedCount={selectedIds.size}
                    density={density}
                    exporting={exporting}
                    onExport={handleExport}
                    onDensityToggle={() => setDensity((current) => (current === 'compact' ? 'comfortable' : 'compact'))}
                    onOpenTableSettings={() => setSettingsOpen((open) => !open)}
                    onOpenHelp={() => setHelpOpen(true)}
                />
                <TableSettingsPanel
                    open={settingsOpen}
                    visibleColumns={visibleColumns}
                    density={density}
                    onToggleColumn={handleToggleColumn}
                    onDensityChange={setDensity}
                    onReset={handleResetTable}
                    onClose={() => setSettingsOpen(false)}
                />
            </div>

            <main className="apk-main">
                <PackagesTable
                    packages={sortedPackages}
                    pagination={payload.pagination}
                    selectedIds={selectedIds}
                    visibleColumns={visibleColumns}
                    sortConfig={sortConfig}
                    hasActiveFilters={hasActiveFilters}
                    createUrl={routes.create}
                    openMenuId={openMenuId}
                    onSort={handleSort}
                    onToggleRow={handleToggleRow}
                    onToggleAll={handleToggleAll}
                    onClearSelection={() => setSelectedIds(new Set())}
                    onResetView={handleResetView}
                    onOpenRowMenu={setOpenMenuId}
                    onCloseRowMenu={() => setOpenMenuId(null)}
                    busy={updatingStatus}
                    onStatusChange={handleStatusChange}
                    onArchive={handleArchive}
                />
            </main>

            <HelpTipsDrawer open={helpOpen} routes={routes} onClose={() => setHelpOpen(false)} />
            <ToastNotice toast={toast} onDismiss={() => setToast(null)} />
        </div>
    );
}

export const mountAdminPackages = (mountNode = document.getElementById('admin-packages-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<AdminPackagesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminPackages());
} else {
    mountAdminPackages();
}
