import React, { useEffect, useState } from 'react';
import { ArrowRight, Trophy } from 'lucide-react';
import { EmptyState, LowDataInsight, Panel, Skeleton } from './Panel';
import { fetchTopGyms } from '../../services/superAdminDashboardApi';
import { formatCurrency, formatNumber } from './formatters';

const sortOptions = [
    ['mrr', 'This Month'],
    ['last_month', 'Last Month'],
    ['active_members', 'Active Members'],
    ['revenue_growth', 'Revenue Growth'],
    ['new_members', 'New Members'],
];

export default function TopGymsPanel({ initialGyms = [], filters, api, loading }) {
    const [sort, setSort] = useState('mrr');
    const [gyms, setGyms] = useState(initialGyms);
    const [isLoading, setIsLoading] = useState(false);

    useEffect(() => {
        setGyms(initialGyms);
    }, [initialGyms]);

    useEffect(() => {
        if (!api?.topGyms) {
            return undefined;
        }

        const controller = new AbortController();
        setIsLoading(true);

        fetchTopGyms(api, {
            ...filters,
            sort: sort === 'last_month' ? 'mrr' : sort,
            period: sort === 'last_month' ? 'last_month' : 'this_month',
        }, controller.signal)
            .then((payload) => setGyms(Array.isArray(payload?.items) ? payload.items : []))
            .catch((error) => {
                if (error?.name !== 'CanceledError' && error?.name !== 'AbortError') {
                    setGyms([]);
                }
            })
            .finally(() => setIsLoading(false));

        return () => controller.abort();
    }, [api, filters, sort]);

    const busy = loading || isLoading;
    const showLowDataNote = gyms.length <= 1 && gyms.every((gym) => Number(gym.mrr ?? 0) <= 0);

    return (
        <Panel
            title="Top Performing Gyms"
            action={(
                <select className="ad-compact-select" value={sort} onChange={(event) => setSort(event.target.value)} aria-label="Sort top gyms">
                    {sortOptions.map(([value, label]) => (
                        <option value={value} key={value}>{label}</option>
                    ))}
                </select>
            )}
        >
            {busy && gyms.length === 0 ? (
                <Skeleton rows={4} />
            ) : gyms.length === 0 ? (
                <EmptyState
                    icon={Trophy}
                    title="No gym performance data yet"
                    body="Rankings will appear once gyms start recording members and revenue."
                />
            ) : (
                <div className="ad-leaderboard">
                    {gyms.map((gym, index) => (
                        <a className="ad-leaderboard-row" href={gym.route} key={gym.id}>
                            <span className={`ad-rank-chip rank-${index + 1}`}>{index + 1}</span>
                            <div>
                                <strong>{gym.name}</strong>
                                <small>{formatNumber(gym.activeMembers)} active members</small>
                            </div>
                            <span>{formatCurrency(gym.mrr, gym.currency ?? 'GBP')}</span>
                        </a>
                    ))}
                    {showLowDataNote && (
                        <LowDataInsight className="ad-leaderboard-note">Rankings will become more useful once more gyms are active.</LowDataInsight>
                    )}
                </div>
            )}
            <a className="ad-panel-link" href="/super-admin/reports/top-gyms">
                <span>View leaderboard</span>
                <ArrowRight size={16} aria-hidden="true" />
            </a>
        </Panel>
    );
}
