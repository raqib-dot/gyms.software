import React from 'react';
import { ArrowLeft, CreditCard } from 'lucide-react';

export default function HeaderBar({ header }) {
    if (!header) {
        return null;
    }

    return (
        <header className="si-head">
            <div>
                <p className="si-head-kicker">{header.kicker}</p>
                <h1>{header.title}</h1>
                <p className="si-head-sub">{header.subtitle}</p>
            </div>
            <div className="si-head-actions">
                <a href={header.backUrl} className="btn-secondary">
                    <ArrowLeft size={15} aria-hidden="true" className="mr-2" />
                    {header.backLabel}
                </a>
                <a href={header.paymentSetupUrl} className="btn btn-primary">
                    <CreditCard size={15} aria-hidden="true" className="mr-2" />
                    {header.paymentSetupLabel}
                </a>
            </div>
        </header>
    );
}
