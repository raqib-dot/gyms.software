import React from 'react';
import { AccessBadge, AttendanceMeter, MemberAvatar, StatusPill } from './MemberBits';
import RowActions from './RowActions';

export default function MembersGrid({ members, selectedIds, onToggle, onCheckIn, onDelete }) {
    return (
        <div className="mbr-grid">
            {members.map((member) => (
                <article
                    key={member.id}
                    className="mbr-card"
                    data-selected={selectedIds.has(member.id) ? 'true' : 'false'}
                >
                    <header className="mbr-card-head">
                        <input
                            type="checkbox"
                            className="mbr-checkbox"
                            checked={selectedIds.has(member.id)}
                            aria-label={`Select ${member.name}`}
                            onChange={() => onToggle(member.id)}
                        />
                        <StatusPill status={member.status} />
                        <RowActions member={member} onCheckIn={onCheckIn} onDelete={onDelete} />
                    </header>

                    <div className="mbr-card-member">
                        <MemberAvatar member={member} size={44} />
                        <div className="mbr-member-text">
                            <a href={member.urls.show} className="mbr-member-name">{member.name}</a>
                            <span className="mbr-member-email">{member.email}</span>
                            <span className="mbr-member-id">ID: {member.member_number}</span>
                        </div>
                    </div>

                    <dl className="mbr-card-facts">
                        <div>
                            <dt>Membership</dt>
                            <dd>
                                {member.membership.plan ?? 'No plan'}
                                {member.membership.renewal_label && (
                                    <span className="mbr-card-sub">{member.membership.renewal_label}</span>
                                )}
                            </dd>
                        </div>
                        <div>
                            <dt>Last check-in</dt>
                            <dd>{member.last_check_in.label}</dd>
                        </div>
                        <div>
                            <dt>Access</dt>
                            <dd><AccessBadge access={member.access} /></dd>
                        </div>
                        <div>
                            <dt>Joined</dt>
                            <dd>{member.joined.label}</dd>
                        </div>
                    </dl>

                    <AttendanceMeter attendance={member.attendance} />
                </article>
            ))}
        </div>
    );
}
