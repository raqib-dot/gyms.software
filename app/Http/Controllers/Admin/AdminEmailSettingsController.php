<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\EmailSuppression;
use App\Models\Setting;
use App\Services\EmailAuthenticationService;
use App\Services\EmailNotificationSettingsService;
use App\Services\EmailTemplateCatalog;
use App\Services\MailQueueStatsService;
use App\Services\SmtpConnectionTester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Email tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Follows the Localization tab convention: every editable control maps
 * to a real runtime capability, metrics come from the email_logs and
 * queue tables, and controls the backend cannot honour are reported
 * honestly in `managed` instead of being rendered as fake toggles.
 */
class AdminEmailSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const SECTIONS = ['provider', 'smtp', 'notifications', 'authentication'];

    public const SMTP_LAST_TEST_SETTING = 'mail.smtp.last_test';

    private const METRICS_WINDOW_DAYS = 30;

    private const SUCCESS_STATUSES = [
        EmailLog::STATUS_SENT,
        EmailLog::STATUS_DELIVERED,
        EmailLog::STATUS_OPENED,
    ];

    private const ATTEMPT_STATUSES = [
        EmailLog::STATUS_SENT,
        EmailLog::STATUS_DELIVERED,
        EmailLog::STATUS_OPENED,
        EmailLog::STATUS_FAILED,
        EmailLog::STATUS_BOUNCED,
    ];

    public const EMAIL_EVENT_KEYS = [
        'system.email_settings_updated',
        'system.email_smtp_tested',
        'system.email_auth_checked',
        'system.email_service_disabled',
        'system.email_service_enabled',
        'system.email_logs_cleared',
        'system.email_settings_reset',
    ];

    /**
     * Setting keys removed by "Reset Email Settings".
     */
    private const RESETTABLE_SETTING_KEYS = [
        'mail_from_address',
        'mail_from_name',
        'mail.platform_mailer',
        'mail.reply_to.address',
        'mail.return_path.enabled',
        'mail.return_path.address',
        'mail.mailers.mailcow.host',
        'mail.mailers.mailcow.port',
        'mail.mailers.mailcow.username',
        'mail.mailers.mailcow.password',
        'mail.mailers.mailcow.scheme',
        'mail.mailers.mailcow.timeout',
        'mail.mailers.mailcow.local_domain',
        'mail.smtp.last_test',
        EmailAuthenticationService::LAST_CHECK_SETTING,
        EmailAuthenticationService::DKIM_SELECTOR_SETTING,
        EmailNotificationSettingsService::OUTBOUND_DISABLED_KEY,
    ];

    public function __construct(
        private readonly EmailNotificationSettingsService $notificationSettings,
        private readonly EmailAuthenticationService $authentication,
        private readonly SmtpConnectionTester $smtpTester,
        private readonly EmailTemplateCatalog $templates,
        private readonly MailQueueStatsService $queueStats,
    ) {
    }

    /**
     * Full payload for the Email tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return array_merge($this->freshState(), [
            'routes' => [
                'update' => route('admin.settings.email.update'),
                'testSmtp' => route('admin.settings.email.test-smtp'),
                'checkAuthentication' => route('admin.settings.email.check-authentication'),
                'templateDetail' => route('admin.settings.email.template'),
                'outbound' => route('admin.settings.email.outbound'),
                'clearLogs' => route('admin.settings.email.logs.clear'),
                'reset' => route('admin.settings.email.reset'),
                'mailHistory' => route('admin.mail-history.index'),
                'mailQueue' => route('admin.mail-queue.index'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ]);
    }

    /**
     * Save one section of the email settings (JSON).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $section = $this->scalarInput($request, 'section');
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['message' => 'Unknown settings section.'], 422);
        }

        $error = match ($section) {
            'provider' => $this->saveProvider($request),
            'smtp' => $this->saveSmtp($request),
            'notifications' => $this->saveNotifications($request),
            'authentication' => $this->saveAuthentication($request),
        };

        if ($error !== null) {
            return $error;
        }

        $this->recordEmailEvent('system.email_settings_updated', $request, ['section' => $section]);

        return response()->json([
            'message' => match ($section) {
                'provider' => 'Email provider settings saved.',
                'smtp' => 'SMTP settings saved. Run Test Connection to confirm they work.',
                'notifications' => 'Email notification settings saved.',
                'authentication' => 'Authentication settings saved.',
            },
            'emailTab' => $this->freshState(),
        ]);
    }

    /**
     * Open a live SMTP connection with the saved settings (JSON).
     */
    public function testSmtp(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $mailer = $this->currentPlatformMailer();
        $result = $this->smtpTester->test($mailer);
        $result['mailer'] = $mailer;
        $result['testedAt'] = now()->toIso8601String();

        Setting::set(self::SMTP_LAST_TEST_SETTING, $result, 'json');
        $this->recordEmailEvent('system.email_smtp_tested', $request, [
            'mailer' => $mailer,
            'ok' => $result['ok'],
        ]);

        return response()->json([
            'message' => $result['message'],
            'ok' => $result['ok'],
            'result' => $result,
            'emailTab' => $this->freshState(),
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Run the SPF/DKIM/DMARC DNS checks now (JSON).
     */
    public function checkAuthentication(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->authentication->check();

        $valid = count(array_filter(
            $result['records'],
            fn (array $record): bool => $record['status'] === 'valid'
        ));

        $this->recordEmailEvent('system.email_auth_checked', $request, [
            'domain' => $result['domain'],
            'valid_records' => $valid,
        ]);

        return response()->json([
            'message' => $result['domain'] === ''
                ? 'Set a from email address first — the checks run against its domain.'
                : "Checked {$result['domain']}: {$valid} of 3 records look valid.",
            'emailTab' => $this->freshState(),
        ]);
    }

    /**
     * Detail of one shipped email template, including its source (JSON).
     */
    public function templateDetail(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $detail = $this->templates->detail($this->scalarInput($request, 'key', ''));
        if ($detail === null) {
            return response()->json(['message' => 'Unknown template.'], 404);
        }

        return response()->json(['template' => $detail]);
    }

    /**
     * Disable or re-enable all outgoing email (JSON).
     */
    public function updateOutbound(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'disabled' => 'required|boolean',
            'confirm_text' => 'nullable|string|max:20',
        ]);

        $disabled = (bool) $validated['disabled'];
        if ($disabled && strtoupper(trim((string) ($validated['confirm_text'] ?? ''))) !== 'DISABLE') {
            return response()->json([
                'message' => 'Type DISABLE to confirm switching off all outgoing email.',
                'errors' => ['confirm_text' => ['Type DISABLE exactly to confirm.']],
            ], 422);
        }

        $this->notificationSettings->setOutboundDisabled($disabled);
        $this->recordEmailEvent($disabled ? 'system.email_service_disabled' : 'system.email_service_enabled', $request);

        return response()->json([
            'message' => $disabled
                ? 'Outgoing email is now disabled. Every send — including password resets — is skipped until you enable it again.'
                : 'Outgoing email is enabled again.',
            'emailTab' => $this->freshState(),
        ]);
    }

    /**
     * Permanently delete all email logs (JSON).
     */
    public function clearLogs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'CLEAR') {
            return response()->json([
                'message' => 'Type CLEAR to confirm deleting all email logs.',
                'errors' => ['confirm_text' => ['Type CLEAR exactly to confirm.']],
            ], 422);
        }

        $deleted = EmailLog::query()->delete();
        $this->recordEmailEvent('system.email_logs_cleared', $request, ['rows_deleted' => $deleted]);

        return response()->json([
            'message' => number_format($deleted).' email log '.Str::plural('entry', $deleted).' permanently deleted.',
            'emailTab' => $this->freshState(),
        ]);
    }

    /**
     * Remove every email setting stored in the database so the values
     * from the server configuration apply again (JSON).
     */
    public function resetSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'RESET') {
            return response()->json([
                'message' => 'Type RESET to confirm resetting the email settings.',
                'errors' => ['confirm_text' => ['Type RESET exactly to confirm.']],
            ], 422);
        }

        foreach (self::RESETTABLE_SETTING_KEYS as $key) {
            Setting::forget($key);
        }

        foreach (array_keys(EmailNotificationSettingsService::CATEGORIES) as $category) {
            Setting::forget(EmailNotificationSettingsService::SETTING_PREFIX.$category);
        }

        $this->finalizeSettingsWrite();
        $this->recordEmailEvent('system.email_settings_reset', $request);

        return response()->json([
            'message' => 'Email settings reset. The values from the server configuration apply again from the next request.',
            'emailTab' => $this->freshState(),
        ]);
    }

    // ------------------------------------------------------------------
    // Section savers
    // ------------------------------------------------------------------

    private function saveProvider(Request $request): ?JsonResponse
    {
        $choices = $this->platformMailerChoices();

        $validated = $request->validate([
            'platform_mailer' => 'required|string|in:'.implode(',', $choices),
            'from_name' => 'nullable|string|max:255',
            'from_email' => 'nullable|email|max:255',
            'reply_to_email' => 'nullable|email|max:255',
            'return_path_enabled' => 'required|boolean',
            'return_path_email' => 'nullable|email|max:255|required_if:return_path_enabled,true',
        ]);

        $fromEmail = trim((string) ($validated['from_email'] ?? ''));
        $fromName = trim((string) ($validated['from_name'] ?? ''));
        $replyTo = trim((string) ($validated['reply_to_email'] ?? ''));
        $returnPathEnabled = (bool) $validated['return_path_enabled'];
        $returnPath = trim((string) ($validated['return_path_email'] ?? ''));
        $mailer = $this->normalizePlatformMailer((string) $validated['platform_mailer']);

        Setting::set('mail_from_address', $fromEmail);
        Setting::set('mail_from_name', $fromName);
        Setting::set('mail.platform_mailer', $mailer);
        Setting::set('mail.reply_to.address', $replyTo);
        Setting::set('mail.return_path.enabled', $returnPathEnabled, 'boolean');
        Setting::set('mail.return_path.address', $returnPath);

        config([
            'mail.from.address' => $fromEmail,
            'mail.from.name' => $fromName,
            'mail.mailers.cluster_relay.admin_mailer' => $mailer,
            'mail.default' => $mailer,
            'mail.reply_to' => $replyTo !== '' ? ['address' => $replyTo, 'name' => null] : null,
            'mail.return_path' => ($returnPathEnabled && $returnPath !== '') ? ['address' => $returnPath, 'name' => null] : null,
        ]);

        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveSmtp(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'host' => 'nullable|string|max:255',
            'port' => 'required|integer|min:1|max:65535',
            'encryption' => 'required|string|in:smtp,smtps',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:5000',
            'password_clear' => 'nullable|boolean',
            'timeout' => 'required|integer|min:1|max:120',
            'ehlo_domain' => 'nullable|string|max:255',
        ]);

        $mailcowConfig = (array) config('mail.mailers.mailcow', []);
        $host = trim((string) ($validated['host'] ?? ''));
        $port = (int) $validated['port'];
        $scheme = (string) $validated['encryption'];
        $username = trim((string) ($validated['username'] ?? ''));
        $timeout = (int) $validated['timeout'];
        $ehloDomain = trim((string) ($validated['ehlo_domain'] ?? ''));

        $password = $this->resolveSecretInput(
            (string) ($validated['password'] ?? ''),
            (string) (Setting::get('mail.mailers.mailcow.password', $mailcowConfig['password'] ?? '') ?? '')
        );
        if ($request->boolean('password_clear')) {
            $password = '';
        }

        Setting::set('mail.mailers.mailcow.host', $host);
        Setting::set('mail.mailers.mailcow.port', $port, 'integer');
        Setting::set('mail.mailers.mailcow.username', $username);
        Setting::set('mail.mailers.mailcow.password', $password, 'encrypted');
        Setting::set('mail.mailers.mailcow.scheme', $scheme);
        Setting::set('mail.mailers.mailcow.timeout', $timeout, 'integer');
        Setting::set('mail.mailers.mailcow.local_domain', $ehloDomain);

        config([
            'mail.mailers.mailcow.host' => $host,
            'mail.mailers.mailcow.port' => $port,
            'mail.mailers.mailcow.username' => $username,
            'mail.mailers.mailcow.password' => $password,
            'mail.mailers.mailcow.scheme' => $scheme,
            'mail.mailers.mailcow.timeout' => $timeout,
            'mail.mailers.mailcow.local_domain' => $ehloDomain,
        ]);

        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveNotifications(Request $request): ?JsonResponse
    {
        $rules = [];
        foreach (array_keys(EmailNotificationSettingsService::CATEGORIES) as $category) {
            $rules[$category] = 'required|boolean';
        }

        $validated = $request->validate($rules);

        foreach ($validated as $category => $enabled) {
            $this->notificationSettings->setEnabled((string) $category, (bool) $enabled);
        }

        return null;
    }

    private function saveAuthentication(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'dkim_selector' => 'required|string|max:100|regex:/^[A-Za-z0-9._-]+$/',
        ]);

        Setting::set(EmailAuthenticationService::DKIM_SELECTOR_SETTING, trim((string) $validated['dkim_selector']));

        return null;
    }

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        return [
            'overview' => $this->overview(),
            'provider' => $this->providerSettings(),
            'smtp' => $this->smtpSettings(),
            'authentication' => $this->authenticationState(),
            'templates' => $this->templates->all(),
            'notifications' => $this->notificationSettings->states(),
            'outboundDisabled' => $this->notificationSettings->outboundDisabled(),
            'health' => $this->healthReport(),
            'activity' => $this->recentActivity(4),
            'queue' => $this->queueSummary(),
            'events' => $this->recentEmailEvents(4),
            'managed' => $this->managedStates(),
        ];
    }

    private function currentPlatformMailer(): string
    {
        return $this->normalizePlatformMailer(
            (string) Setting::get('mail.platform_mailer', $this->defaultPlatformMailer())
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(): array
    {
        $counts = $this->statusCounts();
        $attempts = $this->sumStatuses($counts, self::ATTEMPT_STATUSES);
        $successful = $this->sumStatuses($counts, self::SUCCESS_STATUSES);
        $bounced = (int) ($counts[EmailLog::STATUS_BOUNCED] ?? 0);

        $complaints = 0;
        try {
            if (Schema::hasTable('email_suppressions')) {
                $complaints = EmailSuppression::query()
                    ->where('reason', EmailSuppression::REASON_COMPLAINT)
                    ->where('suppressed_at', '>=', now()->subDays(self::METRICS_WINDOW_DAYS))
                    ->count();
            }
        } catch (\Throwable) {
            $complaints = 0;
        }

        [$status, $statusDetail] = $this->serviceStatus();

        return [
            'serviceStatus' => $status,
            'serviceDetail' => $statusDetail,
            'emailsSent' => $successful,
            'deliveryRate' => $attempts > 0 ? round($successful / $attempts * 100, 1) : null,
            'bounceRate' => $attempts > 0 ? round($bounced / $attempts * 100, 1) : null,
            'spamComplaints' => $complaints,
            'windowDays' => self::METRICS_WINDOW_DAYS,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function serviceStatus(): array
    {
        if ($this->notificationSettings->outboundDisabled()) {
            return ['disabled', 'Outgoing email is switched off from the Danger Zone.'];
        }

        $mailer = $this->currentPlatformMailer();
        if (in_array($mailer, ['log', 'array'], true)) {
            return ['test', "The \"{$mailer}\" mailer is active — email is captured, not delivered."];
        }

        $config = (array) config("mail.mailers.{$mailer}", []);
        if (($config['transport'] ?? '') === 'smtp' && trim((string) ($config['host'] ?? '')) === '') {
            return ['incomplete', 'No SMTP host is configured yet.'];
        }

        return ['active', 'Outgoing email is enabled.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function providerSettings(): array
    {
        $labels = [
            'mailcow' => 'Mailcow SMTP',
            'smtp' => 'Server SMTP (.env)',
            'sendmail' => 'Sendmail',
            'postmark' => 'Postmark API',
            'resend' => 'Resend API',
            'log' => 'Log only (testing)',
            'array' => 'In-memory (testing)',
        ];

        $choices = [];
        foreach ($this->platformMailerChoices() as $mailer) {
            $choices[] = [
                'value' => $mailer,
                'label' => $labels[$mailer] ?? ucfirst($mailer),
                'transport' => (string) config("mail.mailers.{$mailer}.transport", $mailer),
            ];
        }

        return [
            'platform_mailer' => $this->currentPlatformMailer(),
            'choices' => $choices,
            'from_name' => (string) Setting::get('mail_from_name', config('mail.from.name', '')),
            'from_email' => (string) Setting::get('mail_from_address', config('mail.from.address', '')),
            'reply_to_email' => (string) Setting::get('mail.reply_to.address', ''),
            'return_path_enabled' => filter_var(Setting::get('mail.return_path.enabled', false), FILTER_VALIDATE_BOOLEAN),
            'return_path_email' => (string) Setting::get('mail.return_path.address', ''),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function smtpSettings(): array
    {
        $mailer = $this->currentPlatformMailer();
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        $mailcowConfig = (array) config('mail.mailers.mailcow', []);

        $lastTest = Setting::get(self::SMTP_LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }

        return [
            'active_mailer' => $mailer,
            'active_transport' => $transport,
            // Only the mailcow mailer is editable here; the plain "smtp"
            // mailer reads its values from .env.
            'editable' => $mailer === 'mailcow' || in_array('mailcow', $this->platformMailerChoices(), true),
            'host' => (string) Setting::get('mail.mailers.mailcow.host', $mailcowConfig['host'] ?? ''),
            'port' => (int) Setting::get('mail.mailers.mailcow.port', $mailcowConfig['port'] ?? 587),
            'encryption' => (string) Setting::get('mail.mailers.mailcow.scheme', $mailcowConfig['scheme'] ?? 'smtp') ?: 'smtp',
            'username' => (string) Setting::get('mail.mailers.mailcow.username', $mailcowConfig['username'] ?? ''),
            'password_set' => trim((string) (Setting::get('mail.mailers.mailcow.password', $mailcowConfig['password'] ?? '') ?? '')) !== '',
            'timeout' => (int) Setting::get('mail.mailers.mailcow.timeout', $mailcowConfig['timeout'] ?? 60),
            'ehlo_domain' => (string) Setting::get('mail.mailers.mailcow.local_domain', $mailcowConfig['local_domain'] ?? ''),
            'env_host' => $mailer === 'smtp' ? (string) config('mail.mailers.smtp.host', '') : null,
            'env_port' => $mailer === 'smtp' ? (int) config('mail.mailers.smtp.port', 0) : null,
            'lastTest' => is_array($lastTest) ? $lastTest : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function authenticationState(): array
    {
        return [
            'domain' => $this->authentication->fromDomain(),
            'dkim_selector' => $this->authentication->dkimSelector(),
            'lastCheck' => $this->authentication->lastCheck(),
        ];
    }

    /**
     * Health report computed from stored data only — the live network
     * checks run from their own endpoints, never on page load.
     *
     * @return array<string, mixed>
     */
    private function healthReport(): array
    {
        $counts = $this->statusCounts();
        $attempts = $this->sumStatuses($counts, self::ATTEMPT_STATUSES);
        $failed = (int) ($counts[EmailLog::STATUS_FAILED] ?? 0);
        $bounced = (int) ($counts[EmailLog::STATUS_BOUNCED] ?? 0);

        $checks = [];

        $mailer = $this->currentPlatformMailer();
        $mailerConfig = (array) config("mail.mailers.{$mailer}", []);
        $smtpTransport = ($mailerConfig['transport'] ?? '') === 'smtp';
        $hostConfigured = trim((string) ($mailerConfig['host'] ?? '')) !== '';
        $checks[] = [
            'key' => 'mailer',
            'label' => 'Mailer configured',
            'status' => (! $smtpTransport || $hostConfigured) ? 'pass' : 'fail',
            'detail' => $smtpTransport && ! $hostConfigured
                ? 'The active mailer has no SMTP host.'
                : 'Active mailer: '.$mailer.'.',
        ];

        $lastTest = Setting::get(self::SMTP_LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }
        $checks[] = [
            'key' => 'smtp_connection',
            'label' => 'SMTP connection',
            'status' => ! is_array($lastTest) ? 'unknown' : (($lastTest['ok'] ?? false) ? 'pass' : 'fail'),
            'detail' => is_array($lastTest)
                ? (string) ($lastTest['message'] ?? '')
                : 'Not tested yet — run Test Connection.',
        ];

        $lastAuthCheck = $this->authentication->lastCheck();
        foreach (['spf' => 'SPF record', 'dkim' => 'DKIM signature', 'dmarc' => 'DMARC policy'] as $key => $label) {
            $record = $lastAuthCheck['records'][$key] ?? null;
            $checks[] = [
                'key' => $key,
                'label' => $label,
                'status' => match ($record['status'] ?? 'unknown') {
                    'valid' => 'pass',
                    'missing' => 'fail',
                    'error' => 'warn',
                    default => 'unknown',
                },
                'detail' => $record === null
                    ? 'Not checked yet — run Check Authentication.'
                    : (string) ($record['detail'] ?? ''),
            ];
        }

        $bounceRate = $attempts > 0 ? $bounced / $attempts * 100 : null;
        $checks[] = [
            'key' => 'bounce_rate',
            'label' => 'Bounce rate',
            'status' => $bounceRate === null ? 'unknown' : ($bounceRate < 2 ? 'pass' : ($bounceRate < 5 ? 'warn' : 'fail')),
            'detail' => $bounceRate === null
                ? 'No sends in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : round($bounceRate, 1).'% of the last '.self::METRICS_WINDOW_DAYS.' days\' sends bounced.',
        ];

        $failureRate = $attempts > 0 ? $failed / $attempts * 100 : null;
        $checks[] = [
            'key' => 'failure_rate',
            'label' => 'Send failures',
            'status' => $failureRate === null ? 'unknown' : ($failureRate < 2 ? 'pass' : ($failureRate < 10 ? 'warn' : 'fail')),
            'detail' => $failureRate === null
                ? 'No sends in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : round($failureRate, 1).'% of sends failed in the last '.self::METRICS_WINDOW_DAYS.' days.',
        ];

        $queueCounts = $this->queueStats->counts();
        $checks[] = [
            'key' => 'queue_failed',
            'label' => 'Failed queue jobs',
            'status' => $queueCounts['failed'] === 0 ? 'pass' : 'warn',
            'detail' => $queueCounts['failed'] === 0
                ? 'No failed mail jobs in the queue.'
                : $queueCounts['failed'].' failed mail '.Str::plural('job', $queueCounts['failed']).' in the queue.',
        ];

        $suppressed = 0;
        try {
            if (Schema::hasTable('email_suppressions')) {
                $suppressed = EmailSuppression::query()
                    ->whereIn('reason', [EmailSuppression::REASON_BOUNCE, EmailSuppression::REASON_COMPLAINT])
                    ->where('suppressed_at', '>=', now()->subDays(self::METRICS_WINDOW_DAYS))
                    ->count();
            }
        } catch (\Throwable) {
            $suppressed = 0;
        }
        $checks[] = [
            'key' => 'suppressions',
            'label' => 'Suppression list',
            'status' => $suppressed === 0 ? 'pass' : 'warn',
            'detail' => $suppressed === 0
                ? 'No new bounce or complaint suppressions in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : $suppressed.' address'.($suppressed === 1 ? '' : 'es').' suppressed in the last '.self::METRICS_WINDOW_DAYS.' days.',
        ];

        // Checks that have not run yet score half credit, so a setup that
        // was never tested cannot show as "Excellent".
        $points = 0.0;
        foreach ($checks as $check) {
            $points += match ($check['status']) {
                'pass' => 1.0,
                'warn', 'unknown' => 0.5,
                default => 0.0,
            };
        }
        $score = count($checks) > 0 ? (int) round($points / count($checks) * 100) : null;

        return [
            'score' => $score,
            'level' => $score === null ? '' : ($score >= 90 ? 'Excellent' : ($score >= 75 ? 'Good' : ($score >= 50 ? 'Fair' : 'Poor'))),
            'checks' => $checks,
            'computedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(int $limit): array
    {
        try {
            if (! Schema::hasTable('email_logs')) {
                return [];
            }

            return EmailLog::query()
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(fn (EmailLog $log): array => [
                    'id' => (int) $log->id,
                    'title' => (string) ($log->subject ?: Str::headline((string) $log->email_type)),
                    'detail' => (string) $log->recipient_email,
                    'status' => (string) $log->status,
                    'severity' => match ($log->status) {
                        EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED => 'danger',
                        EmailLog::STATUS_PENDING => 'warning',
                        default => 'ok',
                    },
                    'createdAt' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function queueSummary(): array
    {
        $counts = $this->queueStats->counts();

        $sentLastHour = 0;
        $failedLastHour = 0;
        try {
            if (Schema::hasTable('email_logs')) {
                $sentLastHour = EmailLog::query()
                    ->whereIn('status', self::SUCCESS_STATUSES)
                    ->where('sent_at', '>=', now()->subHour())
                    ->count();
                $failedLastHour = EmailLog::query()
                    ->where('status', EmailLog::STATUS_FAILED)
                    ->where('updated_at', '>=', now()->subHour())
                    ->count();
            }
        } catch (\Throwable) {
            // Leave the counters at zero if the table is unavailable.
        }

        $statusCounts = $this->statusCounts();
        $attempts = $this->sumStatuses($statusCounts, self::ATTEMPT_STATUSES);
        $successful = $this->sumStatuses($statusCounts, self::SUCCESS_STATUSES);
        $bounced = (int) ($statusCounts[EmailLog::STATUS_BOUNCED] ?? 0);
        $failed = (int) ($statusCounts[EmailLog::STATUS_FAILED] ?? 0);

        return [
            'queued' => $counts['queued'],
            'sending' => $counts['reserved'],
            'sentLastHour' => $sentLastHour,
            'failedLastHour' => $failedLastHour,
            'pendingLogs' => $counts['pendingLogs'],
            'delivery' => $attempts > 0 ? [
                'delivered' => round($successful / $attempts * 100, 1),
                'bounced' => round($bounced / $attempts * 100, 1),
                'failed' => round($failed / $attempts * 100, 1),
            ] : null,
        ];
    }

    /**
     * Controls from the reference design that are locked or unsupported.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        return [
            'smtp_env' => [
                'reason' => 'The "Server SMTP" mailer reads its host and credentials from the .env file on the server. The fields here edit the Mailcow SMTP mailer.',
            ],
            'keep_alive' => [
                'reason' => 'The mailer opens a connection per send and does not keep idle connections alive, so there is no keep-alive interval to configure.',
            ],
            'tracking_domain' => [
                'reason' => 'Open and click tracking is not part of the platform, so there is no tracking domain to configure.',
            ],
            'delete_templates' => [
                'reason' => 'Email templates ship with the application code. To change or remove them, edit the files under resources/views/emails and deploy.',
            ],
            'security_alerts' => [
                'reason' => 'Security alert emails have their own recipient and trigger settings on the Security tab.',
            ],
        ];
    }

    /**
     * Email log status counts for the metrics window.
     *
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        try {
            if (! Schema::hasTable('email_logs')) {
                return [];
            }

            return EmailLog::query()
                ->where('created_at', '>=', now()->subDays(self::METRICS_WINDOW_DAYS))
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status')
                ->map(fn ($count): int => (int) $count)
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<int, string>  $statuses
     */
    private function sumStatuses(array $counts, array $statuses): int
    {
        $total = 0;
        foreach ($statuses as $status) {
            $total += (int) ($counts[$status] ?? 0);
        }

        return $total;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentEmailEvents(int $limit): array
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return [];
            }

            return AuditLog::withoutGymScope()
                ->whereIn('event', self::EMAIL_EVENT_KEYS)
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                        ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                    return [
                        'id' => (int) $log->id,
                        'title' => $meta['title'],
                        'detail' => (string) ($log->user?->email ?? ''),
                        'severity' => match ($meta['tone']) {
                            'red' => 'danger',
                            'amber' => 'warning',
                            default => 'ok',
                        },
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordEmailEvent(string $event, Request $request, array $context = []): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, array_merge($context, [
                'actor' => (string) ($request->user()?->email ?? ''),
            ]));
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }
}
