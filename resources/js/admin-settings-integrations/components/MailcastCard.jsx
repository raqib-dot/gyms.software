import React from 'react';
import { PenSquare } from 'lucide-react';
import { Pill, SectionCard, Switch, TextField } from './ui';

export default function MailcastCard({ section, errors, csrf }) {
    return (
        <SectionCard
            section={section}
            icon={<PenSquare size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <>
                    <Pill tone={section.enabled ? 'green' : 'neutral'} dot>
                        {section.enabled ? 'Enabled' : 'Disabled'}
                    </Pill>
                    <Switch name="mailcast_enabled" defaultChecked={section.enabled} label="Enable MailCast" />
                </>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">Powers the Reach email template editor.</span>
                    <div className="pi-card-foot-links">
                        <button type="submit" className="btn btn-primary">Save MailCast Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="mailcast_base_url"
                    label="Base URL"
                    type="url"
                    value={section.values.mailcast_base_url}
                    error={errors.mailcast_base_url}
                />
                <TextField
                    name="mailcast_timeout"
                    label="Timeout"
                    type="number"
                    min={5}
                    max={120}
                    value={section.values.mailcast_timeout}
                    error={errors.mailcast_timeout}
                />
                <TextField
                    name="mailcast_api_token"
                    label="API Token"
                    type="password"
                    value={section.values.mailcast_api_token}
                    error={errors.mailcast_api_token}
                    clearName="mailcast_api_token_clear"
                    clearLabel="Clear stored MailCast token"
                />
            </div>
        </SectionCard>
    );
}
