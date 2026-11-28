import React from 'react';
import { ArrowRight, Search, TrendingDown, TrendingUp } from 'lucide-react';
import { formatNumber, formatPct, formatSignedPct } from '../formatters';

const SORTS = [
    { value: 'users_desc', label: 'Most users' },
    { value: 'users_asc', label: 'Fewest users' },
    { value: 'new_desc', label: 'Most new users' },
    { value: 'growth_desc', label: 'Fastest growth' },
    { value: 'growth_asc', label: 'Slowest growth' },
    { value: 'active_desc', label: 'Most active' },
    { value: 'name_asc', label: 'Gym name' },
];

export default function GymTable({ gyms, filters, loading, gymsHref, onChange }) {
    return (
        <section className="aur-card aur-gyms" aria-label="Users by gym">
            <div className="aur-gyms-head">
                <h2 className="aur-card-title">Users by gym</h2>

                <label className="aur-search is-compact">
                    <Search size={14} aria-hidden="true" />
                    <span className="aur-sr">Search gyms</span>
                    <input
                        type="search"
                        value={filters.gym_search}
                        placeholder="Search gyms..."
                        disabled={loading}
                        onChange={(event) => onChange({ gym_search: event.target.value })}
                    />
                </label>

                <label className="aur-select">
                    <span className="aur-sr">Sort gyms by</span>
                    <select value={filters.sort} disabled={loading} onChange={(event) => onChange({ sort: event.target.value })}>
                        {SORTS.map((sort) => (
                            <option key={sort.value} value={sort.value}>{sort.label}</option>
                        ))}
                    </select>
                </label>

                <a className="aur-card-link" href={gymsHref}>
                    View all gyms
                    <ArrowRight size={13} aria-hidden="true" />
                </a>
            </div>

            <div className="aur-table-scroll">
                <table className="aur-table">
                    <thead>
                        <tr>
                            <th scope="col">Gym</th>
                            <th scope="col" className="is-num">Total users</th>
                            <th scope="col" className="is-num">Active</th>
                            <th scope="col" className="is-num">New users</th>
                            <th scope="col" className="is-num">30-day growth</th>
                            <th scope="col">Share</th>
                        </tr>
                    </thead>
                    <tbody>
                        {gyms.rows.length === 0 && (
                            <tr>
                                <td colSpan={6} className="aur-table-empty">No gyms match these filters.</td>
                            </tr>
                        )}

                        {gyms.rows.map((row) => {
                            const TrendIcon = row.growthDirection === 'down' ? TrendingDown : TrendingUp;

                            return (
                                <tr key={row.id}>
                                    <th scope="row">
                                        <span className="aur-gym">
                                            <span className="aur-avatar" aria-hidden="true">{row.initials}</span>
                                            <span>
                                                <a className="aur-gym-name" href={row.href}>{row.name}</a>
                                                <em className="aur-gym-region">{row.region}</em>
                                            </span>
                                        </span>
                                    </th>
                                    <td className="is-num">{formatNumber(row.users)}</td>
                                    <td className="is-num">
                                        {formatNumber(row.active)}
                                        <em className="aur-sub">({formatPct(row.activePct)})</em>
                                    </td>
                                    <td className="is-num">{formatNumber(row.newUsers)}</td>
                                    <td className="is-num">
                                        <span className={`aur-growth-cell tone-${row.growthDirection}`}>
                                            {row.growthDirection !== 'flat' && <TrendIcon size={13} aria-hidden="true" />}
                                            {/* No signups in the window before means there is no percentage to show. */}
                                            {row.priorUsers === 0
                                                ? (row.recentUsers > 0 ? `+${formatNumber(row.recentUsers)}` : '—')
                                                : formatSignedPct(row.growthPct)}
                                        </span>
                                    </td>
                                    <td>
                                        <span className="aur-share">
                                            <em>{formatPct(row.sharePct)}</em>
                                            <span className="aur-share-track">
                                                <span className="aur-share-fill" style={{ width: `${Math.min(100, row.sharePct)}%` }} />
                                            </span>
                                        </span>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>

            {gyms.total > gyms.shown && (
                <p className="aur-card-foot">
                    Showing the top {gyms.shown} of {formatNumber(gyms.total)} gyms. The CSV export covers all of them.
                </p>
            )}
        </section>
    );
}
