import React, { useCallback, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { ArrowLeft, ClipboardList, Plus } from 'lucide-react';

import FilterBar from './components/FilterBar';
import MetricGrid from './components/MetricGrid';
import PlanCard from './components/PlanCard';
import PlanDialog from './components/PlanDialog';
import { Breakdown, ChangeFeed, TopPlan } from './components/Insights';
import { countActiveFilters, usePlans } from './hooks/usePlans';
import { toRequestBody } from './services/planForm';
import '../../css/plans.css';

const readPayload = () => {
    const node = document.getElementById('plans-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the plans payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes, canManage, onCreate }) {
    return (
        <header className="pln-page-head">
            <div>
                <h1>{meta?.title ?? 'Membership plans'}</h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="pln-page-actions">
                <a className="pln-button" href={routes.members}>
                    <ArrowLeft size={14} aria-hidden="true" />
                    All members
                </a>
                {canManage && (
                    <button type="button" className="pln-button pln-button-primary" onClick={onCreate}>
                        <Plus size={15} aria-hidden="true" />
                        New plan
                    </button>
                )}
            </div>
        </header>
    );
}

function EmptyState({ filtered, canManage, onClear, onCreate }) {
    return (
        <div className="pln-empty">
            <ClipboardList size={30} aria-hidden="true" />
            {filtered ? (
                <>
                    <p className="pln-empty-title">No plan matches those filters.</p>
                    <button type="button" className="pln-button" onClick={onClear}>Clear filters</button>
                </>
            ) : (
                <>
                    <p className="pln-empty-title">You have no membership plans yet.</p>
                    <p className="pln-empty-sub">A plan sets the price, the billing period and what members get.</p>
                    {canManage && (
                        <button type="button" className="pln-button pln-button-primary" onClick={onCreate}>
                            <Plus size={15} aria-hidden="true" />
                            Create your first plan
                        </button>
                    )}
                </>
            )}
        </div>
    );
}

function PlansPage({ payload }) {
    const plans = usePlans(payload);
    const [dialog, setDialog] = useState(null);

    const board = plans.board ?? {};
    const routes = payload.routes ?? {};
    const canManage = Boolean(payload.permissions?.manage);
    const activeFilters = countActiveFilters(plans.filters);
    const rows = board.plans ?? [];

    const savePlan = useCallback(async (form) => {
        const editing = dialog?.plan;
        const url = editing ? editing.urls.update : routes.store;

        try {
            await plans.runAction('dialog', url, {
                method: editing ? 'PUT' : 'POST',
                body: toRequestBody(form),
            });
            setDialog(null);
        } catch {
            // The hook has already said what went wrong; the dialog stays open
            // so the values can be corrected and sent again.
        }
    }, [dialog, plans, routes.store]);

    // Only the switch goes out. Sending the card's whole form put back any
    // setting changed in another tab since this page loaded.
    const toggle = useCallback((plan) => {
        void plans.runAction(plan.id, plan.urls.active, {
            body: { is_active: !plan.form.is_active },
        }).catch(() => {});
    }, [plans]);

    const duplicate = useCallback((plan) => {
        void plans.runAction(plan.id, plan.urls.duplicate).catch(() => {});
    }, [plans]);

    const move = useCallback((plan, direction) => {
        void plans.runAction(plan.id, plan.urls.reorder, { body: { direction } }).catch(() => {});
    }, [plans]);

    return (
        <div className="plans-react" data-loading={plans.isLoading ? 'true' : 'false'}>
            <PageHeader
                meta={payload.meta}
                routes={routes}
                canManage={canManage}
                onCreate={() => setDialog({ plan: null })}
            />

            <MetricGrid metrics={board.metrics ?? []} />

            <FilterBar
                filters={plans.filters}
                options={board.options ?? {}}
                activeFilters={activeFilters}
                showing={board.showing ?? rows.length}
                total={board.total ?? rows.length}
                onChange={plans.updateFilters}
                onClear={plans.clearFilters}
            />

            {plans.error && (
                <div className="pln-panel pln-error" role="alert">
                    <p>{plans.error.message}</p>
                    <button type="button" className="pln-button" onClick={plans.retry}>Try again</button>
                </div>
            )}

            {rows.length === 0 ? (
                <EmptyState
                    filtered={activeFilters > 0}
                    canManage={canManage}
                    onClear={plans.clearFilters}
                    onCreate={() => setDialog({ plan: null })}
                />
            ) : (
                <div className="pln-grid">
                    {rows.map((plan) => (
                        <PlanCard
                            key={plan.id}
                            plan={plan}
                            canManage={canManage}
                            busy={plans.busyId === plan.id}
                            onEdit={(target) => setDialog({ plan: target })}
                            onDuplicate={duplicate}
                            onToggle={toggle}
                            onMove={move}
                        />
                    ))}
                </div>
            )}

            <div className="pln-insight-row">
                <TopPlan top={board.top ?? null} />
                <ChangeFeed changes={board.changes ?? []} />
                <Breakdown breakdown={board.breakdown} />
            </div>

            {dialog && (
                <PlanDialog
                    plan={dialog.plan}
                    options={payload.formOptions ?? {}}
                    busy={plans.busyId === 'dialog'}
                    onClose={() => setDialog(null)}
                    onSubmit={savePlan}
                />
            )}
        </div>
    );
}

export const mountPlans = (mountNode = document.getElementById('plans-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PlansPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountPlans());
} else {
    mountPlans();
}
