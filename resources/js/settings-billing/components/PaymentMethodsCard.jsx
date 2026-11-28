import React from 'react';
import { Badge, Card, ProviderMark, Toggle } from './ui.jsx';

const MARKS = {
    stripe: 'stripe',
    gocardless: 'gocardless',
    paypal: 'paypal',
    cash_at_reception: 'cash',
};

/**
 * Which ways this gym can take money from its members. Stripe and GoCardless
 * are only offered where they operate, so a method the gym cannot use is shown
 * switched off with the reason next to it rather than hidden.
 */
export default function PaymentMethodsCard({
    methodChoices = [],
    accepted = [],
    countryCode,
    error,
    disabled,
    integrationsUrl,
    generalUrl,
    onToggle,
}) {
    return (
        <Card
            id="gb-methods"
            title="Payment methods"
            description="What members can pay with."
        >
            {error ? <p className="gb-error gb-methods-error">{error}</p> : null}

            <div className="gb-methods">
                {methodChoices.map((method) => {
                    const on = accepted.includes(method.value);

                    return (
                        <div className="gb-method" key={method.value} data-supported={method.supported ? 'true' : 'false'}>
                            <ProviderMark provider={MARKS[method.value] ?? 'settings'} />

                            <div className="gb-method-copy">
                                <div className="gb-method-title">
                                    <span>{method.label}</span>
                                    <Badge tone={method.supported ? 'good' : 'muted'}>
                                        {method.supported ? 'Available' : 'Unavailable'}
                                    </Badge>
                                </div>
                                <p>{method.description}</p>
                                {!method.supported && method.unsupportedReason ? (
                                    <p className="gb-method-reason">{method.unsupportedReason}</p>
                                ) : null}
                            </div>

                            <Toggle
                                checked={on}
                                disabled={disabled || !method.supported}
                                label={method.label}
                                onChange={(value) => onToggle(method.value, value)}
                            />
                        </div>
                    );
                })}
            </div>

            <p className="gb-hint gb-methods-note">
                Cash at reception stays available to every gym. Whether Stripe and GoCardless can be
                switched on follows the country on your gym address
                {countryCode ? ` (${countryCode})` : ''} — change it in{' '}
                <a href={generalUrl}>General settings</a>. Connect a provider in{' '}
                <a href={integrationsUrl}>Integrations</a>.
            </p>
        </Card>
    );
}
