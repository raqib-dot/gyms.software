import React from 'react';
import { ArrowRight } from 'lucide-react';
import { formatNumber } from '../../reports-overview/helpers';
import { Sparkline } from '../../reports-overview/components/charts';

/**
 * One row per day, newest first: totals, unique members, duration, peak
 * time, per-method splits and an hourly sparkline.
 */
export default function BreakdownCard({ breakdown, palette, exportCsvUrl }) {
    return (
        <section className="ro-card mr-plan-table ar-breakdown">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Attendance Breakdown</h2>
                <a className="ro-card-link mr-head-link" href={exportCsvUrl}>
                    Export the full detail
                    <ArrowRight size={13} />
                </a>
            </div>
            {breakdown.rows.length === 0 ? (
                <p className="ro-empty">No check-ins in this period yet.</p>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="ro-classes-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th className="num">Check-ins</th>
                                <th className="num">Unique Members</th>
                                <th className="num">Avg. Duration</th>
                                <th className="num">Peak Time</th>
                                {breakdown.method_columns.map((column) => (
                                    <th key={column.key} className="num">{column.label}</th>
                                ))}
                                <th>Trend</th>
                            </tr>
                        </thead>
                        <tbody>
                            {breakdown.rows.map((row) => (
                                <tr key={row.date}>
                                    <td>{row.label}</td>
                                    <td className="num">{formatNumber(row.checkins)}</td>
                                    <td className="num">{formatNumber(row.unique)}</td>
                                    <td className="num">{row.avg_duration === null ? '—' : `${row.avg_duration} min`}</td>
                                    <td className="num">{row.peak_label ?? '—'}</td>
                                    {breakdown.method_columns.map((column) => {
                                        const cell = row.methods[column.key];

                                        return (
                                            <td key={column.key} className="num">
                                                {cell.count === 0 ? '—' : (
                                                    <>
                                                        {formatNumber(cell.count)} <em className="ar-method-pct">({cell.pct}%)</em>
                                                    </>
                                                )}
                                            </td>
                                        );
                                    })}
                                    <td className="mr-spark-cell">
                                        {row.spark.some((value) => value > 0) ? (
                                            <Sparkline points={row.spark} color={palette.blue} id={`day-${row.date}`} />
                                        ) : '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {breakdown.truncated && (
                <p className="ar-breakdown-note">Showing the most recent 31 days. The CSV export carries the full range.</p>
            )}
        </section>
    );
}
