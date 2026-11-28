import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    Area,
    CartesianGrid,
    ComposedChart,
    Line,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { Download, Info, MoreVertical, Users } from 'lucide-react';
import ChartTooltip from './ChartTooltip';
import { formatCompact, formatNumber, formatSignedPct } from '../formatters';

const TABS = [
    { key: 'new', label: 'New users' },
    { key: 'total', label: 'Total users' },
];

const HINT = 'Signups over the trailing 12 months. This chart ignores the date range above so the long-run shape stays visible, but it does follow the gym, role and status filters.';

export default function GrowthChart({ growth, palette, exportHref, usersHref }) {
    const [tab, setTab] = useState('new');
    const [menuOpen, setMenuOpen] = useState(false);
    const menuRef = useRef(null);
    const active = TABS.find((item) => item.key === tab) ?? TABS[0];

    const data = useMemo(() => growth.labels.map((label, index) => ({
        label,
        current: growth.series[tab][index] ?? 0,
        previous: growth.previous[tab][index] ?? 0,
    })), [growth, tab]);

    useEffect(() => {
        if (!menuOpen) {
            return undefined;
        }
        const onDocumentClick = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setMenuOpen(false);
            }
        };
        document.addEventListener('mousedown', onDocumentClick);

        return () => document.removeEventListener('mousedown', onDocumentClick);
    }, [menuOpen]);

    const added = growth.summary.added;
    const summaryTone = added > 0 ? 'up' : added < 0 ? 'down' : 'flat';

    return (
        <section className="aur-card aur-growth" aria-label="User growth">
            <div className="aur-card-head">
                <h2 className="aur-card-title">User growth</h2>

                <div className="aur-growth-head-right">
                    <p className={`aur-growth-summary tone-${summaryTone}`}>
                        {added > 0 ? '+' : ''}{formatNumber(added)} {growth.summary.label}
                        <span className="aur-hint" tabIndex={0} role="note" aria-label={HINT} data-tip={HINT}>
                            <Info size={12} aria-hidden="true" />
                        </span>
                    </p>

                    <div className="aur-menu" ref={menuRef}>
                        <button
                            type="button"
                            className="aur-icon-btn"
                            aria-label="More actions"
                            aria-expanded={menuOpen}
                            onClick={() => setMenuOpen((current) => !current)}
                        >
                            <MoreVertical size={15} aria-hidden="true" />
                        </button>
                        {menuOpen && (
                            <div className="aur-menu-panel" role="menu">
                                <a href={exportHref} role="menuitem" onClick={() => setMenuOpen(false)}>
                                    <Download size={13} aria-hidden="true" />
                                    Export this report
                                </a>
                                <a href={usersHref} role="menuitem">
                                    <Users size={13} aria-hidden="true" />
                                    View all users
                                </a>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            <div className="aur-growth-controls">
                <div className="aur-tabs" role="tablist" aria-label="Growth series">
                    {TABS.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            role="tab"
                            aria-selected={tab === item.key}
                            className={`aur-tab${tab === item.key ? ' is-active' : ''}`}
                            onClick={() => setTab(item.key)}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>

                <ul className="aur-legend">
                    <li>
                        <span className="aur-line-swatch" style={{ background: palette.users }} aria-hidden="true" />
                        {active.label}
                    </li>
                    {growth.compare && (
                        <li>
                            <span className="aur-line-swatch is-dashed" style={{ color: palette.previous }} aria-hidden="true" />
                            Previous 12 months
                        </li>
                    )}
                </ul>
            </div>

            {data.length === 0 ? (
                <p className="aur-empty">No users match these filters, so there is nothing to plot.</p>
            ) : (
                <div className="aur-chart" style={{ height: 250 }}>
                    <ResponsiveContainer width="100%" height="100%" initialDimension={{ width: 720, height: 250 }}>
                        <ComposedChart data={data} margin={{ top: 12, right: 8, bottom: 0, left: -14 }}>
                            <defs>
                                <linearGradient id="aur-growth-fill" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stopColor={palette.users} stopOpacity={0.18} />
                                    <stop offset="100%" stopColor={palette.users} stopOpacity={0} />
                                </linearGradient>
                            </defs>
                            <CartesianGrid stroke={palette.grid} vertical={false} />
                            <XAxis
                                dataKey="label"
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={{ stroke: palette.grid }}
                                minTickGap={14}
                            />
                            <YAxis
                                tick={{ fill: palette.axis, fontSize: 11 }}
                                tickLine={false}
                                axisLine={false}
                                width={52}
                                tickFormatter={formatCompact}
                            />
                            <Tooltip
                                cursor={{ stroke: palette.axis, strokeDasharray: '3 3' }}
                                content={<ChartTooltip format={(entry) => formatNumber(entry.value)} />}
                            />
                            <Area
                                type="monotone"
                                dataKey="current"
                                name={active.label}
                                stroke={palette.users}
                                strokeWidth={2.2}
                                fill="url(#aur-growth-fill)"
                                dot={{ r: 3, strokeWidth: 1.5, stroke: palette.surface, fill: palette.users }}
                                activeDot={{ r: 5 }}
                                isAnimationActive={false}
                            />
                            {growth.compare && (
                                <Line
                                    type="monotone"
                                    dataKey="previous"
                                    name="Previous 12 months"
                                    stroke={palette.previous}
                                    strokeWidth={1.8}
                                    strokeDasharray="4 4"
                                    dot={false}
                                    isAnimationActive={false}
                                />
                            )}
                        </ComposedChart>
                    </ResponsiveContainer>
                </div>
            )}

            {growth.compare && growth.summary.addedPrevious > 0 && (
                <p className="aur-card-foot">
                    {formatSignedPct(growth.summary.trendPct)} against the {formatNumber(growth.summary.addedPrevious)} added
                    in the 12 months before.
                </p>
            )}
        </section>
    );
}
