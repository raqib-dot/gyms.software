import React from 'react';
import { CreditCard, UserRound } from 'lucide-react';
import { Chip, SectionCard } from './bits';

export default function MemberCard({ member, membershipUrl }) {
    return (
        <SectionCard number={2} title="Member">
            {member ? (
                <>
                    <div className="ps-member">
                        <span className="ps-avatar">
                            {member.photo_url
                                ? <img src={member.photo_url} alt="" />
                                : member.initials}
                        </span>
                        <div style={{ minWidth: 0 }}>
                            <p className="ps-member-name">
                                {member.name}
                                {member.member_number && <Chip tone="info">{member.member_number}</Chip>}
                            </p>
                            {member.email && <p className="ps-member-email">{member.email}</p>}
                        </div>
                    </div>

                    <div className="ps-member-actions">
                        <a className="ps-button" href={member.url}>
                            <UserRound size={14} aria-hidden="true" />
                            View member
                        </a>
                        {membershipUrl && (
                            <a className="ps-button" href={membershipUrl}>
                                <CreditCard size={14} aria-hidden="true" />
                                Open membership
                            </a>
                        )}
                    </div>
                </>
            ) : (
                <p className="ps-walkin">
                    This payment is not linked to a member record — it was taken as a walk-in payment.
                </p>
            )}
        </SectionCard>
    );
}
