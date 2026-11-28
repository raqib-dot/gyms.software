import React from 'react';
import { MessageSquare } from 'lucide-react';
import { SectionCard, TextField } from './ui';

export default function TwilioCard({ section, errors, csrf }) {
    return (
        <SectionCard
            section={section}
            icon={<MessageSquare size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={null}
            footer={(
                <>
                    <span className="pi-foot-note">
                        Inbound webhook path: <span className="pi-mono">{section.inboundWebhookPath}</span>
                    </span>
                    <div className="pi-card-foot-links">
                        <button type="submit" formAction={section.testAction} className="btn-secondary">Test Twilio</button>
                        <button type="submit" className="btn btn-primary">Save Twilio Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="account_sid"
                    label="Account SID"
                    mono
                    value={section.values.account_sid}
                    error={errors.account_sid}
                />
                <TextField
                    name="webhook_base_url"
                    label="Webhook Base URL"
                    type="url"
                    value={section.values.webhook_base_url}
                    error={errors.webhook_base_url}
                />
                <TextField
                    name="auth_token"
                    label="Auth Token"
                    type="password"
                    value={section.values.auth_token}
                    error={errors.auth_token}
                    clearName="auth_token_clear"
                    clearLabel="Clear stored auth token"
                />
                <TextField
                    name="platform_messaging_service_sid"
                    label="Platform Messaging Service SID"
                    placeholder="MGxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                    mono
                    hint="Recommended for the Reach SMS composer. Add your alphanumeric sender and fallback numbers inside the Messaging Service in the Twilio Console — Twilio handles per-country routing automatically, including countries that require pre-registration. Takes priority over the sender ID below when both are set."
                    value={section.values.platform_messaging_service_sid}
                    error={errors.platform_messaging_service_sid}
                />
                <TextField
                    name="platform_sender"
                    label="Platform Sender ID"
                    placeholder="e.g. GymSoftware"
                    maxLength={11}
                    mono
                    hint="Alphanumeric sender ID (max 11 characters) or a Twilio phone number in E.164 format used as a direct fallback when no Messaging Service SID is set. Alphanumeric senders are one-way and not supported in all countries (e.g. US, Canada)."
                    value={section.values.platform_sender}
                    error={errors.platform_sender}
                />
            </div>
        </SectionCard>
    );
}
