import React from 'react';
import { AlertCircle, ArrowRight, CheckCircle2, PackageCheck, ReceiptText } from 'lucide-react';
import { EmptyState, Panel, WidgetError } from './Panel';
import { buildBillingSnapshotModel } from './billingSnapshotModel';
import { formatCurrency, formatNumber } from './formatters';

const colors = ['#1677ff', '#13b981', '#7c3aed', '#f59e0b', '#ef4444', '#64748b', '#14b8a6'];

function formatPercent(value) {
    return `${formatNumber(value)}%`;
}

function BillingSnapshotSkeleton() {
    return (
        <div className="ad-billing-loading" aria-hidden="true">
            <span className="ad-skeleton ad-billing-skeleton-head" />
            <span className="ad-skeleton ad-billing-skeleton-strip" />
            <div className="ad-billing-loading-tiles">
                <span className="ad-skeleton" />
                <span className="ad-skeleton" />
                <span className="ad-skeleton" />
            </div>
            <span className="ad-skeleton ad-billing-skeleton-bar" />
            <span className="ad-skeleton ad-billing-skeleton-row" />
            <span className="ad-skeleton ad-billing-skeleton-row" />
        </div>
    );
}

function BillingMetricTile({ href, tone, icon: Icon, title, value, meta }) {
    const content = (
        <>
            <span><Icon size={17} aria-hidden="true" /></span>
            <div>
                <p>{title}</p>
                <strong>{value}</strong>
                <small>{meta}</small>
            </div>
        </>
    );

    if (href) {
        return (
            <a className={`ad-billing-tile tone-${tone}`} href={href} aria-label={`${title}: ${value}, ${meta}`}>
                {content}
            </a>
        );
    }

    return <div className={`ad-billing-tile tone-${tone}`}>{content}</div>;
}

function BillingRevenueStrip({ model }) {
    return (
        <div className="ad-billing-revenue-strip">
            <div className="ad-billing-revenue-main">
                <span>Collected this period</span>
                <strong>{formatCurrency(model.collectedAmount, 'GBP')}</strong>
                <p>{model.hasPayments ? model.paymentMeta : 'No platform payments yet'}</p>
            </div>
            <div className="ad-billing-revenue-facts" aria-label="Billing payment summary">
                <span><strong>{formatNumber(model.outstandingCount)}</strong> open invoices</span>
                <span><strong>{formatNumber(model.failedCount)}</strong> failed transactions</span>
            </div>
        </div>
    );
}

function PlanDistributionBar({ groups, totalGyms }) {
    return (
        <div className="ad-package-distribution">
            <div className="ad-package-head">
                <div>
                    <p>Package distribution</p>
                    <small>Billing package assignment across active gyms</small>
                </div>
                <strong>{formatNumber(totalGyms)} {totalGyms === 1 ? 'total gym' : 'total gyms'}</strong>
            </div>
            {groups.length > 0 && totalGyms > 0 ? (
                <>
                    <div className="ad-package-bar" aria-label="Package distribution segmented bar">
                        {groups.map((group, index) => (
                            <span
                                key={group.name}
                                style={{
                                    backgroundColor: colors[index % colors.length],
                                    flexGrow: Math.max(group.count, 0),
                                }}
                                title={`${group.name}: ${formatNumber(group.count)} gyms, ${formatPercent(group.percentage)}`}
                            />
                        ))}
                    </div>
                    <div className="ad-package-legend">
                        {groups.map((group, index) => (
                            <div className="ad-package-row" key={group.name}>
                                <span>
                                    <i style={{ backgroundColor: colors[index % colors.length] }} />
                                    {group.name}
                                </span>
                                <strong>{formatNumber(group.count)} {group.count === 1 ? 'gym' : 'gyms'}</strong>
                                <em>{formatPercent(group.percentage)}</em>
                            </div>
                        ))}
                    </div>
                </>
            ) : (
                <EmptyState>No package assignments found for this date range.</EmptyState>
            )}
        </div>
    );
}

function BillingInsightCallout({ count }) {
    if (count <= 0) {
        return null;
    }

    return (
        <a className="ad-billing-insight" href="/super-admin/gyms?plan=unassigned">
            <span><PackageCheck size={18} aria-hidden="true" /></span>
            <div>
                <strong>{formatNumber(count)} {count === 1 ? 'gym needs' : 'gyms need'} a package</strong>
                <p>Assign a package so billing, limits, and subscription reporting stay accurate.</p>
            </div>
            <em>Assign package <ArrowRight size={15} aria-hidden="true" /></em>
        </a>
    );
}

export default function BillingSnapshotPanel({ data, loading, error = null, onRetry }) {
    const model = buildBillingSnapshotModel(data);

    return (
        <Panel className="ad-billing-panel">
            <div className="ad-billing-header">
                <div>
                    <h2>Billing Snapshot</h2>
                    <p>Revenue, invoices, payment health, and package assignment.</p>
                </div>
                <div className="ad-billing-header-actions">
                    <span>Selected range</span>
                    <a href={data?.route ?? '/super-admin/billing'}>
                        View billing reports
                        <ArrowRight size={15} aria-hidden="true" />
                    </a>
                </div>
            </div>

            {error ? (
                <WidgetError onRetry={onRetry}>Billing data could not be loaded.</WidgetError>
            ) : loading && !data ? (
                <BillingSnapshotSkeleton />
            ) : !model.hasBilling ? (
                <EmptyState>No billing activity found for this date range.</EmptyState>
            ) : (
                <>
                    <BillingRevenueStrip model={model} />
                    <div className="ad-billing-tile-grid">
                        <BillingMetricTile
                            tone="orange"
                            icon={ReceiptText}
                            title="Outstanding invoices"
                            value={formatCurrency(model.outstandingAmount, model.outstandingCurrency ?? 'GBP')}
                            meta={model.outstandingMeta}
                            href={data?.outstandingInvoices?.route}
                        />
                        <BillingMetricTile
                            tone="green"
                            icon={CheckCircle2}
                            title="Payments collected"
                            value={formatCurrency(model.collectedAmount, 'GBP')}
                            meta={model.paymentMeta}
                            href={data?.successfulPayments?.route}
                        />
                        <BillingMetricTile
                            tone="red"
                            icon={AlertCircle}
                            title="Failed payments"
                            value={formatNumber(model.failedCount)}
                            meta={model.failedMeta}
                            href={data?.failedPayments?.route}
                        />
                    </div>
                    <PlanDistributionBar groups={model.planGroups} totalGyms={model.totalGyms} />
                    <BillingInsightCallout count={model.unassignedCount} />
                </>
            )}
        </Panel>
    );
}
