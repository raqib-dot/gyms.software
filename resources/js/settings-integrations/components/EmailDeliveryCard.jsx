import React from 'react';
import { ArrowRight, Globe, Inbox, Mail } from 'lucide-react';
import { Field, Form, IconTile, KeyValueTile, Pill } from './ui';
import DnsRecordsTable from './DnsRecordsTable';

const NAMESERVER_META = {
    verified: { label: 'Verified', tone: 'green' },
    pending: { label: 'Pending', tone: 'amber' },
    not_checked: { label: 'Not checked', tone: 'neutral' },
};

const pendingValue = (value) => {
    const text = value === undefined || value === null ? '' : String(value);
    return text !== '' ? text : 'Provisioning pending';
};

function MailboxPanel({ icon, title, subtitle, status, anchor, children }) {
    const anchorProps = { [anchor]: true };

    return (
        <article className="si-card" {...anchorProps}>
            <div className="si-card-head">
                <div className="si-card-id">
                    <span className="si-card-logo">{icon}</span>
                    <div className="si-card-title-wrap">
                        <div className="si-card-title-row">
                            <h3>{title}</h3>
                        </div>
                        <p className="si-card-sub">{subtitle}</p>
                    </div>
                </div>
                <div className="si-card-side">
                    <Pill tone="green" dot>{status}</Pill>
                </div>
            </div>
            <div className="si-card-body">{children}</div>
        </article>
    );
}

export default function EmailDeliveryCard({ email, errors, csrf }) {
    if (!email) {
        return null;
    }

    const nameserverMeta = NAMESERVER_META[email.nameservers.status] ?? NAMESERVER_META.not_checked;
    const labels = email.labels ?? {};
    const inbox = email.inbox ?? {};
    const outbox = email.outbox ?? {};
    const imap = inbox.imap ?? {};
    const smtp = outbox.smtp ?? {};

    return (
        <section id="email-delivery-integrations" className="si-section">
            <article className="si-card">
                <div className="si-card-head">
                    <div className="si-card-id">
                        <span className="si-card-logo">
                            <Globe size={22} aria-hidden="true" />
                        </span>
                        <div className="si-card-title-wrap">
                            <p className="si-head-kicker">{email.kicker}</p>
                            <div className="si-card-title-row">
                                <h3>{email.title}</h3>
                            </div>
                            <p className="si-card-sub">{email.subtitle}</p>
                        </div>
                    </div>
                    <div className="si-card-side">
                        {email.webmailUrl ? (
                            <a href={email.webmailUrl} target="_blank" rel="noopener noreferrer" className="btn-secondary">
                                <Mail size={15} aria-hidden="true" className="mr-2" />
                                {labels.webmail}
                            </a>
                        ) : null}
                    </div>
                </div>

                <div className="si-card-body">
                    <div className="si-columns">
                        <div className="si-stack">
                            <div className="si-panel">
                                <div className="si-toggle-row">
                                    <div>
                                        <p className="si-head-kicker">{labels.provisionKicker}</p>
                                        <p className="si-panel-title" style={{ marginTop: 4 }}>{labels.provisionTitle}</p>
                                        <p className="si-panel-sub">{email.provisioning.description}</p>
                                    </div>
                                    <Pill tone="neutral">{inbox.status}</Pill>
                                </div>

                                {email.canProvision ? (
                                    <Form action={email.provisioning.action} method="POST" csrf={csrf} className="si-stack" style={{ marginTop: 12 }}>
                                        <Field
                                            label="Reply mailbox"
                                            help={`Catch-all replies route to this mailbox. Use an address on ${email.domain}.`}
                                            error={errors.mailcow_reply_address}
                                        >
                                            <input
                                                name="mailcow_reply_address"
                                                defaultValue={email.provisioning.replyAddress}
                                                placeholder={`reply@${email.domain}`}
                                                className="form-input si-mono"
                                            />
                                        </Field>
                                        <div className="si-actions-row">
                                            <button type="submit" className="btn btn-primary">{email.provisioning.buttonLabel}</button>
                                        </div>
                                    </Form>
                                ) : (
                                    <div className="si-stack" style={{ marginTop: 12 }}>
                                        {email.hasDomain && !email.provisioning.configured ? (
                                            <div className="si-banner is-amber">
                                                <p style={{ fontWeight: 700 }}>Mailcow API provisioning is not configured.</p>
                                                {email.provisioning.missing.length > 0 ? (
                                                    <ul style={{ margin: '6px 0 0', paddingLeft: 18 }}>
                                                        {email.provisioning.missing.map((item) => (
                                                            <li key={item}>{item}</li>
                                                        ))}
                                                    </ul>
                                                ) : null}
                                            </div>
                                        ) : null}
                                        <div className="si-actions-row">
                                            <button type="button" className="btn-secondary opacity-70" disabled aria-disabled="true">
                                                {email.provisioning.disabledLabel}
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {email.passwordNote ? (
                                <div className="si-banner is-neutral">
                                    <p>{email.passwordNote}</p>
                                </div>
                            ) : null}
                        </div>

                        <div className="si-stack">
                            <div className="si-panel">
                                <div className="si-toggle-row">
                                    <div>
                                        <p className="si-head-kicker">{labels.nameserverKicker}</p>
                                        <p className="si-panel-title" style={{ marginTop: 4 }}>{labels.nameserverTitle}</p>
                                        <p className="si-panel-sub">
                                            Check where {email.domain !== '' ? email.domain : 'this domain'} is hosted and whether the
                                            expected Mailcow records are live.
                                        </p>
                                    </div>
                                    <Pill tone={nameserverMeta.tone} dot>{nameserverMeta.label}</Pill>
                                </div>

                                {email.nameservers.list.length > 0 ? (
                                    <div className="si-chip-row" style={{ marginTop: 10 }}>
                                        {email.nameservers.list.map((nameserver) => (
                                            <span key={nameserver} className="si-chip si-mono">{nameserver}</span>
                                        ))}
                                    </div>
                                ) : (
                                    <p className="si-foot-note" style={{ marginTop: 10 }}>Nameservers have not been checked yet.</p>
                                )}

                                {email.nameservers.message ? (
                                    <p className="si-foot-note" style={{ marginTop: 8 }}>{email.nameservers.message}</p>
                                ) : null}

                                <div className="si-toggle-row" style={{ marginTop: 12 }}>
                                    <p className="si-foot-note">
                                        {email.nameservers.checkedAtHuman !== ''
                                            ? `Last checked ${email.nameservers.checkedAtHuman}.`
                                            : 'Run verification after adding or changing DNS records.'}
                                    </p>
                                    {email.hasDomain ? (
                                        <Form action={email.nameservers.action} method="POST" csrf={csrf}>
                                            <button type="submit" className="btn-secondary">{labels.verifyButton}</button>
                                        </Form>
                                    ) : (
                                        <button type="button" className="btn-secondary opacity-70" disabled aria-disabled="true">
                                            {labels.verifyButton}
                                        </button>
                                    )}
                                </div>
                            </div>

                            <div className="si-panel">
                                <DnsRecordsTable dns={email.dns} />
                            </div>
                        </div>
                    </div>

                    <div className="si-grid2">
                        <MailboxPanel
                            anchor="data-owner-mailcow-inbox-settings"
                            icon={<Inbox size={22} aria-hidden="true" />}
                            title={labels.inboxTitle}
                            subtitle={labels.inboxSubtitle}
                            status={inbox.status}
                        >
                            <div className="si-kv-grid">
                                <KeyValueTile label="Mailbox" value={pendingValue(inbox.address)} />
                                <div className="si-kv">
                                    <p className="si-kv-label">Catch-all alias</p>
                                    <p className="si-kv-value si-mono">{pendingValue(inbox.catch_all_address)}</p>
                                    {inbox.catch_all_target ? (
                                        <p className="si-field-help" style={{ marginTop: 4 }}>Routes to {inbox.catch_all_target}</p>
                                    ) : null}
                                </div>
                            </div>
                            <div className="si-panel">
                                <div className="si-toggle-row">
                                    <p className="si-panel-title">{labels.imap}</p>
                                    <IconTile tone="blue"><ArrowRight size={15} aria-hidden="true" style={{ transform: 'rotate(180deg)' }} /></IconTile>
                                </div>
                                <div className="si-kv-grid" style={{ marginTop: 10 }}>
                                    <KeyValueTile label="Host" value={pendingValue(imap.host)} />
                                    <KeyValueTile label="Port" value={pendingValue(imap.port)} />
                                    <KeyValueTile label="Security" value={pendingValue(imap.security)} mono={false} />
                                    <KeyValueTile label="Username" value={pendingValue(imap.username)} />
                                </div>
                            </div>
                        </MailboxPanel>

                        <MailboxPanel
                            anchor="data-owner-mailcow-outbox-settings"
                            icon={<Mail size={22} aria-hidden="true" />}
                            title={labels.outboxTitle}
                            subtitle={labels.outboxSubtitle}
                            status={outbox.status}
                        >
                            <div className="si-kv-grid">
                                <KeyValueTile label="From address" value={pendingValue(outbox.address)} />
                            </div>
                            <div className="si-panel">
                                <div className="si-toggle-row">
                                    <p className="si-panel-title">{labels.smtp}</p>
                                    <IconTile tone="green"><ArrowRight size={15} aria-hidden="true" /></IconTile>
                                </div>
                                <div className="si-kv-grid" style={{ marginTop: 10 }}>
                                    <KeyValueTile label="Host" value={pendingValue(smtp.host)} />
                                    <KeyValueTile label="Port" value={pendingValue(smtp.port)} />
                                    <KeyValueTile label="Security" value={pendingValue(smtp.security)} mono={false} />
                                    <KeyValueTile label="Username" value={pendingValue(smtp.username)} />
                                </div>
                            </div>
                        </MailboxPanel>
                    </div>
                </div>
            </article>
        </section>
    );
}
