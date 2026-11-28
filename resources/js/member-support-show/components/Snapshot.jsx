import React from 'react';
import {
    CalendarClock,
    CircleCheck,
    ExternalLink,
    Mail,
    Phone,
    UserRound,
} from 'lucide-react';
import { Avatar, Card, Chip } from './bits';

function SnapshotSection({ icon: Icon, title, action = null, children }) {
    return (
        <div className="mss-snap-section">
            <div className="mss-snap-section-head">
                <Icon size={14} aria-hidden="true" />
                <h3>{title}</h3>
                {action}
            </div>
            {children}
        </div>
    );
}

function MembershipBlock({ membership }) {
    return (
        <SnapshotSection icon={CalendarClock} title="Membership Overview">
            <dl className="mss-snap-rows">
                <div><dt>Plan</dt><dd>{membership.plan}</dd></div>
                <div>
                    <dt>Status</dt>
                    <dd><Chip tone={membership.status_tone}>{membership.status}</Chip></dd>
                </div>
                <div><dt>Next billing</dt><dd>{membership.next_billing ?? 'Not scheduled'}</dd></div>
                {membership.freeze && (
                    <div>
                        <dt>Freeze eligibility</dt>
                        <dd>
                            <Chip tone={membership.freeze.tone}>{membership.freeze.label}</Chip>
                        </dd>
                    </div>
                )}
            </dl>
            {membership.freeze && (
                <p className="mss-snap-hint">{membership.freeze.sub}</p>
            )}
            {membership.billing_cycle && (
                <div className="mss-progress-wrap">
                    <div className="mss-progress-labels">
                        <span>Billing cycle: {membership.billing_cycle.label}</span>
                        <span>{membership.billing_cycle.elapsed}</span>
                    </div>
                    <div
                        className="mss-progress"
                        role="progressbar"
                        aria-valuenow={membership.billing_cycle.percent}
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-label="Progress through the billing cycle"
                    >
                        <span style={{ width: `${membership.billing_cycle.percent}%` }} />
                    </div>
                </div>
            )}
        </SnapshotSection>
    );
}

export default function Snapshot({ member, externalRequester }) {
    if (!member) {
        return (
            <Card title="Enquiry Details">
                <p className="mss-snap-external-name">{externalRequester?.name ?? 'Website enquiry'}</p>
                <dl className="mss-snap-rows">
                    <div><dt>Email</dt><dd>{externalRequester?.email ?? 'Not provided'}</dd></div>
                    {externalRequester?.phone && <div><dt>Phone</dt><dd>{externalRequester.phone}</dd></div>}
                </dl>
                <p className="mss-snap-hint">Submitted from the public contact form — no member account is linked.</p>
            </Card>
        );
    }

    return (
        <Card title="Member Snapshot" flush>
            <div className="mss-snap">
                <div className="mss-snap-identity">
                    <Avatar initials={member.initials} size="lg" />
                    <div className="mss-snap-who">
                        <p className="mss-snap-name">
                            {member.name}
                            <Chip tone={member.status.tone}>{member.status.label}</Chip>
                        </p>
                        {member.member_number && (
                            <p className="mss-snap-sub">Member ID {member.member_number}</p>
                        )}
                    </div>
                </div>

                <div className="mss-snap-contact">
                    {member.email && (
                        <p><Mail size={13} aria-hidden="true" />{member.email}</p>
                    )}
                    {member.phone && (
                        <p><Phone size={13} aria-hidden="true" />{member.phone}</p>
                    )}
                </div>

                <div className="mss-contact-actions">
                    {member.phone && (
                        <a className="sts-button" href={`tel:${member.phone.replace(/\s+/g, '')}`}>
                            <Phone size={13} aria-hidden="true" />
                            Call
                        </a>
                    )}
                    {member.email && (
                        <a className="sts-button" href={`mailto:${member.email}`}>
                            <Mail size={13} aria-hidden="true" />
                            Email
                        </a>
                    )}
                    <a className="sts-button" href={member.profile_url}>
                        <ExternalLink size={13} aria-hidden="true" />
                        View Profile
                    </a>
                </div>

                <MembershipBlock membership={member.membership} />

                <SnapshotSection
                    icon={CircleCheck}
                    title="Visit Activity"
                    action={(
                        <a className="mss-snap-link" href={member.profile_url}>View all</a>
                    )}
                >
                    {member.visits.length === 0 ? (
                        <p className="mss-snap-hint">No recent check-ins recorded.</p>
                    ) : (
                        <ul className="mss-visits">
                            {member.visits.map((visit, index) => (
                                <li key={index}>
                                    <CircleCheck size={14} aria-hidden="true" />
                                    <span className="mss-visit-when">{visit.when}</span>
                                    <span className="mss-visit-meta">{visit.location} · {visit.method}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </SnapshotSection>

                <SnapshotSection icon={UserRound} title="Assigned Staff & Response">
                    <div className="mss-sla">
                        <div className="mss-sla-cell">
                            <p className="mss-sla-label">Assigned to</p>
                            {member.sla.assignee ? (
                                <p className="mss-sla-person">
                                    <Avatar initials={member.sla.assignee.initials} />
                                    <span>
                                        {member.sla.assignee.name}
                                        <em>{member.sla.assignee.role}</em>
                                    </span>
                                </p>
                            ) : (
                                <p className="mss-sla-value">Unassigned</p>
                            )}
                        </div>
                        <div className="mss-sla-cell">
                            <p className="mss-sla-label">First response</p>
                            <p className="mss-sla-value">{member.sla.first_response ?? 'Awaiting first reply'}</p>
                            {member.sla.last_activity && (
                                <p className="mss-snap-hint">Last activity {member.sla.last_activity}</p>
                            )}
                        </div>
                    </div>
                </SnapshotSection>

                {member.emergency_contact && (
                    <SnapshotSection icon={Phone} title="Emergency / Alternate Contact">
                        <dl className="mss-snap-rows">
                            {member.emergency_contact.name && (
                                <div><dt>Name</dt><dd>{member.emergency_contact.name}</dd></div>
                            )}
                            {member.emergency_contact.phone && (
                                <div><dt>Phone</dt><dd>{member.emergency_contact.phone}</dd></div>
                            )}
                        </dl>
                    </SnapshotSection>
                )}
            </div>
        </Card>
    );
}
