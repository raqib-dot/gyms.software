import React from 'react';
import { ArrowRight, Dumbbell, Pencil, Trash2, UserRound, Users } from 'lucide-react';
import { SectionCard } from './bits';

export default function MembershipInfoCard({ payload, onDeleteMember }) {
    const { member, plan, membership, permissions, urls } = payload;

    return (
        <SectionCard icon={Users} title="Membership Information">
            <div className="msd-info-grid">
                <div>
                    {member ? (
                        <>
                            <div className="msd-member-row">
                                <span className="msd-avatar" aria-hidden="true">
                                    {member.photoUrl
                                        ? <img src={member.photoUrl} alt="" />
                                        : member.initials}
                                </span>
                                <div>
                                    <p className="msd-member-name">{member.name}</p>
                                    {member.email && <p className="msd-member-email">{member.email}</p>}
                                    {member.memberNumber && (
                                        <span className="msd-chip">Member ID: {member.memberNumber}</span>
                                    )}
                                </div>
                            </div>

                            <div className="msd-member-links">
                                {urls.memberProfile && (
                                    <a className="msd-link" href={urls.memberProfile}>
                                        <UserRound size={14} aria-hidden="true" />
                                        View Member Profile
                                        <ArrowRight size={13} aria-hidden="true" />
                                    </a>
                                )}
                                {permissions.canEditMember && urls.memberEdit && (
                                    <a className="msd-link" href={urls.memberEdit}>
                                        <Pencil size={13} aria-hidden="true" />
                                        Edit Member
                                        <ArrowRight size={13} aria-hidden="true" />
                                    </a>
                                )}
                                {permissions.canDeleteMember && urls.memberDelete && (
                                    <button type="button" className="msd-link" data-tone="red" onClick={onDeleteMember}>
                                        <Trash2 size={13} aria-hidden="true" />
                                        Delete Member
                                    </button>
                                )}
                            </div>
                        </>
                    ) : (
                        <p className="msd-member-email">Member record not available.</p>
                    )}
                </div>

                <div>
                    {plan ? (
                        <>
                            <div className="msd-plan-title-row">
                                <span className="msd-card-icon" aria-hidden="true">
                                    <Dumbbell size={15} />
                                </span>
                                <div>
                                    <p className="msd-plan-name">{plan.name}</p>
                                    <p className="msd-plan-price">{plan.priceLabel} / {plan.cyclePhrase}</p>
                                </div>
                            </div>

                            <dl className="msd-plan-rows">
                                <div className="msd-plan-row">
                                    <dt>Billing Cycle</dt>
                                    <dd>{plan.billingLabel}</dd>
                                </div>
                                <div className="msd-plan-row">
                                    <dt>Access Type</dt>
                                    <dd>{plan.accessLabel}</dd>
                                </div>
                                {plan.description && (
                                    <div className="msd-plan-row">
                                        <dt>Plan Description</dt>
                                        <dd>{plan.description}</dd>
                                    </div>
                                )}
                            </dl>
                        </>
                    ) : (
                        <p className="msd-member-email">No plan is attached to this membership.</p>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
