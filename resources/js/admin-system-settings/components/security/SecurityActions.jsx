import React from 'react';
import {
    AlertTriangle,
    ClipboardList,
    KeyRound,
    LifeBuoy,
    MonitorX,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
    Trash2,
    UserX,
} from 'lucide-react';
import { Spinner } from '../ui.jsx';
import { InfoHint, SecurityCard, ToggleRow } from './securityPrimitives.jsx';

export function EmergencyRecoveryCard({
    form,
    pending,
    onMaintenanceToggle,
    onReadOnlyToggle,
    onLockdown,
    onRevokeSessions,
    onRecoveryCodesInfo,
}) {
    return (
        <SecurityCard icon={LifeBuoy} title="Emergency & Recovery" labelId="sys-sec-emergency-title">
            <div className="sys-sec-emergency-toggle">
                <div className="sys-sec-emergency-copy">
                    <span className="sys-sec-row-label" id="sys-sec-maintenance-label">Maintenance Mode</span>
                    <p>Temporarily disable public access</p>
                </div>
                <div className="sys-toggle-control">
                    {pending.maintenance ? <Spinner size={13} /> : null}
                    <ToggleSwitchOnly
                        checked={form.maintenance}
                        disabled={pending.maintenance}
                        labelledBy="sys-sec-maintenance-label"
                        onChange={onMaintenanceToggle}
                    />
                </div>
            </div>

            <div className="sys-sec-emergency-toggle">
                <div className="sys-sec-emergency-copy">
                    <span className="sys-sec-row-label" id="sys-sec-readonly-label">Read-Only Mode</span>
                    <p>Allow read access, block modifications</p>
                </div>
                <div className="sys-toggle-control">
                    {pending.readOnly ? <Spinner size={13} /> : null}
                    <ToggleSwitchOnly
                        checked={form.read_only}
                        disabled={pending.readOnly}
                        labelledBy="sys-sec-readonly-label"
                        onChange={onReadOnlyToggle}
                    />
                </div>
            </div>

            <div className="sys-sec-action-rows">
                <button type="button" className="sys-sec-action-row is-red" onClick={onLockdown} disabled={pending.lockdown}>
                    {pending.lockdown ? <Spinner size={14} /> : <ShieldAlert size={15} aria-hidden="true" />}
                    <strong>{form.lockdown ? 'End Emergency Lockdown' : 'Emergency Lockdown'}</strong>
                    <span>
                        {form.lockdown
                            ? 'Lockdown is active — only software admins can get in'
                            : 'Immediately lock down all system access'}
                    </span>
                </button>

                <button type="button" className="sys-sec-action-row is-amber" onClick={onRevokeSessions} disabled={pending.revokeSessions}>
                    {pending.revokeSessions ? <Spinner size={14} /> : <UserX size={15} aria-hidden="true" />}
                    <strong>Revoke All Sessions</strong>
                    <span>Sign out all users from all devices</span>
                </button>

                <button type="button" className="sys-sec-action-row is-blue" onClick={onRecoveryCodesInfo}>
                    <KeyRound size={15} aria-hidden="true" />
                    <strong>Backup Recovery Codes</strong>
                    <span>Generate and download backup codes</span>
                </button>
            </div>
        </SecurityCard>
    );
}

function ToggleSwitchOnly({ checked, disabled, labelledBy, onChange }) {
    return (
        <span className="sys-switch-wrap">
            <input
                type="checkbox"
                className="sys-switch-input"
                role="switch"
                checked={checked}
                disabled={disabled}
                aria-labelledby={labelledBy}
                onChange={(event) => onChange?.(event.target.checked)}
            />
            <span className="sys-switch" aria-hidden="true" />
        </span>
    );
}

export function SecurityQuickActions({ pending, scan, onRunScan, onClearTrustedDevices, onRotateSecrets, routes }) {
    return (
        <section className="sys-panel" aria-labelledby="sys-sec-quick-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title">
                    <h2 id="sys-sec-quick-title">Quick Actions</h2>
                </div>
            </header>
            <div className="sys-sec-quick-grid">
                <button type="button" className="sys-sec-quick-card" onClick={onRunScan} disabled={pending.scan}>
                    {pending.scan ? <Spinner size={16} /> : <ShieldCheck size={16} aria-hidden="true" />}
                    <strong>Run Security Scan</strong>
                    <span>
                        {pending.scan
                            ? 'Scanning…'
                            : (scan?.ranAt ? `Last run ${new Date(scan.ranAt).toLocaleString()}` : 'Scan for vulnerabilities')}
                    </span>
                </button>

                <button type="button" className="sys-sec-quick-card" onClick={onClearTrustedDevices} disabled={pending.clearRemembered}>
                    {pending.clearRemembered ? <Spinner size={16} /> : <MonitorX size={16} aria-hidden="true" />}
                    <strong>Clear Trusted Devices</strong>
                    <span>Remove all remembered sign-ins</span>
                </button>

                <a className="sys-sec-quick-card" href={routes.loginAttempts}>
                    <ClipboardList size={16} aria-hidden="true" />
                    <strong>Review Audit Logs</strong>
                    <span>Inspect recent activity</span>
                </a>

                <button type="button" className="sys-sec-quick-card is-amber" onClick={onRotateSecrets} disabled={pending.rotateSecret}>
                    {pending.rotateSecret ? <Spinner size={16} /> : <RefreshCw size={16} aria-hidden="true" />}
                    <strong>Rotate Secrets</strong>
                    <span>Rotate the alert webhook secret</span>
                </button>
            </div>
        </section>
    );
}

export function SecurityDangerZone({ pending, managed, onRevokeSessions, onForcePasswordReset, routes }) {
    return (
        <section className="sys-panel sys-sec-dangerzone" aria-labelledby="sys-sec-danger-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title sys-danger-title">
                    <AlertTriangle size={16} aria-hidden="true" />
                    <h2 id="sys-sec-danger-title">Danger Zone</h2>
                </div>
            </header>
            <p className="sys-danger-copy">
                These actions are destructive and cannot be undone. Please proceed with extreme caution.
            </p>

            <div className="sys-sec-danger-grid">
                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><UserX size={15} aria-hidden="true" /></span>
                    <strong>Revoke all active sessions</strong>
                    <p>Sign out all users from every device immediately. Your session stays active.</p>
                    <button
                        type="button"
                        className="sys-button-danger is-solid sys-sec-small-button"
                        onClick={onRevokeSessions}
                        disabled={pending.revokeSessions}
                    >
                        {pending.revokeSessions ? <Spinner size={13} /> : null}
                        Revoke Now
                    </button>
                </div>

                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><Trash2 size={15} aria-hidden="true" /></span>
                    <strong>
                        Disable all API tokens
                        <InfoHint text={managed.disable_tokens?.reason || ''} />
                    </strong>
                    <p>
                        Not available here: there is no runtime-revocable API token system. Kiosk and
                        cluster credentials rotate from their own pages.
                    </p>
                    <a className="sys-button sys-sec-small-button" href={routes.serverNodes}>
                        Open Server Nodes
                    </a>
                </div>

                <div className="sys-sec-danger-panel">
                    <span className="sys-sec-danger-icon"><KeyRound size={15} aria-hidden="true" /></span>
                    <strong>Force password reset for all users</strong>
                    <p>Require every user (including you) to set a new password on their next sign-in.</p>
                    <button
                        type="button"
                        className="sys-button-danger is-solid sys-sec-small-button"
                        onClick={onForcePasswordReset}
                        disabled={pending.forceReset}
                    >
                        {pending.forceReset ? <Spinner size={13} /> : null}
                        Force Reset
                    </button>
                </div>
            </div>
        </section>
    );
}
