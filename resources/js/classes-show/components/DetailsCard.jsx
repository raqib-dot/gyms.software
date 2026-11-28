import React from 'react';
import { CalendarCheck, Eye, RefreshCcw, StickyNote, Users } from 'lucide-react';
import { Avatar, Badge, IconTile } from './bits';

function DetailSection({ icon, tone, title, children }) {
    return (
        <div className="csd-detail-section">
            <IconTile icon={icon} tone={tone} size={15} />
            <div className="csd-detail-body">
                <h3>{title}</h3>
                {children}
            </div>
        </div>
    );
}

export default function DetailsCard({ trainers, bookingRules, visibility, recurrence, notes }) {
    return (
        <section className="csd-card">
            <div className="csd-card-head">
                <h2>Class Details</h2>
            </div>
            <div className="csd-card-body">
                <DetailSection icon={Users} tone="blue" title="Assigned Trainers">
                    {trainers.length > 0 ? (
                        <div className="csd-trainer-list">
                            {trainers.map((trainer) => (
                                <span className="csd-person" key={trainer.id}>
                                    <Avatar person={trainer} size={28} />
                                    {trainer.name}
                                </span>
                            ))}
                        </div>
                    ) : (
                        <p className="csd-detail-text">No trainers assigned yet.</p>
                    )}
                </DetailSection>

                <DetailSection icon={CalendarCheck} tone="green" title="Booking Rules">
                    <ul className="csd-detail-list">
                        {bookingRules.map((rule) => (
                            <li key={rule}>{rule}</li>
                        ))}
                    </ul>
                </DetailSection>

                <DetailSection icon={Eye} tone="purple" title="Member Visibility">
                    <div className="csd-detail-row">
                        {visibility.label}
                        <Badge tone={visibility.isVisible ? 'green' : 'gray'}>{visibility.badge}</Badge>
                    </div>
                    {visibility.membersOnly && (
                        <p className="csd-detail-text" style={{ marginTop: 6 }}>Members only</p>
                    )}
                </DetailSection>

                <DetailSection icon={RefreshCcw} tone="amber" title="Recurrence">
                    <p className="csd-detail-text">{recurrence ?? 'No recurring sessions scheduled'}</p>
                </DetailSection>

                {notes && (
                    <DetailSection icon={StickyNote} tone="gray" title="Notes">
                        <p className="csd-detail-text">{notes}</p>
                    </DetailSection>
                )}
            </div>
        </section>
    );
}
