import React from 'react';
import { CheckCircle2, XCircle } from 'lucide-react';

function SecurityRow({ ok, label, detail }) {
    const Icon = ok ? CheckCircle2 : XCircle;

    return (
        <div className="me-sec-row">
            <span className={`me-sec-icon ${ok ? 'is-ok' : 'is-off'}`} aria-hidden="true">
                <Icon size={15} />
            </span>
            <div>
                <p className="me-sec-label">{label}</p>
                {detail && <p className="me-sec-detail">{detail}</p>}
            </div>
        </div>
    );
}

export default function RailSecurity({ security }) {
    return (
        <section className="mc-card">
            <h2 className="me-rail-title">Account &amp; Security</h2>
            <div className="me-sec-rows">
                <SecurityRow ok={security.emailVerified} label={security.emailVerified ? 'Email Verified' : 'Email Not Verified'} />
                <SecurityRow ok={security.phoneVerified} label={security.phoneVerified ? 'Phone Verified' : 'Phone Not Verified'} />
                <SecurityRow ok={security.consentLabel === 'All consents granted'} label="Consent Status" detail={security.consentLabel} />
                <SecurityRow ok label="Last Updated" detail={`${security.lastUpdated.date ?? '—'}${security.lastUpdated.by ? ' by ' + security.lastUpdated.by : ''}`} />
            </div>
        </section>
    );
}
