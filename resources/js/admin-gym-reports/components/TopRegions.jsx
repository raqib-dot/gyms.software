import React from 'react';
import { ArrowRight } from 'lucide-react';
import { formatNumber, formatPct } from '../formatters';

export default function TopRegions({ regions, onViewAll }) {
    const max = regions.rows.reduce((highest, row) => Math.max(highest, row.count), 0);

    return (
        <section className="agr-card agr-regions" aria-label="Top regions">
            <div className="agr-card-head">
                <h2 className="agr-card-title">Top regions</h2>
                <button type="button" className="agr-card-link" onClick={onViewAll}>
                    View full report
                    <ArrowRight size={13} aria-hidden="true" />
                </button>
            </div>

            {regions.rows.length === 0 ? (
                <p className="agr-empty">No gyms match these filters.</p>
            ) : (
                <ul className="agr-region-list">
                    {regions.rows.map((row) => (
                        <li key={row.name}>
                            <div className="agr-region-top">
                                <span className="agr-region-name" title={row.name}>{row.name}</span>
                                <span className="agr-region-count">
                                    {formatNumber(row.count)} <em>({formatPct(row.pct)})</em>
                                </span>
                            </div>
                            <div className="agr-region-track">
                                <div
                                    className="agr-region-fill"
                                    style={{ width: `${max === 0 ? 0 : (row.count / max) * 100}%` }}
                                />
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            <p className="agr-region-total">
                <span>Total</span>
                <strong>{formatNumber(regions.total)}</strong>
            </p>
        </section>
    );
}
