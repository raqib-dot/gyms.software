import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Icon from '../../member-dashboard/icons';
import { Badge } from './bits';

function StatTile({ stat, onLink }) {
    return (
        <article className={`mpd-card mps-tile is-${stat.tone}`} data-testid="member-support-stat">
            <span className="mps-tile-icon" aria-hidden="true"><Icon name={stat.icon} size={22} /></span>
            <div className="mps-tile-copy">
                <span className="mps-tile-label">{stat.label}</span>
                <span className="mps-tile-value">{stat.value}</span>
                {stat.link_label ? (
                    <button type="button" className="mps-tile-link" onClick={onLink}>
                        {stat.link_label}
                        <Icon name="arrowRight" size={13} />
                    </button>
                ) : (
                    <span className="mps-tile-sub">{stat.sub}</span>
                )}
            </div>
        </article>
    );
}

function CaseTable({ cases, t }) {
    return (
        <div className="mps-table-wrap">
            <table className="mps-table">
                <thead>
                    <tr>
                        <th>{t.case_id}</th>
                        <th>{t.subject}</th>
                        <th>{t.category}</th>
                        <th>{t.status}</th>
                        <th>{t.last_updated}</th>
                        <th className="mps-th-action">{t.action}</th>
                    </tr>
                </thead>
                <tbody>
                    {cases.map((row) => (
                        <tr key={row.id} className={row.unread ? 'is-unread' : ''} data-testid="member-support-case-row">
                            <td className="mps-td-ref">
                                <span className="mps-case-dot" aria-hidden="true" />
                                {row.reference}
                            </td>
                            <td className="mps-td-subject">
                                <a href={row.href}>{row.subject}</a>
                            </td>
                            <td className="mps-td-category">{row.category.label}</td>
                            <td><Badge badge={row.status} /></td>
                            <td className="mps-td-updated">{row.updated_label}</td>
                            <td className="mps-th-action">
                                <a className="mps-btn mps-view-btn" href={row.href}>
                                    {t.view}
                                    <Icon name="chevronRight" size={14} />
                                </a>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export default function IndexPage({ payload }) {
    const { hero, filter_options: filterOptions, help_topics: helpTopics, reception, t } = payload;

    const [stats, setStats] = useState(payload.stats);
    const [cases, setCases] = useState(payload.cases);
    const [pagination, setPagination] = useState(payload.pagination);
    const [search, setSearch] = useState(payload.filters.search);
    const [status, setStatus] = useState(payload.filters.status);
    const [category, setCategory] = useState(payload.filters.category);
    const [loading, setLoading] = useState(false);
    const debounceRef = useRef(null);
    const requestRef = useRef(0);
    const firstRenderRef = useRef(true);

    const fetchData = useCallback(async (params) => {
        const requestId = ++requestRef.current;
        setLoading(true);
        try {
            const url = new URL(payload.pagination.data_path, window.location.origin);
            Object.entries(params).forEach(([key, value]) => {
                if (value !== '' && value !== null && value !== undefined) {
                    url.searchParams.set(key, String(value));
                }
            });

            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (!response.ok || requestId !== requestRef.current) {
                return;
            }

            const data = await response.json();
            if (requestId !== requestRef.current) {
                return;
            }

            setStats(data.stats);
            setCases(data.cases);
            setPagination(data.pagination);
        } catch {
            // Keep the current rows when a background refresh fails.
        } finally {
            if (requestId === requestRef.current) {
                setLoading(false);
            }
        }
    }, [payload.pagination.data_path]);

    useEffect(() => {
        if (firstRenderRef.current) {
            firstRenderRef.current = false;

            return undefined;
        }

        debounceRef.current = setTimeout(() => {
            fetchData({ search, status, category, page: 1 });
        }, search !== '' ? 300 : 0);

        return () => clearTimeout(debounceRef.current);
    }, [search, status, category, fetchData]);

    const goToPage = useCallback((page) => {
        fetchData({ search, status, category, page });
    }, [fetchData, search, status, category]);

    const resetFilters = useCallback(() => {
        setSearch('');
        setStatus('');
        setCategory('');
    }, []);

    const hasFilters = search !== '' || status !== '' || category !== '';

    const pages = useMemo(() => {
        const list = [];
        for (let page = 1; page <= pagination.last_page; page++) {
            list.push(page);
        }

        return list;
    }, [pagination.last_page]);

    return (
        <div className="mps-stack">
            <section className="mps-hero mps-hero-index">
                <div className="mps-hero-copy">
                    <h1>{hero.title}</h1>
                    <p>{hero.copy}</p>
                    {hero.open_href && (
                        <a className="mps-btn is-primary" href={hero.open_href} data-testid="member-support-open-case">
                            <Icon name="pencil" size={16} />
                            {t.open_new_case}
                        </a>
                    )}
                </div>
                <span className="mps-hero-watermark" aria-hidden="true">
                    <Icon name="headset" size={220} strokeWidth={1} />
                </span>
            </section>

            <section className="mps-tiles">
                {stats.map((stat) => (
                    <StatTile key={stat.key} stat={stat} onLink={resetFilters} />
                ))}
            </section>

            <div className="mps-layout">
                <section className={`mpd-card mps-list-card${loading ? ' is-loading' : ''}`}>
                    <div className="mps-panel-head">
                        <h2>{t.your_cases}</h2>
                    </div>

                    <div className="mps-filters">
                        <label className="mps-search">
                            <Icon name="search" size={16} />
                            <input
                                type="search"
                                value={search}
                                placeholder={t.search_cases}
                                onChange={(event) => setSearch(event.target.value)}
                                data-testid="member-support-search"
                            />
                        </label>
                        <select
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                            aria-label={t.status}
                            data-testid="member-support-status-filter"
                        >
                            <option value="">{t.status_all}</option>
                            {filterOptions.statuses.map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </select>
                        <select
                            value={category}
                            onChange={(event) => setCategory(event.target.value)}
                            aria-label={t.category}
                            data-testid="member-support-category-filter"
                        >
                            <option value="">{t.category_all}</option>
                            {filterOptions.categories.map((option) => (
                                <option key={option.value} value={option.value}>{option.label}</option>
                            ))}
                        </select>
                        {hasFilters && (
                            <button type="button" className="mps-reset" onClick={resetFilters}>
                                {t.reset}
                            </button>
                        )}
                    </div>

                    {cases.length === 0 ? (
                        <div className="mpd-empty" data-testid="member-support-empty">
                            <p>{hasFilters ? t.no_matches : t.no_cases}</p>
                            {hasFilters ? (
                                <button type="button" className="mps-btn" onClick={resetFilters}>{t.clear_filters}</button>
                            ) : (
                                hero.open_href && <a className="mps-btn is-primary" href={hero.open_href}>{t.no_cases_cta}</a>
                            )}
                        </div>
                    ) : (
                        <CaseTable cases={cases} t={t} />
                    )}

                    {pagination.total > 0 && (
                        <div className="mps-pagination">
                            <span>
                                {t.showing_range
                                    .replace(':from', String(pagination.from ?? 0))
                                    .replace(':to', String(pagination.to ?? 0))
                                    .replace(':total', String(pagination.total))}
                            </span>
                            {pagination.last_page > 1 && (
                                <div className="mps-pagination-links">
                                    <button
                                        type="button"
                                        className="mps-page-btn"
                                        disabled={pagination.current_page <= 1}
                                        onClick={() => goToPage(pagination.current_page - 1)}
                                        aria-label={t.previous}
                                    >
                                        <Icon name="chevronLeft" size={15} />
                                    </button>
                                    {pages.map((page) => (
                                        <button
                                            key={page}
                                            type="button"
                                            className={`mps-page-btn${page === pagination.current_page ? ' is-active' : ''}`}
                                            onClick={() => goToPage(page)}
                                        >
                                            {page}
                                        </button>
                                    ))}
                                    <button
                                        type="button"
                                        className="mps-page-btn"
                                        disabled={pagination.current_page >= pagination.last_page}
                                        onClick={() => goToPage(pagination.current_page + 1)}
                                        aria-label={t.next}
                                    >
                                        <Icon name="chevronRight" size={15} />
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </section>

                <aside className="mps-rail">
                    <section className="mpd-card mps-panel">
                        <h2 className="mps-panel-title">{t.popular_topics}</h2>
                        <div className="mps-topic-list">
                            {helpTopics.map((topic) => (
                                <a className="mps-topic-row" href={topic.href} key={topic.category} data-testid="member-support-help-topic">
                                    <span className="mps-topic-icon" aria-hidden="true"><Icon name={topic.icon} size={17} /></span>
                                    <span className="mps-topic-copy">
                                        <strong>{topic.title}</strong>
                                        <span>{topic.sub}</span>
                                    </span>
                                    <Icon name="chevronRight" size={15} className="mps-case-chevron" />
                                </a>
                            ))}
                        </div>
                    </section>

                    {reception && (
                        <section className="mpd-card mps-panel" data-testid="member-support-reception">
                            <h2 className="mps-panel-title">{t.need_help_fast}</h2>
                            <p className="mps-reception-copy">{t.reception_copy}</p>
                            <a className="mps-btn mps-reception-btn" href={`tel:${reception.phone.replace(/\s+/g, '')}`}>
                                <Icon name="phone" size={15} />
                                {t.contact_reception}
                            </a>
                            {reception.hours_label && (
                                <p className="mps-reception-hours">{reception.hours_label}</p>
                            )}
                        </section>
                    )}
                </aside>
            </div>
        </div>
    );
}
