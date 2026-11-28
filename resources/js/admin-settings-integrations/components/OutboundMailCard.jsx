import React, { useState } from 'react';
import { Send } from 'lucide-react';
import { Field, Pill, SectionCard, TextField } from './ui';

export default function OutboundMailCard({ section, errors, csrf }) {
    const [mailer, setMailer] = useState(section?.platform_mailer ?? '');

    return (
        <SectionCard
            section={section}
            icon={<Send size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={<Pill tone="violet" dot>{(section.platform_mailer || 'none').toUpperCase()}</Pill>}
            footer={(
                <>
                    <span className="pi-foot-note">Transport for all outbound platform email.</span>
                    <div className="pi-card-foot-links">
                        <button type="submit" className="btn btn-primary">Save Outbound Mail Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">Active platform mailer</p>
                        <p className="pi-panel-sub">
                            Choose which transport is used for all outbound platform email. Select Mailcow to route through
                            your Mailcow SMTP server.
                        </p>
                    </div>
                    <div className="pi-actions-row">
                        <select
                            name="platform_mailer"
                            className="form-input"
                            style={{ width: 'auto', flex: 'none' }}
                            value={mailer}
                            onChange={(event) => setMailer(event.target.value)}
                        >
                            {section.mailerChoices.map((choice) => (
                                <option key={choice} value={choice}>{choice.toUpperCase()}</option>
                            ))}
                        </select>
                        <button type="submit" formAction={section.provisionAction} formNoValidate className="btn-secondary">
                            {section.provisionButtonLabel}
                        </button>
                    </div>
                </div>
            </div>

            <div data-mailer-panel="mailcow" className={mailer === 'mailcow' ? 'pi-panel' : 'pi-panel hidden'}>
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">Mailcow SMTP</p>
                        <p className="pi-panel-sub">
                            Use these values when the active platform mailer is Mailcow. The password is stored encrypted.
                        </p>
                    </div>
                    <Pill tone="neutral">Backend provider</Pill>
                </div>

                {section.provisioned && section.provisionedMailbox !== '' ? (
                    <div className="pi-banner is-green" style={{ marginTop: 10 }}>
                        <p>
                            Provisioned sender <span className="pi-mono">{section.provisionedMailbox}</span>
                            {section.provisionedHost !== '' ? <> via <span className="pi-mono">{section.provisionedHost}</span></> : null}
                        </p>
                    </div>
                ) : section.provisioningMessage !== '' ? (
                    <div className="pi-banner is-amber" style={{ marginTop: 10 }}>
                        <p>{section.provisioningMessage}</p>
                    </div>
                ) : null}

                <div className="pi-grid3" style={{ marginTop: 12 }}>
                    <TextField
                        name="mailcow_host"
                        label="Host"
                        placeholder="mail.gyms.software"
                        value={section.values.mailcow_host}
                        error={errors.mailcow_host}
                    />
                    <TextField
                        name="mailcow_port"
                        label="Port"
                        type="number"
                        min={1}
                        max={65535}
                        value={section.values.mailcow_port}
                        error={errors.mailcow_port}
                    />
                    <Field label="Scheme" error={errors.mailcow_scheme}>
                        <select name="mailcow_scheme" className="form-input" defaultValue={section.values.mailcow_scheme}>
                            <option value="smtp">SMTP / STARTTLS</option>
                            <option value="smtps">SMTPS</option>
                        </select>
                    </Field>
                    <TextField
                        name="mailcow_timeout"
                        label="Timeout"
                        type="number"
                        min={1}
                        max={120}
                        value={section.values.mailcow_timeout}
                        error={errors.mailcow_timeout}
                    />
                    <TextField
                        name="mailcow_username"
                        label="Username"
                        placeholder="noreply@gyms.software"
                        value={section.values.mailcow_username}
                        error={errors.mailcow_username}
                    />
                    <TextField
                        name="mailcow_password"
                        label="Password"
                        type="password"
                        value={section.values.mailcow_password}
                        error={errors.mailcow_password}
                        clearName="mailcow_password_clear"
                        clearLabel="Clear stored password"
                    />
                    <TextField
                        name="mailcow_ehlo_domain"
                        label="EHLO domain"
                        placeholder="gyms.software"
                        full
                        value={section.values.mailcow_ehlo_domain}
                        error={errors.mailcow_ehlo_domain}
                    />
                </div>
            </div>

            <div className="pi-grid2">
                <TextField
                    name="mail_from_address"
                    label="Mail From Address"
                    type="email"
                    value={section.values.mail_from_address}
                    error={errors.mail_from_address}
                />
                <TextField
                    name="mail_from_name"
                    label="Mail From Name"
                    value={section.values.mail_from_name}
                    error={errors.mail_from_name}
                />
            </div>
        </SectionCard>
    );
}
