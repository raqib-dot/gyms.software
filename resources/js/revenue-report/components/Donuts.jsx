import React from 'react';
import { ArrowRight } from 'lucide-react';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { formatMoney, formatMoneyCompact } from '../../reports-overview/helpers';

function DonutTip({ active, payload, symbol }) {
    if (!active || !payload?.length) {
        return null;
    }
    const item = payload[0];

    return (
        <div className="ro-chart-tip">
            <p className="ro-chart-tip-label">{item.name}</p>
            <p className="ro-chart-tip-value">{formatMoney(symbol, item.value)}</p>
        </div>
    );
}

function DonutCard({ title, breakdown, symbol, palette, link }) {
    return (
        <section className="ro-card rr-donut-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">{title}</h2>
            </div>
            {breakdown.items.length === 0 ? (
                <p className="ro-empty">No revenue in this period.</p>
            ) : (
                <>
                    <div className="rr-donut">
                        <ResponsiveContainer width="100%" height="100%">
                            <PieChart>
                                <Tooltip content={<DonutTip symbol={symbol} />} />
                                <Pie
                                    data={breakdown.items}
                                    dataKey="amount"
                                    nameKey="label"
                                    innerRadius="68%"
                                    outerRadius="100%"
                                    paddingAngle={2}
                                    strokeWidth={0}
                                >
                                    {breakdown.items.map((item, index) => (
                                        <Cell key={item.key} fill={palette.donut[index % palette.donut.length]} />
                                    ))}
                                </Pie>
                            </PieChart>
                        </ResponsiveContainer>
                        <span className="rr-donut-center">
                            <strong>{formatMoneyCompact(symbol, breakdown.total)}</strong>
                            <span>Total</span>
                        </span>
                    </div>
                    <div className="rr-donut-legend">
                        {breakdown.items.map((item, index) => (
                            <span key={item.key} className="rr-donut-row">
                                <span
                                    className="rr-donut-dot"
                                    style={{ background: palette.donut[index % palette.donut.length] }}
                                    aria-hidden="true"
                                />
                                <span className="rr-donut-name">{item.label}</span>
                                <span className="rr-donut-amount">
                                    {formatMoney(symbol, item.amount)}
                                    <em>({item.pct}%)</em>
                                </span>
                            </span>
                        ))}
                    </div>
                </>
            )}
            {link && (
                <a className="ro-card-link" href={link.href}>
                    {link.label}
                    <ArrowRight size={13} />
                </a>
            )}
        </section>
    );
}

/** The three breakdown donuts: payment method, category, sales source. */
export default function Donuts({ method, category, source, symbol, palette, paymentsUrl }) {
    return (
        <div className="rr-donuts">
            <DonutCard
                title="Revenue by Payment Method"
                breakdown={method}
                symbol={symbol}
                palette={palette}
                link={{ href: paymentsUrl, label: 'View payments' }}
            />
            <DonutCard title="Revenue by Category" breakdown={category} symbol={symbol} palette={palette} />
            <DonutCard title="Revenue by Source" breakdown={source} symbol={symbol} palette={palette} />
        </div>
    );
}
