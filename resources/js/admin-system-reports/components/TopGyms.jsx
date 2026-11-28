import React from 'react';
import { ArrowDownRight, ArrowUpRight, Minus } from 'lucide-react';
import { formatNumber, formatTrendPct } from '../formatters';

export default function TopGyms({ gyms, gymsReportHref }) {
    return (
        <section className="asr-card" aria-label="Top performing gyms">
            <div className="asr-card-head">
                <div>
                    <h2 className="asr-card-title">Top Performing Gyms</h2>
                    <p className="asr-card-sub">By active members</p>
                </div>
                <a className="asr-card-link" href={gymsReportHref}>View all</a>
            </div>
            {gyms.length === 0 ? (
                <p className="asr-empty">No gyms yet.</p>
            ) : (
                <div className="asr-topgyms">
                    {gyms.map((gym, index) => {
                        const TrendIcon = gym.direction === 'up' ? ArrowUpRight : gym.direction === 'down' ? ArrowDownRight : Minus;
                        return (
                            <a key={gym.id} className="asr-topgym" href={gym.href}>
                                <span className={`asr-topgym-rank is-${index + 1}`}>{index + 1}</span>
                                <span className="asr-topgym-avatar" aria-hidden="true">{gym.initials}</span>
                                <span className="asr-topgym-info">
                                    <p className="asr-topgym-name">{gym.name}</p>
                                    <p className="asr-topgym-loc">{gym.location}</p>
                                </span>
                                <span className="asr-topgym-members">{formatNumber(gym.activeMembers)}</span>
                                <span
                                    className={`asr-topgym-trend asr-trend-${gym.direction}`}
                                    title="New members vs previous period"
                                >
                                    <TrendIcon size={13} aria-hidden="true" />
                                    {formatTrendPct(gym.trendPct)}
                                </span>
                            </a>
                        );
                    })}
                </div>
            )}
        </section>
    );
}
