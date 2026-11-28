import React from 'react';
import RegistrationWaitlistButton from '../../../registration-waitlist/RegistrationWaitlistButton';
import {
    CalendarClock,
    DatabaseBackup,
    ExternalLink,
    Eye,
    EyeOff,
    KeyRound,
    ListChecks,
    Megaphone,
    MonitorSmartphone,
    Play,
    RefreshCw,
    Send,
    ShieldCheck,
    UserPlus,
    Wrench,
} from 'lucide-react';
import { Badge, FieldError, Spinner, fieldErrors } from '../ui.jsx';
import {
    InfoHint,
    LockedRow,
    NumberRow,
    SecurityCard,
    TextRow,
    ToggleRow,
    UnavailableRow,
} from '../security/securityPrimitives.jsx';

/**
 * Controls card: live mode switches, retry header, bypass token.
 */
export function MaintenanceControlsCard({
    form,
    ops,
    pending,
    errors,
    managed,
    routes,
    setField,
    onMaintenanceToggle,
    onReadOnlyToggle,
    onRotateToken,
    onSaveControls,
    saving,
}) {
    return (
        <SecurityCard
            icon={Wrench}
            title="Maintenance Controls"
            labelId="sys-mnt-controls-title"
            action={(
                <Badge tone={ops.maintenance ? 'amber' : 'green'}>
                    {ops.maintenance ? 'In Maintenance' : 'Site Live'}
                </Badge>
            )}
        >
            <div className="sys-sec-row">
                <span className="sys-sec-row-label" id="sys-mnt-mode-label">
                    Enable Maintenance Mode
                    <InfoHint text="Puts the whole public platform behind the maintenance page. Sign-in pages, kiosks and payment webhooks keep working." />
                </span>
                <span className="sys-toggle-control">
                    {pending.maintenance ? <Spinner size={13} /> : null}
                    <SwitchOnly
                        checked={ops.maintenance}
                        disabled={pending.maintenance}
                        labelledBy="sys-mnt-mode-label"
                        onChange={onMaintenanceToggle}
                    />
                </span>
            </div>

            <div className="sys-sec-row">
                <span className="sys-sec-row-label" id="sys-mnt-readonly-label">
                    Read-Only Mode
                    <InfoHint text="Users can browse but the server refuses changes from anyone who is not a software admin." />
                </span>
                <span className="sys-toggle-control">
                    {pending.readOnly ? <Spinner size={13} /> : null}
                    <SwitchOnly
                        checked={ops.read_only}
                        disabled={pending.readOnly}
                        labelledBy="sys-mnt-readonly-label"
                        onChange={onReadOnlyToggle}
                    />
                </span>
            </div>

            <LockedRow
                id="sys-mnt-admin-access"
                label="Admin Access During Maintenance"
                state
                stateLabel="Always on"
                reason={managed.admin_access?.reason || ''}
            />

            <ToggleRow
                id="sys-mnt-allow-ips"
                label="Allow Whitelisted IP Access"
                hint="Requests from the allowed IPs in Access & Safety can browse normally during maintenance."
                checked={form.allow_ips}
                onChange={(next) => setField('allow_ips', next)}
            />

            <NumberRow
                id="sys-mnt-retry-after"
                label="Retry-After Seconds"
                hint="Sent as the Retry-After header on the 503 maintenance response."
                value={form.retry_after_seconds}
                min={30}
                max={86400}
                errors={errors}
                name="retry_after_seconds"
                onChange={(next) => setField('retry_after_seconds', next)}
            />

            <div className="sys-sec-field">
                <span className="sys-sec-row-label">
                    Maintenance Bypass Token
                    <InfoHint text="Open any page with ?maintenance_token=<token> to browse during maintenance without signing in. Useful for testers." />
                </span>
                <div className="sys-mnt-token-row">
                    <code className="sys-mnt-token-value">
                        {ops.bypass_token_set ? '••••••••••••••••' : 'No token set'}
                    </code>
                    <button
                        type="button"
                        className="sys-button sys-sec-small-button"
                        onClick={onRotateToken}
                        disabled={pending.rotateToken}
                    >
                        {pending.rotateToken ? <Spinner size={12} /> : <RefreshCw size={13} aria-hidden="true" />}
                        {ops.bypass_token_set ? 'Rotate' : 'Generate'}
                    </button>
                </div>
            </div>

            <div className="sys-mnt-card-buttons">
                <a className="sys-button" href={routes.preview} target="_blank" rel="noopener noreferrer">
                    <Eye size={14} aria-hidden="true" />
                    Preview Maintenance Page
                </a>
                <button
                    type="button"
                    className="sys-button sys-button-primary"
                    onClick={onSaveControls}
                    disabled={saving}
                >
                    {saving ? <Spinner size={13} /> : <Play size={14} aria-hidden="true" />}
                    Apply Now
                </button>
            </div>
        </SecurityCard>
    );
}

/**
 * Public signups card: open or close self-signup from the marketing site.
 */
export function PublicSignupsCard({ form, errors, setField, onSave, saving }) {
    const open = Boolean(form.signups_enabled);
    const message = form.signups_closed_message.trim() || 'Registration will reopen soon';

    return (
        <SecurityCard
            icon={UserPlus}
            title="Public Signups"
            labelId="sys-mnt-signups-title"
            action={(
                <>
                    <Badge tone={open ? 'green' : 'amber'}>{open ? 'Open' : 'Closed'}</Badge>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onSave} disabled={saving}>
                        {saving ? <Spinner size={12} /> : null}
                        Save
                    </button>
                </>
            )}
        >
            <ToggleRow
                id="sys-mnt-signups-enabled"
                label="Accept new gym signups"
                hint="Off closes /register and turns the trial buttons on the website into buttons that open the registration waitlist form. Gyms already signed up are not affected."
                checked={open}
                onChange={(next) => setField('signups_enabled', next)}
            />

            <TextRow
                id="sys-mnt-signups-message"
                label="Message while closed"
                hint="Shown as the label on the waitlist buttons, so keep it short."
                value={form.signups_closed_message}
                placeholder="Registration will reopen soon"
                errors={errors}
                name="signups_closed_message"
                onChange={(next) => setField('signups_closed_message', next)}
            />

            {open ? null : (
                <div className="sys-mnt-preview" aria-label="Closed signup message preview">
                    <span className="sys-mnt-preview-tag">Visitors See</span>
                    <RegistrationWaitlistButton disabled>{message}</RegistrationWaitlistButton>
                </div>
            )}
        </SecurityCard>
    );
}

/**
 * Scheduling card: window dates, timezone, recurrence, note.
 */
export function SchedulingCard({ form, errors, timezones, setField, onSave, saving }) {
    return (
        <SecurityCard icon={CalendarClock} title="Scheduling" labelId="sys-mnt-schedule-title">
            <ToggleRow
                id="sys-mnt-schedule-enabled"
                label="Enable Scheduled Maintenance"
                hint="Maintenance mode turns on at the start time and (with auto-disable) off at the end time. Checked every minute."
                checked={form.schedule_enabled}
                onChange={(next) => setField('schedule_enabled', next)}
            />

            <div className="sys-mnt-field-grid">
                <DateTimeField
                    id="sys-mnt-start-date"
                    label="Start Date"
                    type="date"
                    value={form.schedule_start_date}
                    errors={errors}
                    name="schedule_start_date"
                    onChange={(next) => setField('schedule_start_date', next)}
                />
                <DateTimeField
                    id="sys-mnt-start-time"
                    label="Start Time"
                    type="time"
                    value={form.schedule_start_time}
                    errors={errors}
                    name="schedule_start_time"
                    onChange={(next) => setField('schedule_start_time', next)}
                />
                <DateTimeField
                    id="sys-mnt-end-date"
                    label="End Date"
                    type="date"
                    value={form.schedule_end_date}
                    errors={errors}
                    name="schedule_end_date"
                    onChange={(next) => setField('schedule_end_date', next)}
                />
                <DateTimeField
                    id="sys-mnt-end-time"
                    label="End Time"
                    type="time"
                    value={form.schedule_end_time}
                    errors={errors}
                    name="schedule_end_time"
                    onChange={(next) => setField('schedule_end_time', next)}
                />
            </div>

            <div className="sys-mnt-field-grid">
                <SelectField
                    id="sys-mnt-timezone"
                    label="Timezone"
                    value={form.schedule_timezone}
                    options={timezones.map((tz) => ({ value: tz, label: tz }))}
                    onChange={(next) => setField('schedule_timezone', next)}
                />
                <SelectField
                    id="sys-mnt-recurrence"
                    label="Recurrence"
                    value={form.schedule_recurrence}
                    options={[
                        { value: 'one_time', label: 'One-time' },
                        { value: 'daily', label: 'Daily' },
                        { value: 'weekly', label: 'Weekly' },
                    ]}
                    onChange={(next) => setField('schedule_recurrence', next)}
                />
            </div>

            <ToggleRow
                id="sys-mnt-auto-disable"
                label="Auto-disable on completion"
                hint="Maintenance mode turns off automatically when the window ends."
                checked={form.schedule_auto_disable}
                onChange={(next) => setField('schedule_auto_disable', next)}
            />

            <TextRow
                id="sys-mnt-schedule-note"
                label="Maintenance Window Note (optional)"
                value={form.schedule_note}
                placeholder="e.g. Database optimisations and system updates"
                errors={errors}
                name="schedule_note"
                onChange={(next) => setField('schedule_note', next)}
            />

            <div className="sys-mnt-card-buttons">
                <button
                    type="button"
                    className="sys-button sys-button-primary sys-mnt-button-full"
                    onClick={onSave}
                    disabled={saving}
                >
                    {saving ? <Spinner size={13} /> : <CalendarClock size={14} aria-hidden="true" />}
                    Save Schedule
                </button>
            </div>
        </SecurityCard>
    );
}

/**
 * Visitor experience card: public maintenance page copy + live preview.
 */
export function VisitorExperienceCard({ form, errors, routes, setField, onSave, saving }) {
    return (
        <SecurityCard
            icon={MonitorSmartphone}
            title="Visitor Experience"
            labelId="sys-mnt-visitor-title"
            action={(
                <button type="button" className="sys-button sys-sec-small-button" onClick={onSave} disabled={saving}>
                    {saving ? <Spinner size={12} /> : null}
                    Save
                </button>
            )}
        >
            <TextRow
                id="sys-mnt-page-title"
                label="Maintenance Page Title"
                value={form.page_title}
                errors={errors}
                name="page_title"
                onChange={(next) => setField('page_title', next)}
            />
            <TextRow
                id="sys-mnt-page-headline"
                label="Headline"
                value={form.page_headline}
                errors={errors}
                name="page_headline"
                onChange={(next) => setField('page_headline', next)}
            />

            <div className={`sys-sec-field ${fieldErrors(errors, 'page_message').length > 0 ? 'has-error' : ''}`}>
                <label className="sys-sec-row-label" htmlFor="sys-mnt-page-message">Message</label>
                <textarea
                    id="sys-mnt-page-message"
                    className="sys-sec-textarea"
                    rows={3}
                    value={form.page_message}
                    onChange={(event) => setField('page_message', event.target.value)}
                />
                <FieldError errors={errors} name="page_message" id="sys-mnt-page-message-error" />
            </div>

            <TextRow
                id="sys-mnt-support-email"
                label="Support Email"
                type="email"
                value={form.page_support_email}
                placeholder="support@example.com"
                errors={errors}
                name="page_support_email"
                onChange={(next) => setField('page_support_email', next)}
            />
            <TextRow
                id="sys-mnt-status-url"
                label="Status Page URL"
                value={form.page_status_url}
                placeholder="https://status.example.com"
                errors={errors}
                name="page_status_url"
                onChange={(next) => setField('page_status_url', next)}
            />

            <ToggleRow
                id="sys-mnt-show-eta"
                label="Show estimated return time"
                hint="Shown when a scheduled window provides an end time."
                checked={form.page_show_eta}
                onChange={(next) => setField('page_show_eta', next)}
            />
            <ToggleRow
                id="sys-mnt-show-branding"
                label="Show branding / logo"
                checked={form.page_show_branding}
                onChange={(next) => setField('page_show_branding', next)}
            />

            <div className="sys-mnt-preview" aria-label="Maintenance page preview">
                <span className="sys-mnt-preview-tag">Public Page Preview</span>
                <span className="sys-mnt-preview-icon"><Wrench size={16} aria-hidden="true" /></span>
                <strong>{form.page_title || 'Maintenance page title'}</strong>
                <span className="sys-mnt-preview-headline">{form.page_headline}</span>
                <p>{form.page_message}</p>
                {form.page_show_eta ? (
                    <small>Estimated return is shown when a window is scheduled.</small>
                ) : null}
            </div>

            <a className="sys-sec-link" href={routes.preview} target="_blank" rel="noopener noreferrer">
                Preview public page <ExternalLink size={12} aria-hidden="true" />
            </a>
        </SecurityCard>
    );
}

/**
 * Operations & recovery card: preparation steps + backup/preflight actions.
 */
export function OperationsRecoveryCard({ form, managed, pending, setOpsField, onPreflight, onBackup }) {
    const rows = [
        ['ops_backup_before', 'Create backup before maintenance', 'Runs the registry backup when a scheduled window starts.'],
        ['ops_pause_queue', 'Pause queue workers', 'Holds queued jobs while the window runs; resumed at the end.'],
        ['ops_drain_queue', 'Drain queue before downtime', 'Processes waiting jobs (up to 4 minutes) before entering maintenance.'],
        ['ops_run_migrations', 'Run database migrations', 'Runs outstanding migrations when the window starts.'],
        ['ops_clear_app_cache', 'Clear application cache', 'Flushes the application cache when the window starts.'],
        ['ops_clear_config_cache', 'Clear config cache', 'Clears cached config and compiled views when the window starts.'],
        ['ops_health_check_after', 'Health check after maintenance', 'Runs the health checks when the window ends and records the result.'],
    ];

    return (
        <SecurityCard icon={DatabaseBackup} title="Operations & Recovery" labelId="sys-mnt-ops-title">
            {rows.map(([name, label, hint]) => (
                <ToggleRow
                    key={name}
                    id={`sys-mnt-${name}`}
                    label={label}
                    hint={hint}
                    checked={form[name]}
                    onChange={(next) => setOpsField(name, next)}
                />
            ))}

            <UnavailableRow
                id="sys-mnt-disable-scheduler"
                label="Disable scheduler / cron"
                reason={managed.disable_scheduler?.reason || ''}
            />
            <UnavailableRow
                id="sys-mnt-rebuild-assets"
                label="Rebuild frontend assets"
                reason={managed.rebuild_assets?.reason || ''}
            />

            <div className="sys-mnt-card-buttons">
                <button type="button" className="sys-button" onClick={onPreflight} disabled={pending.preflight}>
                    {pending.preflight ? <Spinner size={13} /> : <ListChecks size={14} aria-hidden="true" />}
                    Run Preflight Check
                </button>
                <button
                    type="button"
                    className="sys-button sys-button-primary"
                    onClick={onBackup}
                    disabled={pending.backup}
                >
                    {pending.backup ? <Spinner size={13} /> : <DatabaseBackup size={14} aria-hidden="true" />}
                    Create Backup
                </button>
            </div>
        </SecurityCard>
    );
}

/**
 * Notifications card: audiences, lead time, subject/message templates.
 */
export function NotificationsCard({ form, errors, managed, pending, setField, onSave, onSendTest, saving }) {
    return (
        <SecurityCard icon={Megaphone} title="Notifications & Communication" labelId="sys-mnt-notify-title">
            <ToggleRow
                id="sys-mnt-notify-admins"
                label="Email Admins"
                hint="Emails every software admin before a scheduled window."
                checked={form.notify_email_admins}
                onChange={(next) => setField('notify_email_admins', next)}
            />
            <ToggleRow
                id="sys-mnt-notify-owners"
                label="Email Gym Owners"
                hint="Emails every gym owner account before a scheduled window."
                checked={form.notify_email_gym_owners}
                onChange={(next) => setField('notify_email_gym_owners', next)}
            />
            <UnavailableRow
                id="sys-mnt-notify-sms"
                label="SMS Critical Contacts"
                reason={managed.notify_sms?.reason || ''}
            />
            <UnavailableRow
                id="sys-mnt-notify-inapp"
                label="In-App Notification"
                reason={managed.notify_in_app?.reason || ''}
            />
            <UnavailableRow
                id="sys-mnt-notify-status"
                label="Status Page Notice"
                reason={managed.notify_status_page?.reason || ''}
            />

            <NumberRow
                id="sys-mnt-notify-lead"
                label="Notify X minutes before window"
                hint="0 turns the advance notice off."
                value={form.notify_lead_minutes}
                min={0}
                max={10080}
                errors={errors}
                name="notify_lead_minutes"
                onChange={(next) => setField('notify_lead_minutes', next)}
            />

            <TextRow
                id="sys-mnt-notify-subject"
                label="Notification Subject"
                value={form.notify_subject}
                errors={errors}
                name="notify_subject"
                onChange={(next) => setField('notify_subject', next)}
            />

            <div className={`sys-sec-field ${fieldErrors(errors, 'notify_message').length > 0 ? 'has-error' : ''}`}>
                <label className="sys-sec-row-label" htmlFor="sys-mnt-notify-message">
                    Notification Message
                    <InfoHint text="Placeholders {date}, {start_time}, {end_time} and {timezone} are filled from the scheduled window." />
                </label>
                <textarea
                    id="sys-mnt-notify-message"
                    className="sys-sec-textarea"
                    rows={3}
                    value={form.notify_message}
                    onChange={(event) => setField('notify_message', event.target.value)}
                />
                <FieldError errors={errors} name="notify_message" id="sys-mnt-notify-message-error" />
            </div>

            <div className="sys-mnt-card-buttons">
                <button type="button" className="sys-button" onClick={onSendTest} disabled={pending.testNotice}>
                    {pending.testNotice ? <Spinner size={13} /> : <Send size={14} aria-hidden="true" />}
                    Send Test Notice
                </button>
                <button
                    type="button"
                    className="sys-button sys-button-primary"
                    onClick={onSave}
                    disabled={saving}
                >
                    {saving ? <Spinner size={13} /> : null}
                    Save Notification Settings
                </button>
            </div>
        </SecurityCard>
    );
}

/**
 * Access & safety card: allowed IPs, confirmation phrase, auto-logout.
 */
export function AccessSafetyCard({ form, errors, managed, overview, routes, setField, setSafetyField, onSaveAccess, saving }) {
    return (
        <SecurityCard
            icon={ShieldCheck}
            title="Access & Safety"
            labelId="sys-mnt-access-title"
            action={(
                <button type="button" className="sys-button sys-sec-small-button" onClick={onSaveAccess} disabled={saving}>
                    {saving ? <Spinner size={12} /> : null}
                    Save
                </button>
            )}
        >
            <div className={`sys-sec-field ${fieldErrors(errors, 'allowed_ips').length > 0 ? 'has-error' : ''}`}>
                <label className="sys-sec-row-label" htmlFor="sys-mnt-allowed-ips">
                    Allowed IPs (one per line)
                    <InfoHint text="These IPs can browse normally during maintenance when Allow Whitelisted IP Access is on." />
                </label>
                <textarea
                    id="sys-mnt-allowed-ips"
                    className="sys-sec-textarea is-mono"
                    rows={3}
                    spellCheck="false"
                    value={form.allowed_ips}
                    placeholder={'203.0.113.10\n198.51.100.0/24'}
                    onChange={(event) => setField('allowed_ips', event.target.value)}
                />
                <FieldError errors={errors} name="allowed_ips" id="sys-mnt-allowed-ips-error" />
            </div>

            <div className="sys-sec-field">
                <span className="sys-sec-row-label">
                    Trusted Admin Roles
                    <InfoHint text={managed.trusted_roles?.reason || ''} />
                </span>
                <div className="sys-mnt-chips">
                    {(managed.trusted_roles?.values || []).map((role) => (
                        <span key={role} className="sys-mnt-chip">{role}</span>
                    ))}
                </div>
            </div>

            <ToggleRow
                id="sys-mnt-confirm-phrase"
                label="Require confirmation phrase for critical actions"
                hint="Force Enter Maintenance asks you to type MAINTENANCE before it runs."
                checked={form.require_confirm_phrase}
                onChange={(next) => setSafetyField('require_confirm_phrase', next)}
            />
            <ToggleRow
                id="sys-mnt-auto-logout"
                label="Auto-logout standard users"
                hint="Signs out every non-admin session when maintenance mode turns on."
                checked={form.auto_logout_users}
                onChange={(next) => setSafetyField('auto_logout_users', next)}
            />
            <UnavailableRow
                id="sys-mnt-block-jobs"
                label="Block background jobs for tenant actions"
                reason={managed.block_tenant_jobs?.reason || ''}
            />
            <LockedRow
                id="sys-mnt-audit"
                label="Audit all maintenance actions"
                state
                stateLabel="Always on"
                reason={managed.audit_actions?.reason || ''}
            />

            <div className={`sys-mnt-rollback-note ${overview.lastBackupAt ? 'is-ok' : 'is-warn'}`}>
                <KeyRound size={13} aria-hidden="true" />
                {overview.lastBackupAt
                    ? 'Emergency rollback available — a registry backup exists.'
                    : 'No rollback point yet — create a backup first.'}
            </div>

            <a className="sys-sec-link" href={routes.eventsIndex}>View all maintenance logs →</a>
        </SecurityCard>
    );
}

function DateTimeField({ id, label, type, value, errors, name, onChange }) {
    const hasError = fieldErrors(errors, name).length > 0;

    return (
        <div className={`sys-sec-field ${hasError ? 'has-error' : ''}`}>
            <label className="sys-sec-row-label" htmlFor={id}>{label}</label>
            <input
                id={id}
                type={type}
                className="sys-sec-input"
                value={value}
                aria-invalid={hasError || undefined}
                aria-describedby={hasError ? `${id}-error` : undefined}
                onChange={(event) => onChange(event.target.value)}
            />
            {hasError ? <FieldError errors={errors} name={name} id={`${id}-error`} /> : null}
        </div>
    );
}

function SelectField({ id, label, value, options, onChange }) {
    return (
        <div className="sys-sec-field">
            <label className="sys-sec-row-label" htmlFor={id}>{label}</label>
            <select
                id={id}
                className="sys-sec-input sys-mnt-select"
                value={value}
                onChange={(event) => onChange(event.target.value)}
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
        </div>
    );
}

function SwitchOnly({ checked, disabled, labelledBy, onChange }) {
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
