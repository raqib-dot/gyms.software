import React from 'react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    Cell,
    Pie,
    PieChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { STATUS_COLORS, formatMoney } from '../shared.js';

const PLAN_BAR_COLORS = ['var(--pbx-blue)', 'var(--pbx-purple)', 'var(--pbx-green)', 'var(--pbx-amber)', 'var(--pbx-gray)'];

const shortDate = (value) => {
    const date = new Date(`${value}T00:00:00`);
    return Number.isNaN(date.getTime())
        ? value
        : date.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });
};

function RevenueTooltip({ active, payload, label, currency }) {
    if (!active || !payload?.length) {
        return null;
    }
    return (
        <div className="pbx-chart-tooltip" role="status">
            <p className="pbx-chart-tooltip-date">{shortDate(label)}</p>
            <p className="pbx-chart-tooltip-value">{formatMoney(payload[0].value, currency)}</p>
        </div>
    );
}

export default function HealthOverview({ statusBreakdown, revenueSeries, topPlans, rangeDays, currency, mrrByCurrency }) {
    const segments = (statusBreakdown?.segments || []).filter((segment) => segment.count > 0);
    const total = statusBreakdown?.total ?? 0;
    const donutData = segments.length > 0 ? segments : [{ key: 'none', label: 'No subscriptions', count: 1, pct: 0 }];

    const days = revenueSeries?.days || [];
    const visibleDays = days.slice(-rangeDays);
    const visibleTotal = visibleDays.reduce((sum, day) => sum + (day.amountMinor || 0), 0);
    const revenueCurrency = revenueSeries?.currency || currency;
    // Invoices paid in other currencies are excluded from the chart; name them
    // next to the total instead of adding unlike amounts together.
    const otherRevenue = (revenueSeries?.byCurrency || [])
        .filter((bucket) => bucket.currency !== revenueCurrency && bucket.amountMinor > 0);
    const planCurrencies = (mrrByCurrency || []).filter((bucket) => bucket.gyms > 0);

    return (
        <section className="pbx-card pbx-health-card" aria-label="Payment health overview">
            <header className="pbx-card-head">
                <div>
                    <h2 className="pbx-card-title">Payment Health Overview</h2>
                    <p className="pbx-card-sub">Subscription and payment status right now.</p>
                </div>
            </header>

            <div className="pbx-health-grid">
                <div className="pbx-donut-block">
                    <div className="pbx-donut-wrap">
                        <ResponsiveContainer width="100%" height={190}>
                            <PieChart>
                                <Pie
                                    data={donutData}
                                    dataKey="count"
                                    nameKey="label"
                                    innerRadius="72%"
                                    outerRadius="100%"
                                    paddingAngle={segments.length > 1 ? 2 : 0}
                                    stroke="none"
                                    isAnimationActive={false}
                                >
                                    {donutData.map((segment) => (
                                        <Cell
                                            key={segment.key}
                                            fill={STATUS_COLORS[segment.key] || 'var(--pbx-status-canceled)'}
                                        />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <div className="pbx-donut-center">
                            <span className="pbx-donut-total">{total}</span>
                            <span className="pbx-donut-caption">Total Subscriptions</span>
                        </div>
                    </div>
                    <ul className="pbx-donut-legend">
                        {(statusBreakdown?.segments || []).map((segment) => (
                            <li key={segment.key}>
                                <span
                                    className="pbx-legend-dot"
                                    style={{ background: STATUS_COLORS[segment.key] || 'var(--pbx-status-canceled)' }}
                                    aria-hidden="true"
                                />
                                <span className="pbx-legend-label">{segment.label}</span>
                                <span className="pbx-legend-value">{segment.count} ({segment.pct}%)</span>
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="pbx-revenue-block">
                    <div className="pbx-revenue-head">
                        <div>
                            <h3 className="pbx-block-title">Revenue Collected</h3>
                            <p className="pbx-block-sub">Paid Stripe invoices, last {rangeDays} days</p>
                        </div>
                        <div className="pbx-revenue-total-wrap">
                            <p className="pbx-revenue-total">{formatMoney(visibleTotal, revenueCurrency)}</p>
                            {otherRevenue.length > 0 ? (
                                <p className="pbx-block-sub">
                                    plus {otherRevenue.map((bucket) => `${formatMoney(bucket.amountMinor, bucket.currency)} in ${bucket.currency}`).join(', ')} (30 days)
                                </p>
                            ) : null}
                        </div>
                    </div>
                    {visibleDays.length > 0 ? (
                        <ResponsiveContainer width="100%" height={170}>
                            <AreaChart data={visibleDays} margin={{ top: 6, right: 4, bottom: 0, left: 4 }}>
                                <defs>
                                    <linearGradient id="pbx-revenue-fill" x1="0" y1="0" x2="0" y2="1">
                                        <stop offset="0%" stopColor="var(--pbx-blue)" stopOpacity={0.22} />
                                        <stop offset="100%" stopColor="var(--pbx-blue)" stopOpacity={0.02} />
                                    </linearGradient>
                                </defs>
                                <CartesianGrid strokeDasharray="3 3" stroke="var(--pbx-grid)" vertical={false} />
                                <XAxis
                                    dataKey="date"
                                    tickFormatter={shortDate}
                                    tick={{ fill: 'var(--pbx-text-muted)', fontSize: 11 }}
                                    tickLine={false}
                                    axisLine={false}
                                    minTickGap={32}
                                />
                                <YAxis
                                    tickFormatter={(value) => formatMoney(value, revenueCurrency).replace(/\.00$/, '')}
                                    tick={{ fill: 'var(--pbx-text-muted)', fontSize: 11 }}
                                    tickLine={false}
                                    axisLine={false}
                                    width={58}
                                />
                                <Tooltip
                                    content={<RevenueTooltip currency={revenueCurrency} />}
                                    cursor={{ stroke: 'var(--pbx-text-muted)', strokeDasharray: '3 3' }}
                                />
                                <Area
                                    type="monotone"
                                    dataKey="amountMinor"
                                    stroke="var(--pbx-blue)"
                                    strokeWidth={2}
                                    fill="url(#pbx-revenue-fill)"
                                    isAnimationActive={false}
                                />
                            </AreaChart>
                        </ResponsiveContainer>
                    ) : (
                        <div className="pbx-empty-block">
                            No paid Stripe invoices found for this period.
                        </div>
                    )}
                </div>

                <div className="pbx-plans-block">
                    <h3 className="pbx-block-title">Top Plans by Revenue</h3>
                    <p className="pbx-block-sub">
                        {planCurrencies.length > 1
                            ? `Estimated monthly revenue per plan, gyms billed in ${currency}`
                            : 'Estimated monthly revenue per plan'}
                    </p>
                    {(topPlans || []).length > 0 ? (
                        <ul className="pbx-plan-list">
                            {topPlans.map((plan, index) => (
                                <li key={plan.name}>
                                    <div className="pbx-plan-row">
                                        <span className="pbx-plan-name">{plan.name}</span>
                                        <span className="pbx-plan-amount">{formatMoney(plan.monthlyMinor, plan.currency || currency)}</span>
                                        <span className="pbx-plan-share">{plan.sharePct}%</span>
                                    </div>
                                    <div className="pbx-plan-bar-track">
                                        <span
                                            className="pbx-plan-bar"
                                            style={{
                                                width: `${Math.max(2, plan.sharePct)}%`,
                                                background: PLAN_BAR_COLORS[index % PLAN_BAR_COLORS.length],
                                            }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <div className="pbx-empty-block">No active paid plans yet.</div>
                    )}
                </div>
            </div>
        </section>
    );
}
