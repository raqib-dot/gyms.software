import React from 'react';
import HeaderBar from './components/HeaderBar';
import StatCards from './components/StatCards';
import PaymentProviderCard from './components/PaymentProviderCard';
import EmailDeliveryCard from './components/EmailDeliveryCard';
import GoogleAnalyticsCard from './components/GoogleAnalyticsCard';
import ApiAccessCard from './components/ApiAccessCard';

export default function IntegrationsApp({ payload }) {
    if (!payload) {
        return (
            <div className="settings-integrations">
                <p className="si-foot-note">Unable to load the integrations page. Reload and try again.</p>
            </div>
        );
    }

    const errors = payload.errors ?? {};
    const i18n = payload.i18n ?? {};
    const csrf = payload.csrf ?? '';

    return (
        <div className="settings-integrations">
            <HeaderBar header={payload.header} />
            <StatCards stats={payload.stats} />

            <section className="si-section">
                <div className="si-section-head">
                    <h2>{payload.payments.title}</h2>
                    <p>{payload.payments.subtitle}</p>
                </div>
                {payload.payments.cards.map((card) => (
                    <PaymentProviderCard key={card.key} card={card} i18n={i18n} errors={errors} csrf={csrf} />
                ))}
            </section>

            <EmailDeliveryCard email={payload.email} errors={errors} csrf={csrf} />

            <GoogleAnalyticsCard analytics={payload.googleAnalytics} errors={errors} csrf={csrf} />

            <section id="access-control-integrations" className="si-section">
                {payload.accessControl.title ? (
                    <div className="si-section-head">
                        <h2>{payload.accessControl.title}</h2>
                        <p>{payload.accessControl.subtitle}</p>
                    </div>
                ) : null}

                {payload.accessControl.movedNotice ? (
                    <div className="si-banner is-neutral">
                        <p>
                            {payload.accessControl.movedNotice}{' '}
                            <a href={payload.accessControl.movedUrl}>{payload.accessControl.movedLabel}</a>
                        </p>
                    </div>
                ) : null}

                {payload.accessControl.apiAccess ? (
                    <div className="si-columns">
                        <ApiAccessCard apiAccess={payload.accessControl.apiAccess} />
                    </div>
                ) : null}
            </section>
        </div>
    );
}
