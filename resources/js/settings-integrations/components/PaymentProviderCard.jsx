import React from 'react';
import { CreditCard, Landmark, Wallet } from 'lucide-react';
import { Pill } from './ui';
import PartnerConnectPanel from './PartnerConnectPanel';
import PayPalPanel from './PayPalPanel';

const PROVIDER_ICONS = {
    stripe: CreditCard,
    gocardless: Landmark,
    paypal: Wallet,
};

export default function PaymentProviderCard({ card, i18n, errors, csrf }) {
    const Icon = PROVIDER_ICONS[card.key] ?? CreditCard;

    return (
        <article className="si-card">
            <div className="si-card-head">
                <div className="si-card-id">
                    <span className="si-card-logo">
                        <Icon size={22} aria-hidden="true" />
                    </span>
                    <div className="si-card-title-wrap">
                        <div className="si-card-title-row">
                            <h3>{card.name}</h3>
                            <Pill tone={card.healthy ? 'green' : 'amber'} dot>{card.statusLabel}</Pill>
                            <Pill tone="neutral">{card.enabled ? i18n.enabled : i18n.disabled}</Pill>
                        </div>
                        <p className="si-card-sub">{card.description}</p>
                    </div>
                </div>
                <div className="si-card-side">
                    <div className="si-kv" style={{ textAlign: 'right' }}>
                        <p className="si-kv-label">{i18n.memberExperience}</p>
                        <p className="si-kv-value" style={{ fontFamily: 'inherit' }}>{card.experience}</p>
                        <p className="si-field-help" style={{ marginTop: 2 }}>{card.mode}</p>
                    </div>
                </div>
            </div>

            <div className="si-card-body">
                <div className="si-chip-row">
                    {card.surfaces.map((surface) => (
                        <span
                            key={surface.label}
                            className={`si-chip${surface.state === 'supported' ? ' is-supported' : ''}`}
                            title={surface.reason ?? ''}
                        >
                            {surface.label}
                        </span>
                    ))}
                </div>

                {card.issues.length > 0 ? (
                    <div className="si-banner is-amber si-issues">
                        <h4>{i18n.needsAttention}</h4>
                        <ul>
                            {card.issues.map((issue) => (
                                <li key={issue}>{issue}</li>
                            ))}
                        </ul>
                    </div>
                ) : null}

                {card.connect ? <PartnerConnectPanel connect={card.connect} csrf={csrf} /> : null}
                {card.form ? <PayPalPanel form={card.form} errors={errors} csrf={csrf} /> : null}
            </div>
        </article>
    );
}
