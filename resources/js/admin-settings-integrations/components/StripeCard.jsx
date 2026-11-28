import React from 'react';
import { CreditCard } from 'lucide-react';
import { Pill, SectionCard, Switch, TextField } from './ui';

export default function StripeCard({ section, errors, csrf }) {
    return (
        <SectionCard
            section={section}
            icon={<CreditCard size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <>
                    <Pill tone={section.enabled ? 'green' : 'neutral'} dot>
                        {section.enabled ? 'Enabled' : 'Disabled'}
                    </Pill>
                    <Switch name="stripe_billing_enabled" defaultChecked={section.enabled} label="Enable Stripe billing" />
                </>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">Platform billing for gym subscriptions.</span>
                    <div className="pi-card-foot-links">
                        <button type="submit" formAction={section.testAction} formNoValidate className="btn-secondary">
                            Test Stripe
                        </button>
                        <button type="submit" className="btn btn-primary">Save Stripe Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="stripe_publishable_key"
                    label="Publishable Key"
                    value={section.values.stripe_publishable_key}
                    error={errors.stripe_publishable_key}
                    mono
                />
                <TextField
                    name="stripe_secret_key"
                    label="Secret Key"
                    type="password"
                    value={section.values.stripe_secret_key}
                    error={errors.stripe_secret_key}
                />
                <TextField
                    name="stripe_webhook_secret"
                    label="Webhook Secret"
                    type="password"
                    value={section.values.stripe_webhook_secret}
                    error={errors.stripe_webhook_secret}
                />
            </div>
        </SectionCard>
    );
}
