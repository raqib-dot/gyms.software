<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\GymSmsAddon;
use App\Models\ReachSmsTemplate;
use App\Models\Setting;
use App\Models\SmsCreditLedger;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\SmsAddonService;
use App\Services\SmsNotificationSettingsService;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the SMS tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Follows the Email tab convention: every editable control maps to a
 * real runtime capability, metrics come from the sms_messages and
 * gym_sms_addons tables on this node, and controls the backend cannot
 * honour are reported honestly in `managed` instead of being rendered
 * as fake toggles. Twilio credentials are shared with the Platform
 * Integrations page — both edit the same `services.twilio.*` settings.
 */
class AdminSmsSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const SECTIONS = ['gateway', 'messaging', 'compliance', 'notifications'];

    public const LAST_TEST_SETTING = 'sms.twilio.last_test';

    private const METRICS_WINDOW_DAYS = 30;

    private const OVERVIEW_WINDOW_CHOICES = [7, 30, 90];

    private const FAILED_STATUSES = ['failed', 'undelivered'];

    public const SMS_EVENT_KEYS = [
        'system.sms_settings_updated',
        'system.sms_connection_tested',
        'system.sms_service_disabled',
        'system.sms_service_enabled',
        'system.sms_logs_cleared',
        'system.sms_templates_deleted',
        'system.sms_settings_reset',
    ];

    /**
     * Setting keys removed by "Reset SMS Settings".
     */
    private const RESETTABLE_SETTING_KEYS = [
        'services.twilio.account_sid',
        'services.twilio.auth_token',
        'services.twilio.webhook_base_url',
        'services.twilio.platform_sender',
        'services.twilio.platform_messaging_service_sid',
        self::LAST_TEST_SETTING,
        SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY,
        SmsSendingPolicyService::OPT_IN_KEYWORD_KEY,
        SmsSendingPolicyService::QUIET_HOURS_ENABLED_KEY,
        SmsSendingPolicyService::QUIET_HOURS_FROM_KEY,
        SmsSendingPolicyService::QUIET_HOURS_TO_KEY,
        SmsSendingPolicyService::UNICODE_ENABLED_KEY,
        SmsNotificationSettingsService::OUTBOUND_DISABLED_KEY,
    ];

    public function __construct(
        private readonly SmsNotificationSettingsService $notificationSettings,
        private readonly SmsSendingPolicyService $sendingPolicy,
        private readonly SmsAddonService $smsAddonService,
        private readonly TwilioConfigService $twilioConfig,
    ) {
    }

    /**
     * Full payload for the SMS tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return array_merge($this->freshState(), [
            'routes' => [
                'update' => route('admin.settings.sms.update'),
                'testConnection' => route('admin.settings.sms.test-connection'),
                'overview' => route('admin.settings.sms.overview'),
                'templateDetail' => route('admin.settings.sms.template'),
                'outbound' => route('admin.settings.sms.outbound'),
                'clearLogs' => route('admin.settings.sms.logs.clear'),
                'deleteTemplates' => route('admin.settings.sms.templates.delete'),
                'reset' => route('admin.settings.sms.reset'),
                'smsPackages' => route('admin.sms-packages.index'),
                'reachSms' => route('admin.reach.sms.index'),
                'automations' => route('admin.reach.automations.index'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ]);
    }

    /**
     * Save one section of the SMS settings (JSON).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $section = $this->scalarInput($request, 'section');
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['message' => 'Unknown settings section.'], 422);
        }

        $error = match ($section) {
            'gateway' => $this->saveGateway($request),
            'messaging' => $this->saveMessaging($request),
            'compliance' => $this->saveCompliance($request),
            'notifications' => $this->saveNotifications($request),
        };

        if ($error !== null) {
            return $error;
        }

        $this->recordSmsEvent('system.sms_settings_updated', $request, ['section' => $section]);

        return response()->json([
            'message' => match ($section) {
                'gateway' => 'Gateway settings saved. Run Test Connection to confirm they work.',
                'messaging' => 'Messaging settings saved.',
                'compliance' => 'Compliance settings saved.',
                'notifications' => 'SMS notification settings saved.',
            },
            'smsTab' => $this->freshState(),
        ]);
    }

    /**
     * Verify the stored Twilio credentials against the Twilio API and,
     * when the platform sender is a phone number, confirm it belongs to
     * the account (JSON).
     */
    public function testConnection(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $result = $this->runConnectionTest();
        Setting::set(self::LAST_TEST_SETTING, $result, 'json');

        $this->recordSmsEvent('system.sms_connection_tested', $request, ['ok' => $result['ok']]);

        return response()->json([
            'message' => $result['message'],
            'ok' => $result['ok'],
            'result' => $result,
            'smsTab' => $this->freshState(),
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Overview metrics for a different time window (JSON).
     */
    public function overviewMetrics(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $days = (int) $request->query('days', self::METRICS_WINDOW_DAYS);
        if (! in_array($days, self::OVERVIEW_WINDOW_CHOICES, true)) {
            $days = self::METRICS_WINDOW_DAYS;
        }

        return response()->json(['overview' => $this->overview($days)]);
    }

    /**
     * Detail of one Reach SMS template, including its body (JSON).
     */
    public function templateDetail(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $uuid = $this->scalarInput($request, 'uuid', '');
        $template = $uuid !== '' ? $this->templateQuery()->where('uuid', $uuid)->first() : null;
        if (! $template instanceof ReachSmsTemplate) {
            return response()->json(['message' => 'Unknown template.'], 404);
        }

        $body = (string) $template->body;

        return response()->json(['template' => [
            'uuid' => (string) $template->uuid,
            'name' => (string) $template->name,
            'body' => $body,
            'characters' => mb_strlen($body, 'UTF-8'),
            'segments' => $this->smsAddonService->calculateSegments($body),
            'createdBy' => (string) ($template->creator?->email ?? ''),
            'updatedAt' => $template->updated_at?->toIso8601String(),
        ]]);
    }

    /**
     * Disable or re-enable all outgoing SMS (JSON).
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
                'message' => 'Type DISABLE to confirm switching off all outgoing SMS.',
                'errors' => ['confirm_text' => ['Type DISABLE exactly to confirm.']],
            ], 422);
        }

        $this->notificationSettings->setOutboundDisabled($disabled);
        $this->recordSmsEvent($disabled ? 'system.sms_service_disabled' : 'system.sms_service_enabled', $request);

        return response()->json([
            'message' => $disabled
                ? 'Outgoing SMS is now disabled. Every send — including phone verification codes — is blocked until you enable it again.'
                : 'Outgoing SMS is enabled again.',
            'smsTab' => $this->freshState(),
        ]);
    }

    /**
     * Permanently delete all SMS logs on this node (JSON).
     */
    public function clearLogs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'CLEAR') {
            return response()->json([
                'message' => 'Type CLEAR to confirm deleting all SMS logs.',
                'errors' => ['confirm_text' => ['Type CLEAR exactly to confirm.']],
            ], 422);
        }

        $deleted = SmsMessage::query()->delete();
        $this->recordSmsEvent('system.sms_logs_cleared', $request, ['rows_deleted' => $deleted]);

        return response()->json([
            'message' => number_format($deleted).' SMS log '.Str::plural('entry', $deleted).' permanently deleted.',
            'smsTab' => $this->freshState(),
        ]);
    }

    /**
     * Delete every Reach SMS template (JSON).
     */
    public function deleteTemplates(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'DELETE') {
            return response()->json([
                'message' => 'Type DELETE to confirm deleting all SMS templates.',
                'errors' => ['confirm_text' => ['Type DELETE exactly to confirm.']],
            ], 422);
        }

        $deleted = $this->templateQuery()->delete();
        $this->recordSmsEvent('system.sms_templates_deleted', $request, ['rows_deleted' => $deleted]);

        return response()->json([
            'message' => number_format($deleted).' SMS '.Str::plural('template', $deleted).' deleted.',
            'smsTab' => $this->freshState(),
        ]);
    }

    /**
     * Remove every SMS setting stored in the database so the values
     * from the server configuration apply again (JSON).
     */
    public function resetSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'RESET') {
            return response()->json([
                'message' => 'Type RESET to confirm resetting the SMS settings.',
                'errors' => ['confirm_text' => ['Type RESET exactly to confirm.']],
            ], 422);
        }

        $resetKeys = self::RESETTABLE_SETTING_KEYS;
        foreach (array_keys(SmsNotificationSettingsService::CATEGORIES) as $category) {
            $resetKeys[] = SmsNotificationSettingsService::SETTING_PREFIX.$category;
        }

        foreach ($resetKeys as $key) {
            Setting::forget($key);
        }

        $this->finalizeSettingsWrite();
        $this->recordSmsEvent('system.sms_settings_reset', $request);

        $state = $this->freshState();

        // Building the state above re-cached Setting defaults using this
        // request's boot-time config, which still holds the old values.
        // Purge those entries so the next request recomputes them from
        // the server configuration.
        foreach ($resetKeys as $key) {
            Cache::forget("setting.{$key}");
        }

        return response()->json([
            'message' => 'SMS settings reset. The values from the server configuration apply again from the next request.',
            'smsTab' => $state,
        ]);
    }

    // ------------------------------------------------------------------
    // Section savers
    // ------------------------------------------------------------------

    private function saveGateway(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'account_sid' => 'nullable|string|max:255',
            'auth_token' => 'nullable|string|max:5000',
            'auth_token_clear' => 'nullable|boolean',
            'webhook_base_url' => 'nullable|url|max:255',
        ]);

        $accountSid = trim((string) ($validated['account_sid'] ?? ''));
        $webhookBaseUrl = rtrim(trim((string) ($validated['webhook_base_url'] ?? '')), '/');

        Setting::set('services.twilio.account_sid', $accountSid);
        Setting::set('services.twilio.webhook_base_url', $webhookBaseUrl);

        $clearAuthToken = $request->boolean('auth_token_clear');
        $newAuthToken = $this->resolveSecretInput(
            (string) ($validated['auth_token'] ?? ''),
            (string) Setting::get('services.twilio.auth_token', '')
        );
        if ($clearAuthToken) {
            Setting::set('services.twilio.auth_token', '', 'encrypted');
        } elseif ($newAuthToken !== '') {
            Setting::set('services.twilio.auth_token', $newAuthToken, 'encrypted');
        }

        config([
            'services.twilio.account_sid' => $accountSid,
            'services.twilio.auth_token' => $clearAuthToken ? '' : $newAuthToken,
            'services.twilio.webhook_base_url' => $webhookBaseUrl,
        ]);

        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveMessaging(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'platform_sender' => ['nullable', 'string', 'max:20'],
            'platform_messaging_service_sid' => ['nullable', 'string', 'max:34', 'regex:/^MG[0-9a-fA-F]{32}$/'],
            'unicode_enabled' => 'required|boolean',
        ], [
            'platform_messaging_service_sid.regex' => 'A Messaging Service SID starts with MG followed by 32 characters.',
        ]);

        $sender = trim((string) ($validated['platform_sender'] ?? ''));
        if ($sender !== ''
            && preg_match('/^\+[1-9]\d{6,14}$/', $sender) !== 1
            && preg_match('/^(?=.*[A-Za-z])[A-Za-z0-9 ]{1,11}$/', $sender) !== 1) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['platform_sender' => [
                    'Use a phone number in international format (+447…) or an alphanumeric sender of up to 11 letters and digits.',
                ]],
            ], 422);
        }

        Setting::set('services.twilio.platform_sender', $sender);
        Setting::set('services.twilio.platform_messaging_service_sid', trim((string) ($validated['platform_messaging_service_sid'] ?? '')));
        Setting::set(SmsSendingPolicyService::UNICODE_ENABLED_KEY, (bool) $validated['unicode_enabled'], 'boolean');

        config([
            'services.twilio.platform_sender' => $sender,
            'services.twilio.platform_messaging_service_sid' => trim((string) ($validated['platform_messaging_service_sid'] ?? '')),
        ]);

        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveCompliance(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'opt_out_keywords' => ['required', 'string', 'max:100'],
            'opt_in_keyword' => ['required', 'string', 'max:15', 'regex:/^[A-Za-z]+$/'],
            'quiet_hours_enabled' => 'required|boolean',
            'quiet_hours_from' => ['required_if:quiet_hours_enabled,true', 'nullable', 'date_format:H:i'],
            'quiet_hours_to' => ['required_if:quiet_hours_enabled,true', 'nullable', 'date_format:H:i'],
        ], [
            'opt_in_keyword.regex' => 'Use a single word with letters only, like START.',
        ]);

        $keywords = [];
        foreach (explode(',', (string) $validated['opt_out_keywords']) as $keyword) {
            $keyword = strtoupper(trim($keyword));
            if ($keyword === '') {
                continue;
            }
            if (preg_match('/^[A-Z]{2,15}$/', $keyword) !== 1) {
                return response()->json([
                    'message' => 'Check the highlighted fields and try again.',
                    'errors' => ['opt_out_keywords' => [
                        'Each keyword must be a single word of 2 to 15 letters. Separate keywords with commas.',
                    ]],
                ], 422);
            }
            $keywords[] = $keyword;
        }

        $keywords = array_values(array_unique($keywords));
        if ($keywords === [] || count($keywords) > 5) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['opt_out_keywords' => ['Enter between 1 and 5 keywords, separated by commas.']],
            ], 422);
        }

        $optIn = strtoupper(trim((string) $validated['opt_in_keyword']));
        if (in_array($optIn, $keywords, true)) {
            return response()->json([
                'message' => 'Check the highlighted fields and try again.',
                'errors' => ['opt_in_keyword' => ['The opt-in keyword cannot also be an opt-out keyword.']],
            ], 422);
        }

        Setting::set(SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY, implode(',', $keywords));
        Setting::set(SmsSendingPolicyService::OPT_IN_KEYWORD_KEY, $optIn);
        Setting::set(SmsSendingPolicyService::QUIET_HOURS_ENABLED_KEY, (bool) $validated['quiet_hours_enabled'], 'boolean');

        if ((bool) $validated['quiet_hours_enabled']) {
            Setting::set(SmsSendingPolicyService::QUIET_HOURS_FROM_KEY, (string) $validated['quiet_hours_from']);
            Setting::set(SmsSendingPolicyService::QUIET_HOURS_TO_KEY, (string) $validated['quiet_hours_to']);
        }

        return null;
    }

    private function saveNotifications(Request $request): ?JsonResponse
    {
        $rules = [];
        foreach (array_keys(SmsNotificationSettingsService::CATEGORIES) as $category) {
            $rules[$category] = 'required|boolean';
        }

        $validated = $request->validate($rules);

        foreach ($validated as $category => $enabled) {
            $this->notificationSettings->setEnabled((string) $category, (bool) $enabled);
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Connection test
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function runConnectionTest(): array
    {
        $resolved = $this->twilioConfig->resolveConfig();
        $accountSid = trim((string) ($resolved['account_sid'] ?? ''));
        $authToken = trim((string) ($resolved['auth_token'] ?? ''));

        $base = [
            'ok' => false,
            'accountName' => '',
            'accountStatus' => '',
            'senderType' => $this->senderType(),
            'senderVerified' => null,
            'testedAt' => now()->toIso8601String(),
        ];

        if ($accountSid === '' || $authToken === '') {
            return $base + ['message' => 'Add the Account SID and Auth Token first, then run the test again.'];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->withBasicAuth($accountSid, $authToken)
                ->get("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}.json");
        } catch (\Throwable) {
            return $base + ['message' => 'Could not reach the Twilio API. Check the server\'s network connection.'];
        }

        if (! $response->ok()) {
            $detail = trim((string) ($response->json('message') ?? $response->json('detail') ?? ''));

            return $base + [
                'message' => 'Twilio rejected the credentials (HTTP '.$response->status().').'.($detail !== '' ? ' '.$detail : ''),
            ];
        }

        $accountName = trim((string) ($response->json('friendly_name') ?? ''));
        $accountStatus = trim((string) ($response->json('status') ?? ''));

        $senderVerified = null;
        $senderNote = '';
        $sender = trim((string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')));
        if ($sender !== '' && preg_match('/^\+[1-9]\d{6,14}$/', $sender) === 1) {
            $senderVerified = $this->verifySenderNumber($accountSid, $authToken, $sender);
            $senderNote = $senderVerified === true
                ? ' The platform sender number belongs to this account.'
                : ($senderVerified === false ? ' Warning: the platform sender number was not found on this account.' : '');
        }

        return array_merge($base, [
            'ok' => true,
            'accountName' => $accountName,
            'accountStatus' => $accountStatus,
            'senderVerified' => $senderVerified,
            'message' => ($accountName !== ''
                ? "Connected to Twilio account {$accountName}."
                : 'Connected to the Twilio account.').$senderNote,
        ]);
    }

    private function verifySenderNumber(string $accountSid, string $authToken, string $number): ?bool
    {
        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->withBasicAuth($accountSid, $authToken)
                ->get("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/IncomingPhoneNumbers.json", [
                    'PhoneNumber' => $number,
                ]);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->ok()) {
            return null;
        }

        return count((array) $response->json('incoming_phone_numbers', [])) > 0;
    }

    private function senderType(): string
    {
        $sender = trim((string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')));
        if ($sender === '') {
            return 'none';
        }

        return preg_match('/^\+[1-9]\d{6,14}$/', $sender) === 1 ? 'number' : 'alpha';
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
            'overview' => $this->overview(self::METRICS_WINDOW_DAYS),
            'overviewWindows' => self::OVERVIEW_WINDOW_CHOICES,
            'gateway' => $this->gatewaySettings(),
            'messaging' => $this->messagingSettings(),
            'compliance' => $this->complianceSettings(),
            'templates' => $this->templatesPayload(),
            'notifications' => $this->notificationSettings->states(),
            'outboundDisabled' => $this->notificationSettings->outboundDisabled(),
            'health' => $this->healthReport(),
            'activity' => $this->recentActivity(4),
            'usage' => $this->usageSummary(),
            'managed' => $this->managedStates(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function overview(int $days): array
    {
        $counts = $this->outboundStatusCounts($days);
        $outbound = array_sum($counts);
        $delivered = (int) ($counts['delivered'] ?? 0);
        $failed = $this->sumStatuses($counts, self::FAILED_STATUSES);
        $inbound = $this->inboundCount($days);

        // Rate over messages with a known final outcome only — Twilio
        // leaves messages at "sent" when the carrier returns no receipt.
        $known = $delivered + $failed;

        [$status, $statusDetail] = $this->serviceStatus();

        return [
            'serviceStatus' => $status,
            'serviceDetail' => $statusDetail,
            'messagesSent' => $outbound,
            'deliveryRate' => $known > 0 ? round($delivered / $known * 100, 1) : null,
            'failedMessages' => $failed,
            'responseRate' => $outbound > 0 ? round($inbound / $outbound * 100, 1) : null,
            'creditBalancePence' => $this->totalCreditBalancePence(),
            'windowDays' => $days,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function serviceStatus(): array
    {
        if ($this->notificationSettings->outboundDisabled()) {
            return ['disabled', 'Outgoing SMS is switched off from the Danger Zone.'];
        }

        $resolved = $this->twilioConfig->resolveConfig();
        if (trim((string) ($resolved['account_sid'] ?? '')) === '' || trim((string) ($resolved['auth_token'] ?? '')) === '') {
            return ['incomplete', 'No Twilio credentials are configured yet.'];
        }

        return ['active', 'Outgoing SMS is enabled.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewaySettings(): array
    {
        $lastTest = Setting::get(self::LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }

        $webhookBaseUrl = (string) Setting::get('services.twilio.webhook_base_url', config('services.twilio.webhook_base_url', ''));

        return [
            'provider' => 'twilio',
            'providers' => [
                ['value' => 'twilio', 'label' => 'Twilio'],
            ],
            'account_sid' => (string) Setting::get('services.twilio.account_sid', config('services.twilio.account_sid', '')),
            'auth_token_set' => trim((string) Setting::get('services.twilio.auth_token', config('services.twilio.auth_token', '') ?? '')) !== '',
            'webhook_base_url' => $webhookBaseUrl,
            'webhook_inbound_url' => $webhookBaseUrl !== '' ? $webhookBaseUrl.'/webhooks/twilio/inbound' : '',
            'webhook_status_url' => $webhookBaseUrl !== '' ? $webhookBaseUrl.'/webhooks/twilio/status' : '',
            'lastTest' => is_array($lastTest) ? $lastTest : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function messagingSettings(): array
    {
        return [
            'platform_sender' => (string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')),
            'platform_messaging_service_sid' => (string) Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', '')),
            'unicode_enabled' => $this->sendingPolicy->unicodeEnabled(),
            'senderType' => $this->senderType(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function complianceSettings(): array
    {
        return [
            'opt_out_keywords' => implode(', ', $this->sendingPolicy->optOutKeywords()),
            'opt_in_keyword' => $this->sendingPolicy->optInKeyword(),
            'quiet_hours_enabled' => $this->sendingPolicy->quietHoursEnabled(),
            'quiet_hours_from' => $this->sendingPolicy->quietHoursFrom(),
            'quiet_hours_to' => $this->sendingPolicy->quietHoursTo(),
            'optedOutUsers' => $this->optedOutCount(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function templatesPayload(): array
    {
        try {
            if (! Schema::hasTable('reach_sms_templates')) {
                return [];
            }

            return $this->templateQuery()
                ->orderByDesc('updated_at')
                ->get()
                ->map(function (ReachSmsTemplate $template): array {
                    $body = (string) $template->body;

                    return [
                        'uuid' => (string) $template->uuid,
                        'name' => (string) $template->name,
                        'type' => 'marketing',
                        'status' => 'active',
                        'characters' => mb_strlen($body, 'UTF-8'),
                        'segments' => $this->smsAddonService->calculateSegments($body),
                        'updatedAt' => $template->updated_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Health report computed from stored data only — the live Twilio
     * check runs from its own endpoint, never on page load.
     *
     * @return array<string, mixed>
     */
    private function healthReport(): array
    {
        $checks = [];

        $resolved = $this->twilioConfig->resolveConfig();
        $hasCredentials = trim((string) ($resolved['account_sid'] ?? '')) !== ''
            && trim((string) ($resolved['auth_token'] ?? '')) !== '';
        $checks[] = [
            'key' => 'credentials',
            'label' => 'Twilio credentials',
            'status' => $hasCredentials ? 'pass' : 'fail',
            'detail' => $hasCredentials
                ? 'An Account SID and Auth Token are configured.'
                : 'No Twilio Account SID or Auth Token is configured.',
        ];

        $lastTest = Setting::get(self::LAST_TEST_SETTING);
        if (is_string($lastTest)) {
            $lastTest = json_decode($lastTest, true);
        }
        $checks[] = [
            'key' => 'gateway_connection',
            'label' => 'Gateway connection',
            'status' => ! is_array($lastTest) ? 'unknown' : (($lastTest['ok'] ?? false) ? 'pass' : 'fail'),
            'detail' => is_array($lastTest)
                ? (string) ($lastTest['message'] ?? '')
                : 'Not tested yet — run Test Connection.',
        ];

        $sender = trim((string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')));
        $messagingService = trim((string) Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', '')));
        $checks[] = [
            'key' => 'platform_sender',
            'label' => 'Platform sender',
            'status' => ($sender !== '' || $messagingService !== '') ? 'pass' : 'warn',
            'detail' => ($sender !== '' || $messagingService !== '')
                ? 'Reach broadcasts have a sender configured. Gyms send from their own provisioned numbers.'
                : 'No platform sender or messaging service is set — Reach broadcasts cannot send.',
        ];

        if (is_array($lastTest) && array_key_exists('senderVerified', $lastTest) && $lastTest['senderVerified'] !== null) {
            $checks[] = [
                'key' => 'sender_verified',
                'label' => 'Sender number verified',
                'status' => $lastTest['senderVerified'] ? 'pass' : 'fail',
                'detail' => $lastTest['senderVerified']
                    ? 'The platform sender number belongs to the connected Twilio account.'
                    : 'The platform sender number was not found on the connected Twilio account.',
            ];
        }

        $webhookBaseUrl = trim((string) Setting::get('services.twilio.webhook_base_url', config('services.twilio.webhook_base_url', '')));
        $checks[] = [
            'key' => 'webhooks',
            'label' => 'Delivery webhooks',
            'status' => $webhookBaseUrl !== '' ? 'pass' : 'warn',
            'detail' => $webhookBaseUrl !== ''
                ? 'Twilio reports delivery status and inbound replies to '.$webhookBaseUrl.'.'
                : 'No webhook base URL is set — delivery status and inbound replies are not received.',
        ];

        $counts = $this->outboundStatusCounts(self::METRICS_WINDOW_DAYS);
        $outbound = array_sum($counts);
        $failed = $this->sumStatuses($counts, self::FAILED_STATUSES);
        $failureRate = $outbound > 0 ? $failed / $outbound * 100 : null;
        $checks[] = [
            'key' => 'delivery',
            'label' => 'Delivery performance',
            'status' => $failureRate === null ? 'unknown' : ($failureRate < 2 ? 'pass' : ($failureRate < 10 ? 'warn' : 'fail')),
            'detail' => $failureRate === null
                ? 'No sends in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : round($failureRate, 1).'% of the last '.self::METRICS_WINDOW_DAYS.' days\' messages failed.',
        ];

        $optOutRate = $this->optOutRate();
        $checks[] = [
            'key' => 'opt_outs',
            'label' => 'Opt-out rate',
            'status' => $optOutRate === null ? 'unknown' : ($optOutRate < 2 ? 'pass' : ($optOutRate < 5 ? 'warn' : 'fail')),
            'detail' => $optOutRate === null
                ? 'No users on this node have consented to SMS yet.'
                : round($optOutRate, 1).'% of users with SMS consent have opted out.',
        ];

        $outboundDisabled = $this->notificationSettings->outboundDisabled();
        $checks[] = [
            'key' => 'service',
            'label' => 'Outbound service',
            'status' => $outboundDisabled ? 'fail' : 'pass',
            'detail' => $outboundDisabled
                ? 'Outgoing SMS is switched off from the Danger Zone.'
                : 'Outgoing SMS is enabled.',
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
     * Recent SMS log entries and settings events, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(int $limit): array
    {
        $items = [];

        try {
            if (Schema::hasTable('sms_messages')) {
                $items = SmsMessage::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (SmsMessage $message): array => [
                        'id' => 'msg-'.$message->id,
                        'title' => $message->direction === 'inbound' ? 'SMS received' : 'SMS sent',
                        'detail' => ($message->direction === 'inbound'
                            ? 'From '.$message->from_number
                            : 'To '.$message->to_number)
                            .($message->twilio_status ? ' — '.$message->twilio_status : ''),
                        'severity' => match ((string) $message->twilio_status) {
                            'failed', 'undelivered' => 'danger',
                            'queued', 'accepted', 'sending' => 'warning',
                            default => 'ok',
                        },
                        'createdAt' => $message->created_at?->toIso8601String(),
                    ])
                    ->all();
            }
        } catch (\Throwable) {
            $items = [];
        }

        try {
            if (Schema::hasTable('audit_logs')) {
                $events = AuditLog::withoutGymScope()
                    ->whereIn('event', self::SMS_EVENT_KEYS)
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(function (AuditLog $log): array {
                        $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                            ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                        return [
                            'id' => 'evt-'.$log->id,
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
                    ->all();

                $items = array_merge($items, $events);
            }
        } catch (\Throwable) {
            // Activity stays message-only if the audit table is unavailable.
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));

        return array_slice($items, 0, $limit);
    }

    /**
     * Credit usage across all gym SMS add-ons on this node.
     *
     * @return array<string, mixed>
     */
    private function usageSummary(): array
    {
        $usedPence = 0;
        $messages = 0;
        $segments = 0;

        try {
            if (Schema::hasTable('sms_messages')) {
                $since = now()->subDays(self::METRICS_WINDOW_DAYS);

                $row = SmsMessage::query()
                    ->where('direction', 'outbound')
                    ->where('created_at', '>=', $since)
                    ->selectRaw('COUNT(*) as messages, COALESCE(SUM(segments), 0) as segments, COALESCE(SUM(amount_deducted_pence), 0) as used_pence')
                    ->first();

                $messages = (int) ($row->messages ?? 0);
                $segments = (int) ($row->segments ?? 0);
                $usedPence = max(0, (int) ($row->used_pence ?? 0) - $this->refundedPence($since));
            }
        } catch (\Throwable) {
            // Leave the counters at zero if the table is unavailable.
        }

        return [
            'windowDays' => self::METRICS_WINDOW_DAYS,
            'messages' => $messages,
            'segments' => $segments,
            'usedPence' => $usedPence,
            'remainingPence' => $this->totalCreditBalancePence(),
            'currency' => 'GBP',
        ];
    }

    /**
     * Credit given back for messages in the window that Twilio reported as
     * failed. Those messages keep their amount_deducted_pence, so without
     * this the usage figure counted money the gyms got back. A failed message
     * sent before refunds existed has no refund row and still counts.
     *
     * The refund row alone decides it, not the message's current status:
     * Twilio callbacks can arrive out of order, so a refunded message can
     * later be overwritten with "sent" or "delivered".
     */
    private function refundedPence(\DateTimeInterface $since): int
    {
        if (! Schema::hasTable('sms_credit_ledger')) {
            return 0;
        }

        $refunded = 0;

        SmsMessage::query()
            ->where('direction', 'outbound')
            ->where('created_at', '>=', $since)
            ->whereNotNull('twilio_message_sid')
            ->where('twilio_message_sid', '!=', '')
            ->select(['id', 'twilio_message_sid', 'amount_deducted_pence'])
            ->chunkById(500, function ($messages) use (&$refunded): void {
                $penceByReference = [];
                foreach ($messages as $message) {
                    $penceByReference['refund:'.$message->twilio_message_sid] = (int) $message->amount_deducted_pence;
                }

                $refundedReferences = SmsCreditLedger::query()
                    ->where('type', 'refund')
                    ->whereIn('reference', array_keys($penceByReference))
                    ->distinct()
                    ->pluck('reference');

                foreach ($refundedReferences as $reference) {
                    $refunded += $penceByReference[(string) $reference] ?? 0;
                }
            });

        return $refunded;
    }

    /**
     * Controls from the reference design that are locked or unsupported.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        return [
            'provider' => [
                'reason' => 'Twilio is the only SMS provider built into the platform.',
            ],
            'default_country' => [
                'reason' => 'Phone numbers are stored with their international dialling code, so there is no default country to apply.',
            ],
            'concatenation' => [
                'reason' => 'Long messages are split into segments automatically using the standard SMS rules — 160 characters, or 70 when the message contains Unicode characters.',
            ],
            'delivery_reports' => [
                'reason' => 'Twilio reports delivery status to the platform webhooks automatically once the webhook base URL is set in the gateway card.',
            ],
            'link_tracking' => [
                'reason' => 'The platform does not shorten or track links in SMS, so there is nothing to switch on.',
            ],
            'rate_limit' => [
                'reason' => 'Sending rate is controlled by Twilio for each number and messaging service, not by the platform.',
            ],
            'phone_verification' => [
                'reason' => 'Phone verification codes cannot be switched off — members could no longer verify their numbers. Disabling the whole SMS service from the Danger Zone blocks them too.',
            ],
            'template_editing' => [
                'reason' => 'SMS templates are created and edited in Reach Automations. This page shows them read-only.',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Metric helpers
    // ------------------------------------------------------------------

    /**
     * Outbound message counts by Twilio status for the window.
     *
     * @return array<string, int>
     */
    private function outboundStatusCounts(int $days): array
    {
        try {
            if (! Schema::hasTable('sms_messages')) {
                return [];
            }

            return SmsMessage::query()
                ->where('direction', 'outbound')
                ->where('created_at', '>=', now()->subDays($days))
                ->selectRaw('twilio_status, COUNT(*) as aggregate')
                ->groupBy('twilio_status')
                ->pluck('aggregate', 'twilio_status')
                ->map(fn ($count): int => (int) $count)
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function inboundCount(int $days): int
    {
        try {
            if (! Schema::hasTable('sms_messages')) {
                return 0;
            }

            return SmsMessage::query()
                ->where('direction', 'inbound')
                ->where('created_at', '>=', now()->subDays($days))
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function totalCreditBalancePence(): int
    {
        try {
            if (! Schema::hasTable('gym_sms_addons')) {
                return 0;
            }

            return (int) GymSmsAddon::query()
                ->withoutGlobalScopes()
                ->sum('credit_balance_pence');
        } catch (\Throwable) {
            return 0;
        }
    }

    private function optedOutCount(): int
    {
        try {
            return User::query()
                ->withoutGlobalScope('gym')
                ->whereNotNull('sms_opted_out_at')
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function optOutRate(): ?float
    {
        try {
            $consented = User::query()
                ->withoutGlobalScope('gym')
                ->whereNotNull('sms_consent_given_at')
                ->count();
            if ($consented === 0) {
                return null;
            }

            $optedOut = User::query()
                ->withoutGlobalScope('gym')
                ->whereNotNull('sms_consent_given_at')
                ->whereNotNull('sms_opted_out_at')
                ->count();

            return $optedOut / $consented * 100;
        } catch (\Throwable) {
            return null;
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

    private function templateQuery()
    {
        return ReachSmsTemplate::query();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordSmsEvent(string $event, Request $request, array $context = []): void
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
