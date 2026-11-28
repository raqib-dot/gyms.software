import React, { useCallback, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Landmark, Plus, Settings2, Wallet } from 'lucide-react';

import CollectDialog from './components/CollectDialog';
import FilterBar from './components/FilterBar';
import InsightRow from './components/InsightRow';
import MetricGrid from './components/MetricGrid';
import PaginationFooter from './components/PaginationFooter';
import PaymentsTable from './components/PaymentsTable';
import ProviderStrip from './components/ProviderStrip';
import { countActiveFilters, usePayments } from './hooks/usePayments';
import '../../css/payments.css';

const readPayload = () => {
    const node = document.getElementById('payments-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the payments payload.', error);
        return {};
    }
};

function PageHeader({ meta, routes, canCollect, cashOn, onCollect }) {
    return (
        <header className="pay-page-head">
            <div>
                <h1>{meta?.title ?? 'Payments'}</h1>
                <p>{meta?.subtitle}</p>
            </div>
            <div className="pay-page-actions">
                <a className="pay-button" href={routes.gocardless}>
                    <Landmark size={14} aria-hidden="true" />
                    GoCardless
                </a>
                <a className="pay-button" href={routes.stripe_settings}>
                    <Settings2 size={14} aria-hidden="true" />
                    Payment setup
                </a>
                {canCollect && cashOn && (
                    <button type="button" className="pay-button pay-button-primary" onClick={onCollect}>
                        <Plus size={15} aria-hidden="true" />
                        Take a payment
                    </button>
                )}
            </div>
        </header>
    );
}

function EmptyState({ filtered, onClear }) {
    return (
        <div className="pay-empty">
            <Wallet size={30} aria-hidden="true" />
            {filtered ? (
                <>
                    <p className="pay-empty-title">No payment matches those filters.</p>
                    <button type="button" className="pay-button" onClick={onClear}>Clear filters</button>
                </>
            ) : (
                <>
                    <p className="pay-empty-title">No payments yet.</p>
                    <p className="pay-empty-sub">
                        Payments land here as members are billed and as you take money at the desk.
                    </p>
                </>
            )}
        </div>
    );
}

function PaymentsPage({ payload }) {
    const payments = usePayments(payload);
    const [collectOpen, setCollectOpen] = useState(false);

    const board = payments.board ?? {};
    const routes = payload.routes ?? {};
    const options = payload.options ?? {};
    const permissions = payload.permissions ?? {};
    const meta = payload.meta ?? {};

    const rows = board.payments ?? [];
    const activeFilters = countActiveFilters(payments.filters);
    const cashOn = Boolean(payments.methods.find((method) => method.key === 'cash_at_reception')?.enabled);

    const toggleMethod = useCallback((method, enabled) => {
        void payments.runAction(`method:${method}`, routes.methods, { method, enabled }, { reload: false })
            .catch(() => {});
    }, [payments, routes.methods]);

    const retryPayment = useCallback((payment) => {
        void payments.runAction(payment.id, payment.urls.retry).catch(() => {});
    }, [payments]);

    const collect = useCallback(async (form) => {
        try {
            await payments.runAction('collect', routes.collect, form);
            setCollectOpen(false);
        } catch {
            // The hook has already said what went wrong; the dialog stays open
            // so the values can be corrected and sent again.
        }
    }, [payments, routes.collect]);

    return (
        <div className="payments-react" data-loading={payments.isLoading ? 'true' : 'false'}>
            <PageHeader
                meta={meta}
                routes={routes}
                canCollect={Boolean(permissions.collect)}
                cashOn={cashOn}
                onCollect={() => setCollectOpen(true)}
            />

            <MetricGrid metrics={payments.metrics ?? []} />

            <ProviderStrip
                providers={payments.providers}
                methods={payments.methods}
                canManage={Boolean(permissions.manage)}
                busyId={payments.busyId}
                onToggle={toggleMethod}
            />

            <section className="pay-panel pay-ledger">
                <FilterBar
                    filters={payments.filters}
                    options={options}
                    activeFilters={activeFilters}
                    currencySymbol={meta.currency_symbol ?? '£'}
                    onChange={payments.updateFilters}
                    onClear={payments.clearFilters}
                    onView={payments.applyView}
                />

                {payments.error && (
                    <div className="pay-error" role="alert">
                        <p>{payments.error.message}</p>
                        <button type="button" className="pay-button" onClick={payments.retry}>Try again</button>
                    </div>
                )}

                {rows.length === 0 ? (
                    <EmptyState filtered={activeFilters > 0} onClear={payments.clearFilters} />
                ) : (
                    <>
                        <PaymentsTable
                            payments={rows}
                            canRefund={Boolean(permissions.refund)}
                            busyId={payments.busyId}
                            onRetry={retryPayment}
                        />
                        <PaginationFooter
                            pagination={board.pagination ?? {}}
                            totals={board.totals}
                            perPageOptions={options.per_page ?? [10, 25, 50, 100]}
                            onPage={(page) => payments.updateFilters({ page })}
                            onPerPage={(perPage) => payments.updateFilters({ per_page: perPage })}
                        />
                    </>
                )}
            </section>

            <InsightRow
                insights={payments.insights}
                ranges={payments.ranges}
                options={options}
                onRange={payments.updateRange}
            />

            {collectOpen && (
                <CollectDialog
                    routes={routes}
                    currencySymbol={meta.currency_symbol ?? '£'}
                    busy={payments.busyId === 'collect'}
                    onClose={() => setCollectOpen(false)}
                    onSubmit={collect}
                />
            )}
        </div>
    );
}

export const mountPayments = (mountNode = document.getElementById('payments-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<PaymentsPage payload={readPayload()} />);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => mountPayments());
} else {
    mountPayments();
}
