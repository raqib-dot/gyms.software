import React from 'react';
import { ChartColumn } from 'lucide-react';
import { Pill, SectionCard, Switch, TextField } from './ui';

export default function GoogleAnalyticsCard({ section, errors, csrf }) {
    if (!section) {
        return null;
    }

    return (
        <SectionCard
            section={section}
            icon={<ChartColumn size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <>
                    <Pill tone={section.enabled ? 'green' : 'neutral'} dot>
                        {section.enabled ? 'Enabled' : 'Disabled'}
                    </Pill>
                    <Switch name="google_analytics_enabled" defaultChecked={section.enabled} label="Enable Google Analytics" />
                </>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">
                        Loads on the marketing, legal, contact and sign-up pages. Never on dashboards, the member portal or kiosks.
                    </span>
                    <div className="pi-card-foot-links">
                        <button type="submit" className="btn btn-primary">Save Google Analytics Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="google_analytics_measurement_id"
                    label="Measurement ID"
                    value={section.values.google_analytics_measurement_id}
                    placeholder="G-XXXXXXXXXX"
                    hint="In Google Analytics: Admin → Data streams → your web stream."
                    error={errors.google_analytics_measurement_id}
                    mono
                    maxLength={32}
                />
            </div>
        </SectionCard>
    );
}
