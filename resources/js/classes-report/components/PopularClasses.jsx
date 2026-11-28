import React from 'react';
import { ArrowRight } from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';

/**
 * The mockup's Most Popular Classes list: a bar per class scaled to the
 * busiest one, with bookings and average fill alongside.
 */
export default function PopularClassesCard({ classes, palette, allClassesUrl }) {
    const max = Math.max(1, ...classes.map((entry) => entry.bookings));

    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Most Popular Classes</h2>
                <span className="cr-popular-cols" aria-hidden="true">
                    <span>Bookings</span>
                    <span>Avg. Fill</span>
                </span>
            </div>
            {classes.length === 0 ? (
                <p className="ro-empty">No bookings in this period yet.</p>
            ) : (
                <div className="cr-popular">
                    {classes.map((entry) => (
                        <div key={entry.id} className="cr-popular-row">
                            <span className="cr-popular-name" title={entry.name}>{entry.name}</span>
                            <span className="cr-popular-bar" aria-hidden="true">
                                <i style={{ width: `${Math.max(4, (entry.bookings / max) * 100)}%`, background: palette.blue }} />
                            </span>
                            <span className="cr-popular-count">{formatNumber(entry.bookings)}</span>
                            <span className="cr-popular-fill">{entry.fill === null ? '—' : `${Math.round(entry.fill)}%`}</span>
                        </div>
                    ))}
                </div>
            )}
            <a className="ro-card-link" href={allClassesUrl}>
                View all classes
                <ArrowRight size={13} />
            </a>
        </section>
    );
}
