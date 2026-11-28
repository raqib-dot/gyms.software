import React from 'react';
import { ArrowRight, Info, Save } from 'lucide-react';
import { FieldError, SectionCard, Spinner, fieldErrors } from './ui.jsx';

export default function GeneralSettingsCard({
    formState,
    setField,
    errors,
    isDirty,
    isSaving,
    integrationsUrl,
}) {
    return (
        <SectionCard
            labelId="sys-general-settings-title"
            title="General Settings"
            subtitle="Application name, locale detection, and debug mode."
            action={(
                <button
                    type="submit"
                    className="sys-button sys-button-primary"
                    disabled={!isDirty || isSaving}
                >
                    {isSaving ? <Spinner size={14} /> : <Save size={15} aria-hidden="true" />}
                    Save Settings
                </button>
            )}
        >
            <div className="sys-form-grid">
                <label className={`sys-field ${fieldErrors(errors, 'app_name').length > 0 ? 'has-error' : ''}`}>
                    <span className="sys-field-label">Application Name</span>
                    <input
                        type="text"
                        name="app_name"
                        value={formState.app_name}
                        aria-describedby="sys-app-name-helper"
                        onChange={(event) => setField('app_name', event.target.value)}
                    />
                    <FieldError errors={errors} name="app_name" />
                    <small className="sys-helper" id="sys-app-name-helper">
                        Displayed across the application — logo, header, emails.
                    </small>
                </label>

                <label className="sys-field">
                    <span className="sys-field-label">Application URL</span>
                    <input
                        type="url"
                        name="app_url"
                        value={formState.app_url}
                        readOnly
                        aria-describedby="sys-app-url-helper"
                    />
                    <small className="sys-helper" id="sys-app-url-helper">
                        Set via environment configuration (.env file)
                    </small>
                </label>
            </div>

            <div className="sys-info-panel">
                <Info size={17} aria-hidden="true" />
                <div>
                    <strong>Platform integrations moved</strong>
                    <p>
                        Billing, mail, Cloudflare, infrastructure automation, and SMS integration settings
                        now live on the dedicated integrations page.
                    </p>
                    <a href={integrationsUrl}>
                        Open Platform Integrations
                        <ArrowRight size={14} aria-hidden="true" />
                    </a>
                </div>
            </div>
        </SectionCard>
    );
}
