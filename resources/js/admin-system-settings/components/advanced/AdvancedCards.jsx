import React from 'react';
import { Eraser, Flag, Flame, Hammer, ListTree, Rocket, Save } from 'lucide-react';
import { Badge, Spinner } from '../ui.jsx';
import { LockedRow, ToggleRow, UnavailableRow } from '../security/securityPrimitives.jsx';
import { AdvCard, SelectRow, ValueRow, capitalise } from './advancedShared.jsx';

export function RuntimeEnvironmentCard({
    environment,
    runtime,
    form,
    setField,
    dirty,
    saving,
    errors,
    onSave,
}) {
    return (
        <AdvCard icon={ListTree} number={1} title="Platform Runtime & Environment" labelId="sys-adv-runtime-title">
            <ValueRow
                id="adv-env-mode"
                label="Environment Mode"
                value={capitalise(environment.mode)}
                badge="Managed by server environment"
                hint="APP_ENV is set on the server. Changing it needs a deployment, not a database write."
            />

            <ToggleRow
                id="adv-debug"
                label="App Debug"
                checked={form.debug_mode}
                onChange={(value) => setField('runtime', 'debug_mode', value)}
                hint="Debug pages can expose sensitive information. In production a confirmation is required and the change is audited."
            />

            <ToggleRow
                id="adv-read-only"
                label="Read-Only Fallback"
                checked={form.read_only}
                onChange={(value) => setField('runtime', 'read_only', value)}
                hint="Blocks every state-changing request for non-admins while reads keep working. Enforced by platform middleware, with sign-in, health checks and Software Admin recovery exempt."
            />

            <ValueRow
                id="adv-queue-driver"
                label="Queue Driver"
                value={capitalise(runtime.queueDriver)}
                badge="Managed by server environment"
                hint="QUEUE_CONNECTION is environment-managed. Switching drivers needs a deployment and a worker restart."
            />
            <ValueRow
                id="adv-cache-driver"
                label="Cache Driver"
                value={capitalise(runtime.cacheDriver)}
                badge="Managed by server environment"
                hint="CACHE_STORE is environment-managed and cannot be switched at runtime."
            />
            <ValueRow
                id="adv-session-driver"
                label="Session Driver"
                value={capitalise(runtime.sessionDriver)}
                badge="Managed by server environment"
                hint="Changing the session driver would sign everyone out, so it stays environment-managed."
            />

            <SelectRow
                id="adv-log-level"
                label="Log Level"
                value={form.log_level}
                options={(runtime.logLevels || []).map((level) => ({ value: level, label: capitalise(level) }))}
                onChange={(value) => setField('runtime', 'log_level', value)}
                hint="Written to the server LOG_LEVEL and applied to the active log channel."
            />
            {errors.log_level ? <small className="sys-error" role="alert">{errors.log_level[0]}</small> : null}

            <button
                type="button"
                className="sys-button sys-button-primary sys-adv-save"
                disabled={!dirty || saving}
                onClick={onSave}
            >
                {saving ? <Spinner size={14} /> : <Save size={14} aria-hidden="true" />}
                Save Runtime Settings
            </button>
        </AdvCard>
    );
}

export function FeatureFlagsCard({ flags, pending, onToggle, onManage }) {
    return (
        <AdvCard icon={Flag} number={2} title="Feature Flags & Experimental Controls" labelId="sys-adv-flags-title">
            {flags.length === 0 ? (
                <p className="sys-sec-empty">No feature flags have been registered.</p>
            ) : (
                flags.map((flag) => (
                    <div key={flag.key} className="sys-sec-row sys-adv-flag-row">
                        <span className="sys-sec-row-label" id={`adv-flag-${flag.key}-label`} title={flag.description}>
                            {flag.label}
                            {flag.experimental ? <Badge tone="amber">Experimental</Badge> : null}
                            {flag.core ? <Badge tone="blue">Core</Badge> : null}
                        </span>
                        {flag.canToggle ? (
                            <span className="sys-switch-wrap">
                                {pending[`flag:${flag.key}`] ? <Spinner size={13} /> : null}
                                <input
                                    type="checkbox"
                                    className="sys-switch-input"
                                    role="switch"
                                    checked={flag.enabled}
                                    disabled={Boolean(pending[`flag:${flag.key}`])}
                                    aria-labelledby={`adv-flag-${flag.key}-label`}
                                    onChange={(event) => onToggle(flag, event.target.checked)}
                                />
                                <span className="sys-switch" aria-hidden="true" />
                            </span>
                        ) : (
                            <Badge tone={flag.enabled ? 'green' : 'neutral'}>
                                {flag.enabled ? 'On' : 'Off'} · {flag.managedBy}
                            </Badge>
                        )}
                    </div>
                ))
            )}

            <button type="button" className="sys-button sys-adv-wide-action" onClick={onManage}>
                <Flag size={14} aria-hidden="true" />
                Manage Feature Flags
            </button>
        </AdvCard>
    );
}

export function PerformanceCachingCard({ performance, managed, pending, onClearCache, onWarmCache, onRebuildAssets }) {
    const cacheBadge = (cached) => (
        <Badge tone={cached ? 'green' : 'amber'}>{cached ? 'Cached' : 'Not cached'}</Badge>
    );

    return (
        <AdvCard icon={Rocket} number={3} title="Performance & Caching" labelId="sys-adv-perf-title">
            <div className="sys-sec-row">
                <span className="sys-sec-row-label">Route Cache</span>
                {cacheBadge(performance.routeCacheEnabled)}
            </div>
            <div className="sys-sec-row">
                <span className="sys-sec-row-label">Config Cache</span>
                {cacheBadge(performance.configCacheEnabled)}
            </div>
            <div className="sys-sec-row">
                <span className="sys-sec-row-label">View Cache</span>
                <Badge tone={performance.compiledViews > 0 ? 'green' : 'amber'}>
                    {performance.compiledViews > 0 ? `${performance.compiledViews} compiled` : 'Empty'}
                </Badge>
            </div>

            <LockedRow
                id="adv-compression"
                label="Response Compression"
                state
                stateLabel="Managed by infrastructure"
                reason={managed.compression}
            />
            <UnavailableRow id="adv-query-cache" label="Query Result Cache" reason={managed.queryCache} />

            <ValueRow
                id="adv-asset-version"
                label="CDN Asset Version"
                value={performance.assetVersion ? performance.assetVersion.hash : 'No production build'}
                hint="Fingerprint of the current Vite build manifest. It changes on every deployment."
            />

            <div className="sys-adv-actions">
                <button
                    type="button"
                    className="sys-button-danger sys-sec-small-button"
                    onClick={onClearCache}
                    disabled={pending.clearCache}
                >
                    {pending.clearCache ? <Spinner size={13} /> : <Eraser size={13} aria-hidden="true" />}
                    Clear Cache
                </button>
                <button
                    type="button"
                    className="sys-button sys-sec-small-button"
                    onClick={onWarmCache}
                    disabled={pending.warmCache}
                >
                    {pending.warmCache ? <Spinner size={13} /> : <Flame size={13} aria-hidden="true" />}
                    Warm Cache
                </button>
                <button type="button" className="sys-button sys-sec-small-button" onClick={onRebuildAssets}>
                    <Hammer size={13} aria-hidden="true" />
                    Rebuild Assets
                </button>
            </div>
        </AdvCard>
    );
}
