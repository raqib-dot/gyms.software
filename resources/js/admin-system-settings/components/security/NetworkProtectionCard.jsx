import React from 'react';
import { AlertTriangle, Globe2 } from 'lucide-react';
import { Badge, FieldError, fieldErrors } from '../ui.jsx';
import { LockedRow, NumberRow, SecurityCard, ToggleRow } from './securityPrimitives.jsx';

export default function NetworkProtectionCard({ form, setField, errors, managed, blockedIps, allowlist, routes }) {
    const allowlistHasError = fieldErrors(errors, 'ip_allowlist').length > 0;
    const showCurrentIpWarning = form.ip_allowlist.trim() !== ''
        && allowlist.currentIp
        && !allowlist.currentIpCovered;

    return (
        <SecurityCard icon={Globe2} title="Request & Network Protection" labelId="sys-sec-network-title" className="sys-sec-card-wide">
            <div className="sys-sec-network-columns">
                <div>
                    <LockedRow
                        id="sys-sec-https"
                        label="Force HTTPS"
                        state={Boolean(managed.force_https?.state)}
                        stateLabel={managed.force_https?.state ? 'On' : 'Off'}
                        reason={managed.force_https?.reason || ''}
                    />
                    <LockedRow
                        id="sys-sec-cookies"
                        label="Secure Cookies"
                        state={Boolean(managed.secure_cookies?.state)}
                        stateLabel={managed.secure_cookies?.state ? 'On' : 'Off'}
                        reason={managed.secure_cookies?.reason || ''}
                    />
                    <LockedRow
                        id="sys-sec-csrf"
                        label="CSRF Protection"
                        state
                        stateLabel="Always on"
                        reason={managed.csrf?.reason || ''}
                    />
                    <LockedRow
                        id="sys-sec-csp"
                        label="Content Security Policy"
                        state
                        stateLabel="Enabled"
                        reason={managed.csp?.reason || ''}
                    />

                    <div className="sys-sec-subhead">Blocked IPs</div>
                    {blockedIps.items.length === 0 ? (
                        <p className="sys-sec-empty">No IPs are currently blocked.</p>
                    ) : (
                        <ul className="sys-sec-blocked-list">
                            {blockedIps.items.map((block) => (
                                <li key={block.ip} title={block.reason || undefined}>
                                    <code>{block.ip}</code>
                                    <Badge tone="red">Blocked</Badge>
                                </li>
                            ))}
                        </ul>
                    )}
                    <a className="sys-sec-link" href={routes.loginAttempts}>
                        View all blocked IPs ({blockedIps.total}) →
                    </a>
                </div>

                <div>
                    <div className={`sys-sec-field ${allowlistHasError ? 'has-error' : ''}`}>
                        <label className="sys-sec-row-label" htmlFor="sys-sec-allowlist">
                            IP Allowlist (one IP per line)
                        </label>
                        <textarea
                            id="sys-sec-allowlist"
                            className="sys-sec-textarea is-mono"
                            rows={4}
                            spellCheck="false"
                            value={form.ip_allowlist}
                            placeholder={'203.0.113.10\n198.51.100.0/24'}
                            aria-invalid={allowlistHasError || undefined}
                            aria-describedby={`sys-sec-allowlist-helper${allowlistHasError ? ' sys-sec-allowlist-error' : ''}`}
                            onChange={(event) => setField('ip_allowlist', event.target.value)}
                        />
                        <FieldError errors={errors} name="ip_allowlist" id="sys-sec-allowlist-error" />
                        <small className="sys-helper" id="sys-sec-allowlist-helper">
                            IPv4, IPv6 and CIDR ranges. Allowlisted addresses are never auto-blocked by
                            failed-login protection and bypass IP blocks for software admin sign-in.
                        </small>
                        {showCurrentIpWarning ? (
                            <p className="sys-sec-warning" role="status">
                                <AlertTriangle size={13} aria-hidden="true" />
                                Your current IP ({allowlist.currentIp}) is not on this list.
                            </p>
                        ) : null}
                    </div>

                    <div className="sys-sec-subhead">Rate limiting</div>
                    <ToggleRow
                        id="sys-sec-global-rate"
                        label="Global Rate Limiting"
                        hint="Applies the request-per-minute limit to the browser API."
                        checked={form.api_rate_limit_enabled}
                        onChange={(next) => setField('api_rate_limit_enabled', next)}
                    />
                    <NumberRow
                        id="sys-sec-api-rate"
                        label="API Rate Limit (req/min)"
                        value={form.api_rate_limit_per_minute}
                        min={10}
                        max={1000}
                        errors={errors}
                        name="api_rate_limit_per_minute"
                        onChange={(next) => setField('api_rate_limit_per_minute', next)}
                    />
                    <ToggleRow
                        id="sys-sec-login-throttle"
                        label="Login Throttling"
                        hint="Locks sign-in for an email + IP pair after repeated failures."
                        checked={form.login_throttle_enabled}
                        onChange={(next) => setField('login_throttle_enabled', next)}
                    />
                    <NumberRow
                        id="sys-sec-max-attempts"
                        label="Max Login Attempts"
                        value={form.login_max_attempts}
                        min={3}
                        max={10}
                        errors={errors}
                        name="login_max_attempts"
                        onChange={(next) => setField('login_max_attempts', next)}
                    />
                    <NumberRow
                        id="sys-sec-lockout"
                        label="Lockout Duration (minutes)"
                        value={form.login_lockout_minutes}
                        min={1}
                        max={60}
                        errors={errors}
                        name="login_lockout_minutes"
                        onChange={(next) => setField('login_lockout_minutes', next)}
                    />
                </div>
            </div>
        </SecurityCard>
    );
}
