import React from 'react';
import { Inbox } from 'lucide-react';
import { CopyButton, Field, Pill, SectionCard, TextField } from './ui';
import DnsRecordsTable from './DnsRecordsTable';

export default function InboundMailCard({ section, errors, csrf }) {
    const catchAll = section.platformCatchAll;
    const labels = section.labels ?? {};
    const hints = section.hints ?? {};

    return (
        <SectionCard
            section={section}
            icon={<Inbox size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={(
                <Pill tone={section.ready ? 'green' : 'neutral'} dot>
                    {section.ready ? 'Mailcow inbound ready' : 'Mailcow inbound incomplete'}
                </Pill>
            )}
            footer={(
                <>
                    <span className="pi-foot-note">{labels.activeProviderHelp}</span>
                    <div className="pi-card-foot-links">
                        <button type="submit" className="btn btn-primary">Save Inbound Mail Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-banner is-green">
                <div className="pi-toggle-row">
                    <div>
                        <h4 style={{ marginBottom: 2 }}>{labels.activeProvider}</h4>
                        <p>{labels.activeProviderHelp}</p>
                    </div>
                    <Pill tone="green">MAILCOW</Pill>
                </div>
            </div>

            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">{labels.routeTitle}</p>
                        <p className="pi-panel-sub">{labels.routeHelp}</p>
                    </div>
                </div>

                <div className="pi-grid2" style={{ marginTop: 12 }}>
                    <TextField
                        name="mailcow_inbound_platform_domain"
                        label="Platform Inbound Domain"
                        placeholder="gyms.software"
                        value={section.values.mailcow_inbound_platform_domain}
                        error={errors.mailcow_inbound_platform_domain}
                    />
                    <TextField
                        name="mailcow_inbound_mx_host"
                        label="Mailcow MX Host"
                        placeholder="mail.yourdomain.com"
                        hint={hints.mailcow_inbound_mx_host}
                        value={section.values.mailcow_inbound_mx_host}
                        error={errors.mailcow_inbound_mx_host}
                    />
                    <TextField
                        name="mailcow_inbound_storage_path"
                        label="Local Raw Mail Storage Path"
                        value={section.values.mailcow_inbound_storage_path}
                        error={errors.mailcow_inbound_storage_path}
                    />
                    <TextField
                        name="mailcow_inbound_webhook_secret"
                        label="Inbound Webhook Secret"
                        type="password"
                        value={section.values.mailcow_inbound_webhook_secret}
                        error={errors.mailcow_inbound_webhook_secret}
                    />
                    <Field label="Webhook URL" full>
                        <span className="pi-copy-cell">
                            <code className="pi-code" style={{ flex: 1 }}>{section.webhookUrl}</code>
                            <CopyButton value={section.webhookUrl} />
                        </span>
                    </Field>
                </div>
            </div>

            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">{labels.provisioningTitle}</p>
                        <p className="pi-panel-sub">{labels.provisioningHelp}</p>
                        <p className="pi-field-help" style={{ marginTop: 4 }}>{hints.mailcow_provisioning_enabled}</p>
                    </div>
                    <label className="pi-check-label">
                        <input type="checkbox" name="mailcow_provisioning_enabled" value="1" defaultChecked={section.provisioningEnabled} />
                        Enabled
                    </label>
                </div>

                <div className="pi-grid2" style={{ marginTop: 12 }}>
                    <TextField
                        name="mailcow_api_base_url"
                        label="Mailcow API Base URL"
                        type="url"
                        placeholder="https://mail.yourdomain.com"
                        hint={hints.mailcow_api_base_url}
                        value={section.values.mailcow_api_base_url}
                        error={errors.mailcow_api_base_url}
                    />
                    <TextField
                        name="mailcow_api_key"
                        label="Mailcow API Key"
                        type="password"
                        placeholder="your_mailcow_api_key"
                        hint={hints.mailcow_api_key}
                        value={section.values.mailcow_api_key}
                        error={errors.mailcow_api_key}
                        clearName="mailcow_api_key_clear"
                        clearLabel="Clear stored API key"
                    />
                    <TextField
                        name="mailcow_server_ipv4"
                        label="Mailcow Server IPv4"
                        placeholder="203.0.113.10"
                        hint={hints.mailcow_server_ipv4}
                        value={section.values.mailcow_server_ipv4}
                        error={errors.mailcow_server_ipv4}
                    />
                    <TextField
                        name="mailcow_server_ipv6"
                        label="Mailcow Server IPv6"
                        placeholder="2001:db8::10"
                        hint={hints.mailcow_server_ipv6}
                        value={section.values.mailcow_server_ipv6}
                        error={errors.mailcow_server_ipv6}
                    />
                    <TextField
                        name="mailcow_smtp_tlsa_value"
                        label="SMTP TLSA Value"
                        placeholder="3 1 1 certificate-hash"
                        hint={hints.mailcow_smtp_tlsa_value}
                        mono
                        full
                        value={section.values.mailcow_smtp_tlsa_value}
                        error={errors.mailcow_smtp_tlsa_value}
                    />
                    <TextField
                        name="mailcow_tenant_reply_local_part"
                        label="Tenant Reply Local Part"
                        placeholder="reply"
                        hint={hints.mailcow_tenant_reply_local_part}
                        value={section.values.mailcow_tenant_reply_local_part}
                        error={errors.mailcow_tenant_reply_local_part}
                    />
                    <TextField
                        name="mailcow_tenant_local_parts"
                        label="Tenant Local Parts"
                        placeholder="reply"
                        hint={hints.mailcow_tenant_local_parts}
                        value={section.values.mailcow_tenant_local_parts}
                        error={errors.mailcow_tenant_local_parts}
                    />
                    <Field label="Catch-all aliases" hint={hints.mailcow_tenant_catch_all_enabled}>
                        <label className="pi-check-label" style={{ marginTop: 6 }}>
                            <input type="checkbox" name="mailcow_tenant_catch_all_enabled" value="1" defaultChecked={section.catchAllEnabled} />
                            Catch-all aliases enabled
                        </label>
                    </Field>
                </div>
            </div>

            <div className="pi-panel">
                <DnsRecordsTable dns={section.dns} />
                <div className="pi-toggle-row" style={{ marginTop: 12 }}>
                    <p className="pi-foot-note">
                        {section.dns.checkedAtHuman !== ''
                            ? `Last checked ${section.dns.checkedAtHuman}.`
                            : 'DNS has not been checked yet.'}
                    </p>
                    <button type="submit" formAction={section.recheckDnsAction} formNoValidate className="btn-secondary">
                        {labels.recheckDnsButton}
                    </button>
                </div>
            </div>

            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">Platform domain catch-all</p>
                        <p className="pi-panel-sub">
                            Provision {catchAll.domain} on Mailcow for platform Conversations mail.
                        </p>
                    </div>
                    <Pill tone={catchAll.provisioned ? 'green' : 'amber'} dot>{catchAll.statusLabel}</Pill>
                </div>

                <div className="pi-kv-grid" style={{ marginTop: 12 }}>
                    <div className="pi-kv">
                        <p className="pi-kv-label">Mailbox</p>
                        <p className="pi-kv-value pi-mono">{catchAll.replyMailbox}</p>
                    </div>
                    <div className="pi-kv">
                        <p className="pi-kv-label">Catch-all</p>
                        <p className="pi-kv-value pi-mono">{catchAll.catchAllAddress} → {catchAll.catchAllGoto}</p>
                    </div>
                    {catchAll.mx ? (
                        <div className="pi-kv">
                            <p className="pi-kv-label">MX</p>
                            <p className="pi-kv-value pi-mono">{catchAll.mx.name} → {catchAll.mx.value}</p>
                        </div>
                    ) : null}
                    {catchAll.dkim ? (
                        <div className="pi-kv" style={{ gridColumn: '1 / -1' }}>
                            <p className="pi-kv-label">DKIM</p>
                            <p className="pi-kv-value pi-mono">{catchAll.dkim.name} → {catchAll.dkim.value}</p>
                        </div>
                    ) : null}
                </div>

                {catchAll.message && !catchAll.provisioned ? (
                    <div className="pi-banner is-amber" style={{ marginTop: 12 }}>
                        <p>{catchAll.message}</p>
                    </div>
                ) : null}

                <div style={{ marginTop: 12 }}>
                    <button type="submit" formAction={section.provisionPlatformAction} formNoValidate className="btn-secondary">
                        {labels.provisionPlatformButton}
                    </button>
                </div>
            </div>
        </SectionCard>
    );
}
