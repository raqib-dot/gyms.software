import React from 'react';
import { ArrowLeft } from 'lucide-react';
import StatCards from './components/StatCards';
import TurnstileCard from './components/TurnstileCard';
import CloudflareSaasCard from './components/CloudflareSaasCard';
import LaunchAutomationCard from './components/LaunchAutomationCard';
import StripeCard from './components/StripeCard';
import MailcastCard from './components/MailcastCard';
import GoogleAnalyticsCard from './components/GoogleAnalyticsCard';
import InboundMailCard from './components/InboundMailCard';
import OutboundMailCard from './components/OutboundMailCard';
import TwilioCard from './components/TwilioCard';

export default function AdminIntegrationsApp({ payload }) {
    if (!payload) {
        return (
            <div className="admin-settings-integrations">
                <p className="pi-foot-note">Unable to load the integrations page. Reload and try again.</p>
            </div>
        );
    }

    const errors = payload.errors ?? {};
    const csrf = payload.csrf ?? '';

    return (
        <div className="admin-settings-integrations">
            <header className="pi-head">
                <div>
                    <h1>{payload.header.title}</h1>
                    <p className="pi-head-sub">{payload.header.subtitle}</p>
                </div>
                <div className="pi-head-actions">
                    <a href={payload.header.backUrl} className="btn-secondary">
                        <ArrowLeft size={15} aria-hidden="true" className="mr-2" />
                        {payload.header.backLabel}
                    </a>
                </div>
            </header>

            <StatCards stats={payload.stats} />

            <TurnstileCard section={payload.turnstile} errors={errors} csrf={csrf} />
            <CloudflareSaasCard section={payload.cloudflareSaas} errors={errors} csrf={csrf} />
            <LaunchAutomationCard section={payload.launch} errors={errors} csrf={csrf} />
            <StripeCard section={payload.stripe} errors={errors} csrf={csrf} />
            <MailcastCard section={payload.mailcast} errors={errors} csrf={csrf} />
            <GoogleAnalyticsCard section={payload.googleAnalytics} errors={errors} csrf={csrf} />
            <InboundMailCard section={payload.inbound} errors={errors} csrf={csrf} />
            <OutboundMailCard section={payload.outbound} errors={errors} csrf={csrf} />
            <TwilioCard section={payload.twilio} errors={errors} csrf={csrf} />
        </div>
    );
}
