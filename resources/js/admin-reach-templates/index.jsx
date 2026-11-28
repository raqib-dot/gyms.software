import React, { useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Clock,
    ExternalLink,
    Eye,
    LayoutGrid,
    List,
    Mail,
    Megaphone,
    Pencil,
    PenSquare,
    Plus,
    RefreshCw,
    Search,
    ShieldCheck,
    Workflow,
} from 'lucide-react';
import '../../css/admin-reach-templates.css';
import {
    CATEGORY_META,
    TYPE_LABELS,
    categoryLabel,
    relativeTime,
    exactTime,
    splitSubject,
} from './shared.js';

const readPayload = () => {
    try {
        const node = document.getElementById('admin-reach-templates-props');
        return node ? JSON.parse(node.textContent || '{}') : {};
    } catch {
        return {};
    }
};

// POST helper for the Update Defaults action — builds and submits a real form
// so the existing redirect-with-flash controller flow works unchanged.
const postTo = (action) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token) {
        return;
    }
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = action;
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = '_token';
    input.value = token;
    form.appendChild(input);
    document.body.appendChild(form);
    form.submit();
};

function CategoryChip({ category }) {
    const tone = CATEGORY_META[category]?.tone || 'slate';
    return <span className={`etx-chip is-${tone}`}>{categoryLabel(category)}</span>;
}

function TemplateIcon({ category }) {
    const tone = CATEGORY_META[category]?.tone || 'slate';
    const Icon = category === 'announcement' ? Megaphone
        : category === 'verification' ? ShieldCheck
        : category === 'custom' ? PenSquare
        : Mail;
    return (
        <span className={`etx-tpl-icon is-${tone}`}>
            <Icon size={15} aria-hidden="true" />
        </span>
    );
}

function SubjectText({ subject }) {
    if (!subject) {
        return <span className="etx-subject-muted">No subject set</span>;
    }
    return (
        <span className="etx-subject">
            {splitSubject(subject).map((part, index) => part.isToken
                ? <code className="etx-token" key={index}>{part.text}</code>
                : <React.Fragment key={index}>{part.text}</React.Fragment>)}
        </span>
    );
}

function AutomationsCell({ automations }) {
    if (!automations || automations.length === 0) {
        return <span className="etx-subject-muted">—</span>;
    }
    return (
        <span className="etx-chip is-blue" title={automations.join(', ')}>
            {automations.length} {automations.length === 1 ? 'automation' : 'automations'}
        </span>
    );
}

function SortHeader({ label, sortKey, sort, onSort }) {
    const isCurrent = sort.key === sortKey;
    const Icon = !isCurrent ? ArrowUpDown : (sort.dir === 'asc' ? ArrowUp : ArrowDown);
    return (
        <button
            type="button"
            className={`etx-sort${isCurrent ? ' is-active' : ''}`}
            onClick={() => onSort(sortKey)}
            aria-label={`Sort by ${label}`}
        >
            {label}
            <Icon size={12} aria-hidden="true" />
        </button>
    );
}

function RowActions({ template, onPreview }) {
    return (
        <div className="etx-row-actions">
            <button
                type="button"
                className="etx-icon-btn"
                title="Preview email"
                aria-label={`Preview ${template.name}`}
                onClick={(event) => { event.stopPropagation(); onPreview(template.uuid); }}
            >
                <Eye size={15} aria-hidden="true" />
            </button>
            <a
                className="etx-icon-btn"
                title="Edit in the template editor"
                aria-label={`Edit ${template.name}`}
                href={template.routes?.edit}
                onClick={(event) => event.stopPropagation()}
            >
                <Pencil size={15} aria-hidden="true" />
            </a>
        </div>
    );
}

function StatCards({ stats }) {
    const cards = [
        { key: 'total', icon: Mail, tone: 'blue', label: 'Total Templates', value: stats?.total ?? 0, sub: 'Across all categories' },
        { key: 'system', icon: ShieldCheck, tone: 'amber', label: 'System Templates', value: stats?.system ?? 0, sub: 'Synced platform defaults' },
        { key: 'custom', icon: PenSquare, tone: 'purple', label: 'Custom Templates', value: stats?.custom ?? 0, sub: 'Created by admins' },
        { key: 'automations', icon: Workflow, tone: 'sky', label: 'Used in Automations', value: stats?.usedInAutomations ?? 0, sub: 'Wired to an automation' },
        {
            key: 'updated',
            icon: Clock,
            tone: 'blue',
            label: 'Last Updated',
            value: relativeTime(stats?.lastUpdatedAt),
            sub: stats?.lastUpdatedName || '—',
            title: exactTime(stats?.lastUpdatedAt),
        },
    ];

    return (
        <div className="etx-stat-grid">
            {cards.map(({ key, icon: Icon, tone, label, value, sub, title }) => (
                <article className="etx-stat" key={key} title={title || undefined}>
                    <span className={`etx-stat-icon is-${tone}`}>
                        <Icon size={18} aria-hidden="true" />
                    </span>
                    <div className="etx-stat-body">
                        <p className="etx-stat-label">{label}</p>
                        <p className="etx-stat-value">{value}</p>
                        <p className="etx-stat-sub">{sub}</p>
                    </div>
                </article>
            ))}
        </div>
    );
}

function PreviewPanel({ template, tab, onTabChange }) {
    if (!template) {
        return (
            <aside className="etx-panel">
                <div className="etx-panel-note">Select a template to preview it.</div>
            </aside>
        );
    }

    const tone = CATEGORY_META[template.category]?.tone || 'slate';

    return (
        <aside className="etx-panel" aria-label={`${template.name} preview panel`}>
            <header className="etx-panel-head">
                <TemplateIcon category={template.category} />
                <div className="etx-panel-title-wrap">
                    <div className="etx-panel-title-row">
                        <h2 className="etx-panel-title">{template.name}</h2>
                        <span className="etx-status is-active">Active</span>
                    </div>
                    <p className="etx-panel-id">
                        {TYPE_LABELS[template.type] || template.type} Template
                    </p>
                    <span className={`etx-chip is-${tone}`}>{categoryLabel(template.category)}</span>
                </div>
            </header>

            <div className="etx-tabs" role="tablist" aria-label="Template detail tabs">
                {['preview', 'details'].map((key) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={tab === key}
                        className={`etx-tab${tab === key ? ' is-active' : ''}`}
                        onClick={() => onTabChange(key)}
                    >
                        {key === 'preview' ? 'Preview' : 'Details'}
                    </button>
                ))}
                <a className="etx-open-editor" href={template.routes?.edit}>
                    Open in Editor
                    <ExternalLink size={12} aria-hidden="true" />
                </a>
            </div>

            <div className="etx-panel-body">
                {tab === 'preview' ? (
                    <>
                        <div className="etx-preview-subject">
                            <p className="etx-panel-heading">Subject</p>
                            <p className="etx-preview-subject-text"><SubjectText subject={template.subject} /></p>
                        </div>
                        <div className="etx-preview-frame-wrap">
                            <p className="etx-panel-heading">Email Preview <span className="etx-flag">sample data</span></p>
                            <iframe
                                key={template.uuid}
                                className="etx-preview-frame"
                                title={`Preview of ${template.name}`}
                                src={template.routes?.preview}
                            />
                        </div>
                    </>
                ) : (
                    <>
                        <dl className="etx-meta">
                            <div><dt>Type</dt><dd>{TYPE_LABELS[template.type] || template.type}</dd></div>
                            <div><dt>Category</dt><dd>{categoryLabel(template.category)}</dd></div>
                            <div><dt>ID</dt><dd><code>{template.uuid}</code></dd></div>
                            <div><dt>Created</dt><dd>{template.createdAt ? exactTime(template.createdAt) : '—'}</dd></div>
                            <div><dt>Last updated</dt><dd>{template.updatedAt ? exactTime(template.updatedAt) : '—'}</dd></div>
                        </dl>
                        <div>
                            <p className="etx-panel-heading">Used in automations ({(template.automations || []).length})</p>
                            {(template.automations || []).length === 0 ? (
                                <p className="etx-panel-hint">Not linked to any automation.</p>
                            ) : (
                                <div className="etx-chip-row">
                                    {template.automations.map((key) => (
                                        <span className="etx-chip is-blue" key={key}>{key}</span>
                                    ))}
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>
        </aside>
    );
}

const SORT_DEFAULT = { key: 'name', dir: 'asc' };

const compareTemplates = (a, b, sort) => {
    const direction = sort.dir === 'asc' ? 1 : -1;
    const left = a[sort.key] ?? '';
    const right = b[sort.key] ?? '';
    return String(left).localeCompare(String(right)) * direction;
};

function ReachTemplatesPage({ payload }) {
    const templates = useMemo(() => payload.templates || [], [payload.templates]);
    const routes = payload.routes || {};

    const [search, setSearch] = useState('');
    const [category, setCategory] = useState('all');
    const [type, setType] = useState('all');
    const [view, setView] = useState('list');
    const [sort, setSort] = useState(SORT_DEFAULT);
    const [selectedUuid, setSelectedUuid] = useState(templates[0]?.uuid ?? null);
    const [panelTab, setPanelTab] = useState('preview');

    const categories = useMemo(
        () => [...new Set(templates.map((template) => template.category))]
            .sort((a, b) => categoryLabel(a).localeCompare(categoryLabel(b))),
        [templates],
    );

    const filtered = useMemo(() => {
        const needle = search.trim().toLowerCase();
        return templates
            .filter((template) => {
                if (category !== 'all' && template.category !== category) {
                    return false;
                }
                if (type !== 'all' && template.type !== type) {
                    return false;
                }
                if (needle === '') {
                    return true;
                }
                return [template.name, template.subject]
                    .some((field) => (field || '').toLowerCase().includes(needle));
            })
            .sort((a, b) => compareTemplates(a, b, sort));
    }, [templates, search, category, type, sort]);

    const selected = templates.find((template) => template.uuid === selectedUuid) || null;

    const select = (uuid, tab) => {
        setSelectedUuid(uuid);
        setPanelTab(tab);
    };

    const toggleSort = (key) => {
        setSort((current) => (current.key === key
            ? { key, dir: current.dir === 'asc' ? 'desc' : 'asc' }
            : { key, dir: 'asc' }));
    };

    return (
        <div className="admin-reach-templates-react">
            <header className="etx-page-head">
                <div>
                    <h1 className="etx-page-title">Email Templates</h1>
                    <p className="etx-page-sub">
                        Reusable email designs for campaigns and automations sent to gym owners. Preview a template or open it in the editor.
                    </p>
                </div>
                <div className="etx-head-actions">
                    <button
                        type="button"
                        className="etx-btn-secondary"
                        title="Reset synced default templates to their latest styles"
                        onClick={() => postTo(routes.updateStarters)}
                    >
                        <RefreshCw size={14} aria-hidden="true" />
                        Update Defaults
                    </button>
                    <a className="etx-btn-primary" href={routes.create}>
                        <Plus size={14} aria-hidden="true" />
                        New Template
                    </a>
                </div>
            </header>

            <StatCards stats={payload.stats} />

            <div className="etx-toolbar">
                <label className="etx-search">
                    <Search size={14} aria-hidden="true" />
                    <input
                        type="search"
                        value={search}
                        placeholder="Search templates..."
                        onChange={(event) => setSearch(event.target.value)}
                        aria-label="Search templates"
                    />
                </label>

                <select className="etx-select" value={category} onChange={(event) => setCategory(event.target.value)} aria-label="Filter by category">
                    <option value="all">All Categories</option>
                    {categories.map((key) => (
                        <option key={key} value={key}>{categoryLabel(key)}</option>
                    ))}
                </select>

                <select className="etx-select" value={type} onChange={(event) => setType(event.target.value)} aria-label="Filter by type">
                    <option value="all">All Types</option>
                    <option value="system">System</option>
                    <option value="custom">Custom</option>
                </select>

                <div className="etx-view-toggle" role="group" aria-label="List or grid view">
                    <button
                        type="button"
                        className={view === 'list' ? 'is-active' : ''}
                        onClick={() => setView('list')}
                        aria-pressed={view === 'list'}
                        title="List view"
                    >
                        <List size={15} aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        className={view === 'grid' ? 'is-active' : ''}
                        onClick={() => setView('grid')}
                        aria-pressed={view === 'grid'}
                        title="Grid view"
                    >
                        <LayoutGrid size={15} aria-hidden="true" />
                    </button>
                </div>
            </div>

            <div className="etx-layout">
                <section className="etx-main" aria-label="Template list">
                    {view === 'list' ? (
                        <div className="etx-table-wrap">
                            <table className="etx-table">
                                <thead>
                                    <tr>
                                        <th scope="col"><SortHeader label="Template Name" sortKey="name" sort={sort} onSort={toggleSort} /></th>
                                        <th scope="col"><SortHeader label="Subject" sortKey="subject" sort={sort} onSort={toggleSort} /></th>
                                        <th scope="col">Channel</th>
                                        <th scope="col">Automations</th>
                                        <th scope="col"><SortHeader label="Updated" sortKey="updatedAt" sort={sort} onSort={toggleSort} /></th>
                                        <th scope="col"><span className="etx-th-plain">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {filtered.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="etx-empty">No templates match these filters.</td>
                                        </tr>
                                    ) : filtered.map((template) => (
                                        <tr
                                            key={template.uuid}
                                            className={selectedUuid === template.uuid ? 'is-selected' : ''}
                                            onClick={() => select(template.uuid, 'preview')}
                                        >
                                            <td>
                                                <div className="etx-name-cell">
                                                    <TemplateIcon category={template.category} />
                                                    <div>
                                                        <p className="etx-tpl-name">{template.name}</p>
                                                        <CategoryChip category={template.category} />
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="etx-subject-cell"><SubjectText subject={template.subject} /></td>
                                            <td>
                                                <span className="etx-channel">
                                                    <Mail size={12} aria-hidden="true" />
                                                    Email
                                                </span>
                                            </td>
                                            <td><AutomationsCell automations={template.automations} /></td>
                                            <td>
                                                <span className="etx-updated" title={exactTime(template.updatedAt)}>
                                                    {relativeTime(template.updatedAt)}
                                                </span>
                                            </td>
                                            <td><RowActions template={template} onPreview={(uuid) => select(uuid, 'preview')} /></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="etx-grid">
                            {filtered.length === 0 ? (
                                <p className="etx-empty">No templates match these filters.</p>
                            ) : filtered.map((template) => (
                                <article
                                    key={template.uuid}
                                    className={`etx-grid-card${selectedUuid === template.uuid ? ' is-selected' : ''}`}
                                    onClick={() => select(template.uuid, 'preview')}
                                >
                                    <div className="etx-grid-card-head">
                                        <TemplateIcon category={template.category} />
                                        <AutomationsCell automations={template.automations} />
                                    </div>
                                    <p className="etx-tpl-name">{template.name}</p>
                                    <p className="etx-grid-subject"><SubjectText subject={template.subject} /></p>
                                    <div className="etx-grid-card-foot">
                                        <CategoryChip category={template.category} />
                                        <span className="etx-updated" title={exactTime(template.updatedAt)}>
                                            {relativeTime(template.updatedAt)}
                                        </span>
                                        <RowActions template={template} onPreview={(uuid) => select(uuid, 'preview')} />
                                    </div>
                                </article>
                            ))}
                        </div>
                    )}
                    <p className="etx-count">
                        Showing {filtered.length} of {templates.length} templates
                    </p>
                </section>

                <PreviewPanel
                    template={selected}
                    tab={panelTab}
                    onTabChange={setPanelTab}
                />
            </div>
        </div>
    );
}

export const mountAdminReachTemplates = (mountNode = document.getElementById('admin-reach-templates-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }
    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<ReachTemplatesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountAdminReachTemplates());
} else {
    mountAdminReachTemplates();
}
