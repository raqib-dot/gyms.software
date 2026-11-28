import React from 'react';
import { ShieldCheck } from 'lucide-react';
import { Pill, SectionCard, Switch, TextField } from './ui';

export default function TurnstileCard({ section, errors, csrf }) {
    return (
        <SectionCard
            section={section}
            icon={<ShieldCheck size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <>
                    <Pill tone={section.enabled ? 'green' : 'neutral'} dot>
                        {section.enabled ? 'Enabled' : 'Disabled'}
                    </Pill>
                    <Switch name="cloudflare_turnstile_enabled" defaultChecked={section.enabled} label="Enable Cloudflare Turnstile" />
                </>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">Protects sign-in and 2FA screens.</span>
                    <div className="pi-card-foot-links">
                        <button type="submit" formAction={section.testAction} formNoValidate className="btn-secondary">
                            Test Turnstile
                        </button>
                        <button type="submit" className="btn btn-primary">Save Turnstile Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="cloudflare_sitekey"
                    label="Turnstile Site Key"
                    value={section.values.cloudflare_sitekey}
                    error={errors.cloudflare_sitekey}
                />
                <TextField
                    name="cloudflare_secretkey"
                    label="Turnstile Secret Key"
                    type="password"
                    value={section.values.cloudflare_secretkey}
                    error={errors.cloudflare_secretkey}
                />
            </div>
        </SectionCard>
    );
}
