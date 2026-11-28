import React from 'react';
import { AlertTriangle, FlagOff, RotateCcw, ShieldAlert, Trash2 } from 'lucide-react';
import { Spinner } from '../ui.jsx';

/**
 * Full-width Danger Zone. Every action opens a typed-confirmation modal
 * owned by AdvancedTab — nothing here runs from a single click.
 */
export default function AdvancedDangerZone({ pending, safeMode, failedJobs, onAction }) {
    const panels = [
        {
            key: 'reset',
            icon: RotateCcw,
            title: 'Reset Advanced Settings',
            copy: 'Reset all advanced settings to default values. Environment-managed values are not touched.',
            button: 'Reset Settings',
            pendingKey: 'dangerReset',
        },
        {
            key: 'disable-flags',
            icon: FlagOff,
            title: 'Disable All Feature Flags',
            copy: 'Temporarily disable all feature flags. Core flags and flags managed on other pages are kept.',
            button: 'Disable All',
            pendingKey: 'dangerDisableFlags',
        },
        {
            key: 'purge-failed',
            icon: Trash2,
            title: 'Purge Failed Jobs',
            copy: `Delete ${failedJobs === null || failedJobs === undefined ? 'all' : failedJobs} failed job(s) from the queue. Audit history is kept.`,
            button: 'Purge Jobs',
            pendingKey: 'dangerPurgeFailed',
        },
        {
            key: 'safe-mode',
            icon: ShieldAlert,
            title: safeMode?.enabled ? 'Exit Emergency Safe Mode' : 'Enable Emergency Safe Mode',
            copy: safeMode?.enabled
                ? 'Resume all scheduled automation and run health checks on exit.'
                : 'Restrict the system to essential operations. Admin access, backups and health checks keep running.',
            button: safeMode?.enabled ? 'Exit Safe Mode' : 'Enable Safe Mode',
            pendingKey: 'dangerSafeMode',
        },
    ];

    return (
        <section className="sys-panel sys-sec-dangerzone sys-adv-dangerzone" aria-labelledby="sys-adv-danger-title">
            <header className="sys-panel-head">
                <div className="sys-panel-title sys-danger-title">
                    <AlertTriangle size={16} aria-hidden="true" />
                    <h2 id="sys-adv-danger-title">Danger Zone</h2>
                </div>
            </header>
            <p className="sys-danger-copy">
                These actions are destructive and may impact your system. Proceed with extreme caution — each one
                needs a typed confirmation and is recorded in the audit log.
            </p>

            <div className="sys-sec-danger-grid sys-adv-danger-grid">
                {panels.map(({ key, icon: Icon, title, copy, button, pendingKey }) => (
                    <div key={key} className="sys-sec-danger-panel">
                        <span className="sys-sec-danger-icon"><Icon size={15} aria-hidden="true" /></span>
                        <strong>{title}</strong>
                        <p>{copy}</p>
                        <button
                            type="button"
                            className="sys-button-danger is-solid sys-sec-small-button"
                            onClick={() => onAction(key)}
                            disabled={Boolean(pending[pendingKey])}
                        >
                            {pending[pendingKey] ? <Spinner size={13} /> : null}
                            {button}
                        </button>
                    </div>
                ))}
            </div>
        </section>
    );
}
