import React from 'react';
import { Clock, Dumbbell, Gauge, Tag } from 'lucide-react';
import { fmtPercent } from './bits';

export default function OverviewCard({ session, stats }) {
    const facts = [
        { key: 'type', icon: Tag, label: 'Class type', value: session.classType },
        { key: 'duration', icon: Clock, label: 'Duration', value: session.durationLabel },
        { key: 'level', icon: Gauge, label: 'Level', value: session.level },
        { key: 'equipment', icon: Dumbbell, label: 'Equipment', value: session.equipment },
    ];

    return (
        <section className="ssd-card">
            <div className="ssd-card-head">
                <h2>Session overview</h2>
            </div>
            <div className="ssd-card-body">
                <div className="ssd-overview-split">
                    <dl className="ssd-fact-list">
                        {facts.map((fact) => (
                            <div key={fact.key} className="ssd-fact">
                                <fact.icon size={15} aria-hidden="true" style={{ color: 'var(--ssd-faint)', flex: 'none' }} />
                                <dt>{fact.label}</dt>
                                <dd>{fact.value}</dd>
                            </div>
                        ))}
                    </dl>
                    <div>
                        <p className="ssd-notes-label">Notes</p>
                        <p className="ssd-notes">{session.notes || 'No notes for this session.'}</p>
                        <div className="ssd-utilization">
                            <div className="ssd-utilization-row">
                                <strong>Utilization</strong>
                                <span>{fmtPercent(stats.bookedPercent)}</span>
                            </div>
                            <div className="ssd-progress" role="img" aria-label={`${stats.booked} of ${stats.capacity} spots booked`}>
                                <div
                                    className="ssd-progress-fill"
                                    style={{ width: `${Math.min(100, stats.bookedPercent ?? 0)}%` }}
                                />
                            </div>
                            <p className="ssd-progress-note">
                                {stats.booked} of {stats.capacity} spots booked
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
