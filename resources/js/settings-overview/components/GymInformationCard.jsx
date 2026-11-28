import React from 'react';
import { Pencil } from 'lucide-react';
import { Badge, Card } from './ui.jsx';

const Detail = ({ label, children }) => (
    <div className="sov-detail">
        <dt>{label}</dt>
        <dd>{children ?? '—'}</dd>
    </div>
);

export default function GymInformationCard({ gym }) {
    if (!gym) {
        return null;
    }

    const websiteHref = gym.website
        ? (/^https?:\/\//i.test(gym.website) ? gym.website : `https://${gym.website}`)
        : null;

    return (
        <Card
            labelId="sov-gym-heading"
            title="Gym information"
            className="sov-gym-card"
            action={
                <a className="sov-btn sov-btn-ghost" href={gym.editUrl}>
                    <Pencil size={14} aria-hidden="true" /> Edit
                </a>
            }
        >
            <div className="sov-gym-body">
                <div className="sov-gym-identity">
                    {gym.logoUrl ? (
                        <img className={`sov-gym-logo${gym.lightLogoUrl ? ' is-for-light' : ''}`} src={gym.logoUrl} alt="" />
                    ) : null}
                    {gym.lightLogoUrl ? (
                        <img className={`sov-gym-logo${gym.logoUrl ? ' is-for-dark' : ''}`} src={gym.lightLogoUrl} alt="" />
                    ) : null}
                    {gym.logoUrl || gym.lightLogoUrl ? null : (
                        <span className="sov-gym-logo is-fallback" aria-hidden="true">{gym.initials}</span>
                    )}
                </div>

                <div className="sov-gym-facts">
                    <div className="sov-gym-title">
                        <h3>{gym.name}</h3>
                        <Badge tone={gym.status?.tone}>{gym.status?.label}</Badge>
                    </div>

                    <dl className="sov-detail-grid">
                        <Detail label="Plan">{gym.package}</Detail>
                        <Detail label="Primary email">{gym.email || null}</Detail>
                        <Detail label="Open since">{gym.memberSince}</Detail>
                        <Detail label="Phone">{gym.phone || null}</Detail>
                        <Detail label="Members">{gym.membersLabel}</Detail>
                        <Detail label="Website">
                            {websiteHref ? (
                                <a href={websiteHref} target="_blank" rel="noreferrer">{gym.website}</a>
                            ) : null}
                        </Detail>
                    </dl>
                </div>
            </div>

            <div className="sov-chips">
                {(gym.chips ?? []).map((chip) => (
                    <div key={chip.key} className="sov-chip">
                        <span className="sov-chip-label">{chip.label}</span>
                        <span className="sov-chip-value">{chip.value || '—'}</span>
                    </div>
                ))}
            </div>
        </Card>
    );
}
