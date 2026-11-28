import React from 'react';
import { Fingerprint, Info, ShieldCheck } from 'lucide-react';
import { Badge, Card, CopyTile, Field, SecretValue, Spinner, Status, TextInput } from './ui.jsx';

/**
 * The Biometric Service Engine. Platform support owns these values, so the
 * page shows what is set and how the engine answered, and nothing is editable.
 * Keys stay behind a reveal control so they can be copied during a kiosk
 * setup without sitting on screen.
 */
export default function EngineCard({ engine, integrationsUrl, onTest, testing }) {
    const { enrolment } = engine;

    return (
        <Card
            id="ga-engine"
            title={(
                <span className="ga-card-title">
                    <Fingerprint size={17} aria-hidden="true" />
                    Biometric Service Engine
                </span>
            )}
            description="Connect your fingerprint engine for matching and duplicate detection."
            action={(
                <div className="ga-card-tools">
                    <Status tone={engine.status.tone} label={engine.status.label} />
                    <button type="button" className="ga-btn ga-btn-sm" onClick={onTest} disabled={testing}>
                        {testing ? <Spinner size={13} /> : null}
                        Check
                    </button>
                </div>
            )}
        >
            <p className="ga-note">
                <ShieldCheck size={14} aria-hidden="true" />
                {engine.fallbackHint}
            </p>

            <p className="ga-note is-amber">
                <Info size={14} aria-hidden="true" />
                Platform support manages these values. Contact them if any of it needs to change.
            </p>

            <p className="ga-card-line">{engine.message}</p>

            <div className="ga-grid">
                <Field label="Engine address" htmlFor="ga-engine-url">
                    <TextInput
                        id="ga-engine-url"
                        value={engine.url || 'Not set'}
                        onChange={() => {}}
                        readOnly
                        disabled={!engine.url}
                    />
                </Field>

                <Field label="API key" htmlFor="ga-engine-key" hint="Sent with every call we make to the engine.">
                    <SecretValue id="ga-engine-key" value={engine.apiKey} />
                </Field>

                <Field label="Cloudflare Access client ID" htmlFor="ga-engine-cf-id">
                    <TextInput
                        id="ga-engine-cf-id"
                        value={engine.cloudflareClientId || 'Not set'}
                        onChange={() => {}}
                        readOnly
                        disabled={!engine.cloudflareClientId}
                    />
                </Field>

                <Field label="Cloudflare Access client secret" htmlFor="ga-engine-cf-secret">
                    <SecretValue id="ga-engine-cf-secret" value={engine.cloudflareClientSecret} />
                </Field>
            </div>

            {engine.tunnel ? (
                <div className="ga-panel">
                    <div className="ga-panel-head">
                        <div>
                            <h3>{engine.tunnel.title}</h3>
                            <p>{engine.tunnel.description}</p>
                        </div>
                        <Badge tone="blue">{engine.tunnel.badge}</Badge>
                    </div>

                    <div className="ga-copytiles">
                        {engine.tunnel.items.map((item) => (
                            <CopyTile key={item.label} label={item.label} value={item.value} secret={Boolean(item.secret)} />
                        ))}
                        {engine.tunnel.commands.map((command) => (
                            <CopyTile key={command.label} label={command.label} value={command.value} />
                        ))}
                    </div>
                </div>
            ) : null}

            <dl className="ga-facts">
                <div>
                    <dt>Members enrolled</dt>
                    <dd>
                        {enrolment.enrolled} of {enrolment.total}
                        <span className="ga-fact-sub">{enrolment.percent}% of your active members</span>
                    </dd>
                </div>
                <div>
                    <dt>Last answer</dt>
                    <dd>
                        {engine.responseMs === null ? '—' : `${engine.responseMs} ms`}
                        <span className="ga-fact-sub">Checked {engine.checkedAt.relative}</span>
                    </dd>
                </div>
                <div>
                    <dt>Engine version</dt>
                    <dd>
                        {engine.sdkVersion ?? '—'}
                        <span className="ga-fact-sub">Reported by the engine</span>
                    </dd>
                </div>
            </dl>

            <p className="ga-hint">
                Payment providers and email delivery stay in <a href={integrationsUrl}>Integrations</a>.
            </p>
        </Card>
    );
}
