import React from 'react';
import { ArrowRight } from 'lucide-react';
import { formatNumber, initials, shortName } from '../../reports-overview/helpers';
import { Sparkline } from '../../reports-overview/components/charts';

/**
 * The mockup's Performance by Instructor table: rank, name, bookings,
 * attendance rate, and a daily-bookings trend line.
 */
export function InstructorsCard({ instructors, palette, trainersUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">Performance by Instructor</h2>
            </div>
            {instructors.length === 0 ? (
                <p className="ro-empty">No bookings in this period yet.</p>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="ro-classes-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Instructor</th>
                                <th className="num">Total Bookings</th>
                                <th className="num">Attendance Rate</th>
                                <th className="num">Trend</th>
                            </tr>
                        </thead>
                        <tbody>
                            {instructors.map((instructor, index) => (
                                <tr key={instructor.id}>
                                    <td>{index + 1}</td>
                                    <td>
                                        <span className="ro-instructor">
                                            <span className="ro-avatar" aria-hidden="true">{initials(instructor.name)}</span>
                                            {shortName(instructor.name)}
                                        </span>
                                    </td>
                                    <td className="num">{formatNumber(instructor.bookings)}</td>
                                    <td className="num">
                                        {instructor.attendance_rate === null ? '—' : `${instructor.attendance_rate}%`}
                                    </td>
                                    <td className="num">
                                        <span className="cr-trend">
                                            <Sparkline
                                                points={instructor.spark}
                                                color={palette.purple}
                                                id={`instructor-${instructor.id}`}
                                            />
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <a className="ro-card-link" href={trainersUrl}>
                View all instructors
                <ArrowRight size={13} />
            </a>
        </section>
    );
}

/**
 * The mockup's All Classes Performance table, with the performance band
 * badge blended from fill and attendance.
 */
export function ClassTableCard({ classes, allClassesUrl }) {
    return (
        <section className="ro-card">
            <div className="ro-card-head">
                <h2 className="ro-card-title">All Classes Performance</h2>
            </div>
            {classes.length === 0 ? (
                <p className="ro-empty">No bookings in this period yet.</p>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="ro-classes-table">
                        <thead>
                            <tr>
                                <th>Class Name</th>
                                <th className="num">Bookings</th>
                                <th className="num">Avg. Fill</th>
                                <th className="num">Attendance Rate</th>
                                <th className="num">Waitlist</th>
                                <th className="num">No Shows</th>
                                <th>Performance</th>
                            </tr>
                        </thead>
                        <tbody>
                            {classes.map((entry) => (
                                <tr key={entry.id}>
                                    <td>{entry.name}</td>
                                    <td className="num">{formatNumber(entry.bookings)}</td>
                                    <td className="num">{entry.fill === null ? '—' : `${Math.round(entry.fill)}%`}</td>
                                    <td className="num">
                                        {entry.attendance_rate === null ? '—' : `${entry.attendance_rate}%`}
                                    </td>
                                    <td className="num">{formatNumber(entry.waitlist)}</td>
                                    <td className="num">{formatNumber(entry.no_shows)}</td>
                                    <td>
                                        <span className={`cr-badge is-${entry.performance.key}`}>
                                            {entry.performance.label}
                                        </span>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <a className="ro-card-link" href={allClassesUrl}>
                View all classes
                <ArrowRight size={13} />
            </a>
        </section>
    );
}
