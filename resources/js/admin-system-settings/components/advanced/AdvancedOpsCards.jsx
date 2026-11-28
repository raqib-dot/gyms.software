import React from 'react';
import {
    Archive,
    Braces,
    CalendarClock,
    Download,
    Eye,
    FileClock,
    HardDriveDownload,
    Play,
    RefreshCcw,
    Save,
    Scale,
    Upload,
    Wrench,
} from 'lucide-react';
import { Badge, Spinner } from '../ui.jsx';
import { LockedRow, NumberRow, TextRow, ToggleRow, UnavailableRow } from '../security/securityPrimitives.jsx';
import { AdvCard, SelectRow, STATUS_TONES, ValueRow, capitalise, formatCount, formatDateTime } from './advancedShared.jsx';

const SCHEDULER_LABELS = {
    running: 'Running',
    delayed: 'Delayed',
    failed: 'Failed',
    not_configured: 'Not Configured',
};

export function SchedulerJobsCard({
    jobs,
    form,
    setField,
    dirty,
    saving,
    errors,
    pending,
    onSave,
    onRunScheduler,
    onRestartWorkers,
    onViewFailedJobs,
}) {
    return (
        <AdvCard icon={CalendarClock} number={4} title="Scheduler, Jobs & Automation" labelId="sys-adv-jobs-title">
            <div className="sys-sec-row">
                <span className="sys-sec-row-label">Scheduler Status</span>
                <Badge tone={STATUS_TONES[jobs.schedulerStatus] || 'neutral'}>
                    {SCHEDULER_LABELS[jobs.schedulerStatus] || 'Unknown'}
                </Badge>
            </div>

            <ValueRow
                id="adv-workers-count"
                label="Queue Workers"
                value={formatCount(jobs.workers?.active)}
                badge={jobs.workers?.paused ? 'Paused' : null}
                badgeTone="amber"
                hint={jobs.workers?.mode || 'Scheduled worker'}
            />

            <div className="sys-sec-row">
                <span className="sys-sec-row-label">Failed Jobs</span>
                <button
                    type="button"
                    className={`sys-adv-count-link ${Number(jobs.failedJobs) > 0 ? 'is-bad' : ''}`}
                    onClick={onViewFailedJobs}
                >
                    {formatCount(jobs.failedJobs)}
                </button>
            </div>

            <NumberRow
                id="adv-job-timeout"
                label="Default Job Timeout (sec)"
                value={form.job_timeout}
                min={30}
                max={900}
                errors={errors}
                name="job_timeout"
                onChange={(value) => setField('jobs', 'job_timeout', value)}
                hint="Applied to the scheduled queue worker. Jobs running longer than this are killed and retried."
            />
            <NumberRow
                id="adv-retry-attempts"
                label="Retry Attempts"
                value={form.retry_attempts}
                min={1}
                max={10}
                errors={errors}
                name="retry_attempts"
                onChange={(value) => setField('jobs', 'retry_attempts', value)}
            />
            <SelectRow
                id="adv-backoff"
                label="Job Backoff Strategy"
                value={form.backoff_strategy}
                options={[
                    { value: 'fixed', label: 'Fixed' },
                    { value: 'linear', label: 'Linear' },
                    { value: 'exponential', label: 'Exponential' },
                ]}
                onChange={(value) => setField('jobs', 'backoff_strategy', value)}
                hint="How long a failed job waits before each retry."
            />
            <ToggleRow
                id="adv-auto-restart"
                label="Auto-Restart Workers"
                checked={form.auto_restart}
                onChange={(value) => setField('jobs', 'auto_restart', value)}
                hint="The scheduler sends queue:restart hourly so a stuck worker never lives longer than an hour."
            />

            <button
                type="button"
                className="sys-button sys-button-primary sys-adv-save"
                disabled={!dirty || saving}
                onClick={onSave}
            >
                {saving ? <Spinner size={14} /> : <Save size={14} aria-hidden="true" />}
                Save Job Settings
            </button>

            <div className="sys-adv-actions">
                <button
                    type="button"
                    className="sys-button sys-sec-small-button"
                    onClick={onRunScheduler}
                    disabled={pending.runScheduler}
                >
                    {pending.runScheduler ? <Spinner size={13} /> : <Play size={13} aria-hidden="true" />}
                    Run Scheduler Now
                </button>
                <button
                    type="button"
                    className="sys-button sys-sec-small-button"
                    onClick={onRestartWorkers}
                    disabled={pending.restartWorkers}
                >
                    {pending.restartWorkers ? <Spinner size={13} /> : <RefreshCcw size={13} aria-hidden="true" />}
                    Restart Workers
                </button>
                <button type="button" className="sys-button-danger sys-sec-small-button" onClick={onViewFailedJobs}>
                    <Eye size={13} aria-hidden="true" />
                    View Failed Jobs
                </button>
            </div>
        </AdvCard>
    );
}

export function BackupsRetentionCard({
    backups,
    managed,
    form,
    setField,
    dirty,
    saving,
    errors,
    pending,
    onSave,
    onRunBackup,
    onViewBackups,
}) {
    const last = backups.last || null;

    return (
        <AdvCard icon={Archive} number={5} title="Backups & Retention" labelId="sys-adv-backups-title">
            <ToggleRow
                id="adv-backup-daily"
                label="Daily Backup"
                checked={form.daily_enabled}
                onChange={(value) => setField('backups', 'daily_enabled', value)}
                hint="Nightly platform registry backup (settings, server nodes, gyms), run by the scheduler."
            />

            <ValueRow
                id="adv-backup-storage"
                label="Backup Storage"
                value={backups.storage}
                badge="Managed by server"
                hint={managed.backupStorage}
            />

            <TextRow
                id="adv-backup-time"
                label={`Backup Time (${backups.timezone || 'UTC'})`}
                type="time"
                value={form.time}
                errors={errors}
                name="time"
                onChange={(value) => setField('backups', 'time', value)}
            />

            <NumberRow
                id="adv-backup-retention"
                label="Retention Days"
                value={form.retention_days}
                min={7}
                max={365}
                errors={errors}
                name="retention_days"
                onChange={(value) => setField('backups', 'retention_days', value)}
                hint="Older backup files are pruned automatically each night."
            />

            <ToggleRow
                id="adv-backup-encrypt"
                label="Encrypt Backups"
                checked={form.encrypt}
                onChange={(value) => setField('backups', 'encrypt', value)}
                hint="Backups are encrypted with the application key before they touch the disk."
            />

            <UnavailableRow id="adv-backup-uploads" label="Include Uploads" reason={managed.backupUploads} />

            <ValueRow
                id="adv-backup-last"
                label="Last Backup"
                value={last ? formatDateTime(last.createdAt) : 'No backups yet'}
                badge={last ? `${last.size}${last.encrypted ? ' · Encrypted' : ''}` : null}
                badgeTone={last ? 'green' : 'neutral'}
            />

            <button
                type="button"
                className="sys-button sys-button-primary sys-adv-save"
                disabled={!dirty || saving}
                onClick={onSave}
            >
                {saving ? <Spinner size={14} /> : <Save size={14} aria-hidden="true" />}
                Save Backup Settings
            </button>

            <div className="sys-adv-actions">
                <button
                    type="button"
                    className="sys-button sys-sec-small-button"
                    onClick={onRunBackup}
                    disabled={pending.runBackup}
                >
                    {pending.runBackup ? <Spinner size={13} /> : <HardDriveDownload size={13} aria-hidden="true" />}
                    Run Backup Now
                </button>
                <button type="button" className="sys-button sys-sec-small-button" onClick={onViewBackups}>
                    <FileClock size={13} aria-hidden="true" />
                    View Backups
                </button>
            </div>
        </AdvCard>
    );
}

export function DeveloperApiCard({
    developer,
    managed,
    form,
    setField,
    dirty,
    saving,
    errors,
    onSave,
    routes,
}) {
    const rateModes = developer.rateLimiter?.modes || {};

    return (
        <AdvCard icon={Braces} number={6} title="Developer & API Tools" labelId="sys-adv-dev-title">
            <ToggleRow
                id="adv-rate-enabled"
                label="API Rate Limiter"
                checked={form.rate_limiter_enabled}
                onChange={(value) => setField('developer', 'rate_limiter_enabled', value)}
                hint="Enforced on every browser API request by the platform rate limiter."
            />

            <SelectRow
                id="adv-rate-mode"
                label="API Rate Limiter Mode"
                value={form.rate_limiter_mode}
                disabled={!form.rate_limiter_enabled}
                options={[
                    ...Object.keys(rateModes).map((mode) => ({
                        value: mode,
                        label: `${capitalise(mode)} (${rateModes[mode]}/min)`,
                    })),
                    { value: 'custom', label: 'Custom' },
                ]}
                onChange={(value) => setField('developer', 'rate_limiter_mode', value)}
            />

            {form.rate_limiter_mode === 'custom' ? (
                <NumberRow
                    id="adv-rate-custom"
                    label="Requests per Minute"
                    value={form.rate_limit_per_minute}
                    min={10}
                    max={1000}
                    errors={errors}
                    name="rate_limit_per_minute"
                    onChange={(value) => setField('developer', 'rate_limit_per_minute', value)}
                />
            ) : null}

            <UnavailableRow id="adv-webhook-replay" label="Webhook Replay" reason={managed.webhookReplay} />
            <UnavailableRow id="adv-sandbox" label="Sandbox Mode" reason={managed.sandboxMode} />
            <UnavailableRow id="adv-api-logging" label="API Request Logging" reason={managed.apiRequestLogging} />

            <div className="sys-adv-origins">
                <span className="sys-sec-row-label">
                    Allowed Browser Origins
                    <Badge tone="neutral">Managed by server configuration</Badge>
                </span>
                {(developer.apiOrigins || []).length > 0 ? (
                    <ul className="sys-adv-origin-list" title={managed.corsOrigins}>
                        {developer.apiOrigins.map((origin) => <li key={origin}><code>{origin}</code></li>)}
                    </ul>
                ) : (
                    <p className="sys-adv-note">Same-origin only — no extra browser origins are allowed.</p>
                )}
            </div>

            <button
                type="button"
                className="sys-button sys-button-primary sys-adv-save"
                disabled={!dirty || saving}
                onClick={onSave}
            >
                {saving ? <Spinner size={14} /> : <Save size={14} aria-hidden="true" />}
                Save Developer Settings
            </button>

            <div className="sys-adv-actions">
                <a className="sys-button sys-sec-small-button" href={routes.errorReports}>
                    <Eye size={13} aria-hidden="true" />
                    View API Logs
                </a>
                <a
                    className="sys-button sys-sec-small-button"
                    href={routes.serverNodes}
                    title={managed.devTokens}
                >
                    <Wrench size={13} aria-hidden="true" />
                    Node API Tokens
                </a>
            </div>
        </AdvCard>
    );
}

export function DataGovernanceCard({
    form,
    setField,
    dirty,
    saving,
    errors,
    managed,
    onSave,
    routes,
}) {
    return (
        <AdvCard icon={Scale} number={7} title="Data Governance & Audit" labelId="sys-adv-gov-title">
            <NumberRow
                id="adv-audit-retention"
                label="Audit Log Retention (days)"
                value={form.audit_retention_days}
                min={30}
                max={3650}
                errors={errors}
                name="audit_retention_days"
                onChange={(value) => setField('governance', 'audit_retention_days', value)}
                hint="Audit records older than this are pruned weekly. The platform minimum is 30 days."
            />

            <UnavailableRow id="adv-pd-export" label="Personal Data Export" reason={managed.personalDataExport} />
            <UnavailableRow id="adv-anonymize" label="Auto-Anonymize Former Members" reason={managed.anonymisation} />
            <UnavailableRow id="adv-soft-delete" label="Soft Delete Retention (days)" reason={managed.softDeleteRetention} />

            <button
                type="button"
                className="sys-button sys-button-primary sys-adv-save"
                disabled={!dirty || saving}
                onClick={onSave}
            >
                {saving ? <Spinner size={14} /> : <Save size={14} aria-hidden="true" />}
                Save Governance Settings
            </button>

            <div className="sys-adv-actions">
                <a className="sys-button sys-sec-small-button" href={routes.complianceExport}>
                    <Download size={13} aria-hidden="true" />
                    Compliance Export
                </a>
                <a className="sys-button sys-sec-small-button" href={routes.eventsIndex}>
                    <Eye size={13} aria-hidden="true" />
                    View Audit Trails
                </a>
            </div>
        </AdvCard>
    );
}

export function ImportExportCard({ managed, pending, onImport, onDiagnostics, routes }) {
    return (
        <AdvCard icon={Upload} number={8} title="Import / Export & System Utilities" labelId="sys-adv-util-title">
            <ValueRow
                id="adv-export-format"
                label="Data Export Format"
                value="JSON"
                hint="Settings exports use a versioned JSON document. Other formats are not configured."
            />
            <LockedRow
                id="adv-import-validation"
                label="Bulk Import Validation"
                state
                stateLabel="Always enforced"
                reason="Every import is validated and previewed as a dry run before anything is written."
            />
            <UnavailableRow
                id="adv-safe-migration"
                label="Safe Migration Mode"
                reason="Database migrations run from the General tab with a confirmation and cannot be uploaded from the browser."
            />

            <ul className="sys-adv-utilities">
                <li>
                    <a className="sys-adv-utility" href={routes.settingsExport}>
                        <Download size={14} aria-hidden="true" />
                        <span>Export Settings</span>
                        <em>Non-secret advanced settings as JSON</em>
                    </a>
                </li>
                <li>
                    <button type="button" className="sys-adv-utility" onClick={onImport}>
                        <Upload size={14} aria-hidden="true" />
                        <span>Import Settings</span>
                        <em>Validated dry-run preview before applying</em>
                    </button>
                </li>
                <li>
                    <button type="button" className="sys-adv-utility" onClick={onDiagnostics} disabled={pending.diagnostics}>
                        {pending.diagnostics ? <Spinner size={14} /> : <Wrench size={14} aria-hidden="true" />}
                        <span>Run Diagnostics</span>
                        <em>Live checks on database, cache, queue, backups</em>
                    </button>
                </li>
                <li>
                    <a className="sys-adv-utility" href={routes.snapshot}>
                        <HardDriveDownload size={14} aria-hidden="true" />
                        <span>Download System Snapshot</span>
                        <em>Redacted troubleshooting package — no secrets</em>
                    </a>
                </li>
            </ul>
        </AdvCard>
    );
}
