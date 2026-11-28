import React from 'react';
import { Activity, Building2, Clock3, Gauge, RotateCcw, Users } from 'lucide-react';
import { timeAgo } from '../../admin-server-nodes/formatters';
import { Field, NumberInput, SectionCard } from './fields';

const heartbeatSummary = (heartbeat, nowMs) => {
    if (heartbeat.isLocal) {
        return { label: 'Local (this server)', tone: 'is-green' };
    }
    if (!heartbeat.lastAt) {
        return { label: 'Never', tone: 'is-rose' };
    }
    const ago = timeAgo(heartbeat.lastAt, nowMs) ?? '—';
    if (heartbeat.isStale) {
        return { label: `${ago} · no response`, tone: 'is-rose' };
    }
    if (heartbeat.isCurrent) {
        return { label: `${ago}`, tone: 'is-green' };
    }
    return { label: `${ago} · delayed`, tone: 'is-amber' };
};

export default function OperationalSettingsCard({ mode = 'edit', form, errors, heartbeat, defaults, tenants, onChange, nowMs }) {
    const isCreate = mode === 'create';
    const beat = isCreate ? null : heartbeatSummary(heartbeat, nowMs);

    return (
        <SectionCard step="2" title="Operational Settings" subtitle="Configure how this node handles requests and tenants">
            <div className="sne-readonly">
                <span className="sne-readonly-label">Heartbeat (Read-only)</span>
                <div className="sne-readonly-body">
                    <span className="sne-readonly-icon" aria-hidden="true"><Activity size={18} /></span>
                    <div>
                        {isCreate ? (
                            <>
                                <p className="sne-readonly-title">
                                    Last response: <strong className="is-amber">Waiting for the first heartbeat</strong>
                                </p>
                                <p className="sne-readonly-hint">
                                    The node reports every {heartbeat.interval}s once <code>cluster:heartbeat</code> is running with this NODE_ID and its API token.
                                </p>
                            </>
                        ) : (
                            <>
                                <p className="sne-readonly-title">
                                    Last response: <strong className={beat.tone}>{beat.label}</strong>
                                </p>
                                <p className="sne-readonly-hint">
                                    Heartbeat status is automatic (every {heartbeat.interval}s) and no longer editable from this form.
                                </p>
                            </>
                        )}
                    </div>
                </div>
            </div>

            <Field
                label={<span className="sne-label-inline"><Users size={13} aria-hidden="true" /> Max Tenants</span>}
                name="max_tenants"
                errors={errors}
                icon={Building2}
                hint={`Maximum number of tenant organizations this node can host. Leave empty for unlimited.${!isCreate && tenants > 0 ? ` Currently hosting ${tenants}.` : ''}`}
            >
                {({ hintId, errorId }) => (
                    <NumberInput
                        name="max_tenants"
                        value={form.max_tenants}
                        onChange={onChange}
                        min={1}
                        max={100000}
                        placeholder="Unlimited"
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <Field
                label={<span className="sne-label-inline"><Clock3 size={13} aria-hidden="true" /> Request Timeout (s)</span>}
                name="request_timeout_seconds"
                errors={errors}
                icon={Clock3}
                hint={`Time in seconds before requests to this node timeout. Default ${defaults.requestTimeoutSeconds}s.`}
            >
                {({ hintId, errorId }) => (
                    <NumberInput
                        name="request_timeout_seconds"
                        value={form.request_timeout_seconds}
                        onChange={onChange}
                        min={1}
                        max={600}
                        placeholder={String(defaults.requestTimeoutSeconds)}
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <Field
                label={<span className="sne-label-inline"><RotateCcw size={13} aria-hidden="true" /> Retry Attempts</span>}
                name="retry_attempts"
                errors={errors}
                icon={RotateCcw}
                hint={`Number of retry attempts for failed requests. Default ${defaults.retryAttempts}.`}
            >
                {({ hintId, errorId }) => (
                    <NumberInput
                        name="retry_attempts"
                        value={form.retry_attempts}
                        onChange={onChange}
                        min={0}
                        max={10}
                        placeholder={String(defaults.retryAttempts)}
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <Field
                label={<span className="sne-label-inline"><Gauge size={13} aria-hidden="true" /> Rate Limit (req/min)</span>}
                name="rate_limit_per_minute"
                errors={errors}
                icon={Gauge}
                hint="Maximum requests per minute this node can handle. Leave empty for no limit."
            >
                {({ hintId, errorId }) => (
                    <NumberInput
                        name="rate_limit_per_minute"
                        value={form.rate_limit_per_minute}
                        onChange={onChange}
                        min={1}
                        max={1000000}
                        placeholder="No limit"
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>
        </SectionCard>
    );
}
