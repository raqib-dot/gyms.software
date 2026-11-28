import React, { useEffect, useState } from 'react';
import { Check, Copy, Globe, RefreshCw } from 'lucide-react';
import { copyText } from '../api';
import { Field, fieldErrors, SectionCard, SelectInput, TextInput } from './fields';

const STATUS_DOT = {
    active: 'is-green',
    maintenance: 'is-amber',
    offline: 'is-rose',
};

const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

const newUuid = () => {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }
    // RFC 4122 v4 fallback for older browsers.
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (char) => {
        const random = Math.floor(Math.random() * 16);
        const value = char === 'x' ? random : ((random & 0x3) | 0x8);
        return value.toString(16);
    });
};

export const isUuid = (value) => UUID_PATTERN.test(String(value || '').trim());

function CopyButton({ text }) {
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (!copied) {
            return undefined;
        }
        const timer = window.setTimeout(() => setCopied(false), 1800);
        return () => window.clearTimeout(timer);
    }, [copied]);

    const handleCopy = async () => {
        try {
            const ok = await copyText(text);
            setCopied(Boolean(ok));
        } catch {
            setCopied(false);
        }
    };

    return (
        <button
            type="button"
            className={`sne-icon-btn ${copied ? 'is-ok' : ''}`}
            onClick={handleCopy}
            aria-label={copied ? 'Copied' : 'Copy node UUID'}
            title={copied ? 'Copied' : 'Copy'}
        >
            {copied ? <Check size={15} aria-hidden="true" /> : <Copy size={15} aria-hidden="true" />}
        </button>
    );
}

export default function NodeInformationCard({ mode = 'edit', node, form, errors, options, onChange }) {
    const isCreate = mode === 'create';
    const regionOptions = [{ value: '', label: 'Not set' }, ...options.regions];
    const uuidErrors = fieldErrors(errors, 'uuid');

    return (
        <SectionCard step="1" title="Node Information" subtitle="Basic details and connection configuration">
            {isCreate ? (
                <div className={`sne-field ${uuidErrors.length ? 'has-error' : ''}`}>
                    <label className="sne-label" htmlFor="uuid">Cluster ID (NODE_ID)</label>
                    <div className="sne-uuid is-editable">
                        <input
                            id="uuid"
                            name="uuid"
                            type="text"
                            value={form.uuid}
                            onChange={(event) => onChange('uuid', event.target.value)}
                            spellCheck={false}
                            autoComplete="off"
                            maxLength={36}
                            aria-describedby={uuidErrors.length ? 'uuid-error' : 'uuid-hint'}
                        />
                        <button
                            type="button"
                            className="sne-icon-btn"
                            onClick={() => onChange('uuid', newUuid())}
                            aria-label="Generate a new cluster ID"
                            title="Generate new"
                        >
                            <RefreshCw size={15} aria-hidden="true" />
                        </button>
                        <CopyButton text={form.uuid} />
                    </div>
                    {uuidErrors.length
                        ? <p className="sne-error" id="uuid-error" role="alert">{uuidErrors[0]}</p>
                        : <p className="sne-hint" id="uuid-hint">Generated for this node. Set it as <code>NODE_ID</code> in the client server&apos;s <code>.env</code>. If the server already has one, paste it here.</p>}
                </div>
            ) : (
                <div className="sne-field">
                    <span className="sne-label">Node UUID (NODE_ID)</span>
                    <div className="sne-uuid">
                        <code>{node.uuid}</code>
                        <CopyButton text={node.uuid} />
                    </div>
                    <p className="sne-hint">This is the <code>NODE_ID</code> on the client server for cluster auth, heartbeat, and provisioning.</p>
                </div>
            )}

            <Field label="Server Name" name="name" required errors={errors}>
                {({ errorId }) => (
                    <TextInput
                        name="name"
                        value={form.name}
                        onChange={onChange}
                        maxLength={255}
                        autoComplete="off"
                        aria-describedby={errorId}
                        placeholder="e.g. eu-west-2"
                    />
                )}
            </Field>

            <Field
                label="Server URL"
                name="url"
                required
                errors={errors}
                hint={isCreate ? 'Base URL of the client server. It must be reachable from this admin server.' : 'Base URL for API and client communication.'}
            >
                {({ hintId, errorId }) => (
                    <TextInput
                        name="url"
                        type="url"
                        value={form.url}
                        onChange={onChange}
                        maxLength={500}
                        autoComplete="off"
                        spellCheck={false}
                        inputMode="url"
                        placeholder="https://node.example.com"
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <div className="sne-two-col">
                <Field label="Region" name="region" errors={errors} icon={Globe} hint="Select the geographical region.">
                    {({ hintId, errorId }) => (
                        <SelectInput
                            name="region"
                            value={form.region}
                            onChange={onChange}
                            options={regionOptions}
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>

                <Field
                    label="Status"
                    name="status"
                    errors={errors}
                    hint={isCreate ? 'New nodes start active. Change it after registering.' : 'Current operational status of this node.'}
                >
                    {({ hintId, errorId }) => (
                        <>
                            <span className={`sne-status-dot ${STATUS_DOT[form.status] ?? ''}`} aria-hidden="true" />
                            <SelectInput
                                name="status"
                                value={form.status}
                                onChange={onChange}
                                options={options.statuses}
                                className="has-status-dot"
                                disabled={isCreate}
                                aria-describedby={errorId || hintId}
                            />
                        </>
                    )}
                </Field>
            </div>

            <label className="sne-check">
                <input
                    type="checkbox"
                    name="is_default_assignment"
                    checked={Boolean(form.is_default_assignment)}
                    onChange={(event) => onChange('is_default_assignment', event.target.checked)}
                    disabled={node.isAdmin}
                />
                <span className="sne-check-copy">
                    <span className="sne-check-title">Eligible for default tenant assignment</span>
                    <span className="sne-check-hint">
                        {node.isAdmin
                            ? 'The admin node is never picked by auto-assignment.'
                            : 'Auto-assignment only considers active, healthy default nodes.'}
                    </span>
                </span>
            </label>
        </SectionCard>
    );
}
