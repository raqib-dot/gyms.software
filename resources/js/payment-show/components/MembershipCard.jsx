import React from 'react';
import { Calendar, Dumbbell, ExternalLink } from 'lucide-react';
import { Chip, SectionCard } from './bits';

export default function MembershipCard({ membership }) {
    return (
        <SectionCard number={3} title="Membership / Plan">
            {membership ? (
                <div className="ps-plan">
                    <span className="ps-plan-mark"><Dumbbell size={22} aria-hidden="true" /></span>
                    <div className="ps-plan-grid">
                        <div>
                            <p className="ps-field-label">Membership</p>
                            <p className="ps-field-value">
                                <a className="ps-inline-link" href={membership.url}>
                                    {membership.number}
                                    <ExternalLink size={12} aria-hidden="true" />
                                </a>
                            </p>
                        </div>
                        <div>
                            <p className="ps-field-label">Status</p>
                            <p className="ps-field-value">
                                <Chip tone={membership.status.tone}>{membership.status.label}</Chip>
                            </p>
                        </div>
                        <div>
                            <p className="ps-field-label">Plan</p>
                            <p className="ps-field-value">{membership.plan}</p>
                        </div>
                        <div>
                            <p className="ps-field-label">Next billing</p>
                            <p className="ps-field-value" data-muted={!membership.next_billing ? 'true' : undefined}>
                                {membership.next_billing ? (
                                    <>
                                        <Calendar size={13} aria-hidden="true" />
                                        {membership.next_billing}
                                    </>
                                ) : '—'}
                            </p>
                        </div>
                    </div>
                </div>
            ) : (
                <p className="ps-walkin">No membership is linked to this payment.</p>
            )}
        </SectionCard>
    );
}
