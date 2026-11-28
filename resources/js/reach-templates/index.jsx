import React, { useCallback } from 'react';
import { createRoot } from 'react-dom/client';
import { LayoutTemplate, Plus, RefreshCw } from 'lucide-react';

import CategoryTabs from './components/CategoryTabs';
import FilterBar from './components/FilterBar';
import MetricGrid from './components/MetricGrid';
import PaginationFooter from './components/PaginationFooter';
import TemplatesTable from './components/TemplatesTable';
import { countActiveFilters, useTemplates } from './hooks/useTemplates';
import { postForm } from './services/templatesApi';
import '../../css/reach-templates.css';

const readPayload = () => {
    const node = document.getElementById('reach-templates-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the templates payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes, csrf, canManage, total }) {
    return (
        <header className="tpl-page-head">
            <div>
                <h1>
                    {meta?.title ?? 'Email Templates'}
                    <span className="tpl-count-pill">{total} {total === 1 ? 'Template' : 'Templates'}</span>
                </h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="tpl-page-actions">
                {canManage && (
                    <button
                        type="button"
                        className="tpl-button"
                        title="Put the starter templates back to their original design"
                        onClick={() => postForm(routes.update_starters, csrf)}
                    >
                        <RefreshCw size={14} aria-hidden="true" />
                        Update Defaults
                    </button>
                )}
                <a className="tpl-button tpl-button-primary" href={routes.create}>
                    <Plus size={15} aria-hidden="true" />
                    New Template
                </a>
            </div>
        </header>
    );
}

function EmptyState({ filtered, canManage, routes, csrf, onClear }) {
    return (
        <div className="tpl-empty">
            <LayoutTemplate size={30} aria-hidden="true" />
            {filtered ? (
                <>
                    <p className="tpl-empty-title">No template matches those filters.</p>
                    <button type="button" className="tpl-button" onClick={onClear}>Clear filters</button>
                </>
            ) : (
                <>
                    <p className="tpl-empty-title">You have no templates yet.</p>
                    <p className="tpl-empty-sub">
                        A template is an email design you save once and reuse in campaigns and automations.
                    </p>
                    <div className="tpl-empty-actions">
                        <a className="tpl-button tpl-button-primary" href={routes.create}>
                            <Plus size={15} aria-hidden="true" />
                            Create your first template
                        </a>
                        {canManage && (
                            <button
                                type="button"
                                className="tpl-button"
                                onClick={() => postForm(routes.install_starters, csrf)}
                            >
                                Install the starter set
                            </button>
                        )}
                    </div>
                </>
            )}
        </div>
    );
}

function TemplatesPage({ payload }) {
    const templates = useTemplates(payload);

    const board = templates.board ?? {};
    const routes = payload.routes ?? {};
    const options = board.options ?? {};
    const permissions = payload.permissions ?? {};
    const meta = payload.meta ?? {};
    const csrf = payload.csrf;

    const rows = board.templates ?? [];
    const activeFilters = countActiveFilters(templates.filters);
    const canManage = Boolean(permissions.manage);

    const duplicate = useCallback((template) => {
        void templates.runAction(template.uuid, template.urls.duplicate).catch(() => {});
    }, [templates]);

    const remove = useCallback((template) => {
        const confirmed = window.confirm(`Delete “${template.name}”? This cannot be undone.`);

        if (!confirmed) {
            return;
        }

        void templates.runAction(template.uuid, template.urls.delete, { method: 'DELETE' }).catch(() => {});
    }, [templates]);

    return (
        <div className="reach-templates-react" data-loading={templates.isLoading ? 'true' : 'false'}>
            <PageHeader
                meta={meta}
                routes={routes}
                csrf={csrf}
                canManage={canManage}
                total={board.total ?? 0}
            />

            <MetricGrid metrics={templates.metrics} />

            <section className="tpl-panel">
                <FilterBar
                    filters={templates.filters}
                    options={options}
                    activeFilters={activeFilters}
                    onChange={templates.updateFilters}
                    onClear={templates.clearFilters}
                />

                <CategoryTabs
                    tabs={board.tabs ?? []}
                    active={templates.filters.category ?? ''}
                    onSelect={(category) => templates.updateFilters({ category })}
                />

                {templates.error && (
                    <div className="tpl-error" role="alert">
                        <p>{templates.error.message}</p>
                        <button type="button" className="tpl-button" onClick={templates.retry}>Try again</button>
                    </div>
                )}

                {rows.length === 0 ? (
                    <EmptyState
                        filtered={activeFilters > 0}
                        canManage={canManage}
                        routes={routes}
                        csrf={csrf}
                        onClear={templates.clearFilters}
                    />
                ) : (
                    <>
                        <TemplatesTable
                            templates={rows}
                            canManage={canManage}
                            busyId={templates.busyId}
                            onDuplicate={duplicate}
                            onDelete={remove}
                        />
                        <PaginationFooter
                            pagination={board.pagination ?? {}}
                            perPageOptions={options.per_page ?? [10, 25, 50, 100]}
                            onPage={(page) => templates.updateFilters({ page })}
                            onPerPage={(perPage) => templates.updateFilters({ per_page: perPage })}
                        />
                    </>
                )}
            </section>
        </div>
    );
}

export const mountReachTemplates = (mountNode = document.getElementById('reach-templates-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<TemplatesPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountReachTemplates());
} else {
    mountReachTemplates();
}
