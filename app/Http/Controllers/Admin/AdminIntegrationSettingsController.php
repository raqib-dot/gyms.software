<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\EmailLog;
use App\Models\PaymentWebhookReceipt;
use App\Models\Setting;
use App\Models\SmsMessage;
use App\Models\StripePaymentFailure;
use App\Services\CloudflareSaasService;
use App\Services\GitHubDeployKeyService;
use App\Services\MailcowInboundSettingsService;
use App\Services\NodePanelApiClient;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\SmtpConnectionTester;
use App\Services\VultrApiClient;
use App\Support\GoogleAnalyticsTag;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Integrations tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * The tab is a hub over the platform's real integrations — the same
 * settings the legacy Platform Integrations page edits. Saving and
 * connection tests delegate to the existing AdminSettingsController
 * methods (this class extends it), so both pages share one code path
 * and the legacy page keeps working unchanged.
 *
 * Follows the Billing/SMS/Email tab conventions: metrics come from the
 * email_logs, sms_messages, payment_webhook_receipts and audit_logs
 * tables on this node; secrets are never returned to the browser (only
 * `set` booleans); controls the backend cannot honour are reported in
 * `managed` instead of being rendered as fake toggles.
 */
class AdminIntegrationSettingsController extends AdminSettingsController
{
    private const METRICS_WINDOW_DAYS = 30;

    private const LAST_TEST_PREFIX = 'integrations.last_test.';

    public const INTEGRATION_EVENT_KEYS = [
        'system.integration_settings_updated',
        'system.integration_tested',
        'system.integration_enabled',
        'system.integration_disabled',
        'system.integrations_disabled_all',
        'system.integration_cache_cleared',
        'system.integration_tokens_revoked',
        'system.integrations_reset',
    ];

    /**
     * Encrypted credential settings cleared by "Revoke All Tokens".
     */
    private const SECRET_SETTING_KEYS = [
        'services.stripe.secret',
        'services.stripe.webhook_secret',
        'services.twilio.auth_token',
        'services.mailcast.api_token',
        'cluster.cloudflare.api_token',
        'cluster.cloudflare.tunnel_api_token',
        'cluster.launch.nodepanel.api_token',
        'cluster.launch.vultr.shared_api_token',
        'cluster.launch.vultr.accounts',
        'cluster.launch.github.api_token',
        'cluster.launch.bootstrap_ssh.private_key',
        'mail.mailers.mailcow.password',
        'services.mailcow.provisioning.api_key',
        'mail.mailcow.inbound.webhook_secret',
    ];

    /**
     * The platform's integration catalogue. Adding an integration means
     * adding an entry here plus its field list, configured check and
     * (optionally) save/test delegates below.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function definitions(): array
    {
        return [
            'twilio' => [
                'name' => 'Twilio SMS',
                'description' => 'Platform SMS sending, delivery receipts and inbound messages.',
                'category' => 'communication',
                'icon' => 'message-square',
                'accent' => 'red',
                'canToggle' => false,
                'settingKeys' => [
                    'services.twilio.account_sid',
                    'services.twilio.auth_token',
                    'services.twilio.webhook_base_url',
                    'services.twilio.platform_sender',
                    'services.twilio.platform_messaging_service_sid',
                ],
            ],
            'stripe' => [
                'name' => 'Stripe Billing',
                'description' => 'Platform subscriptions charged to gym owners, webhooks and invoices.',
                'category' => 'payments',
                'icon' => 'credit-card',
                'accent' => 'indigo',
                'canToggle' => true,
                'settingKeys' => [
                    'services.stripe.billing_enabled',
                    'services.stripe.key',
                    'services.stripe.secret',
                    'services.stripe.webhook_secret',
                ],
            ],
            'mail_outbound' => [
                'name' => 'Outbound Email (SMTP)',
                'description' => 'The platform mailer that delivers transactional email.',
                'category' => 'communication',
                'icon' => 'mail',
                'accent' => 'blue',
                'canToggle' => false,
                'settingKeys' => [
                    'mail_from_address',
                    'mail_from_name',
                    'mail.platform_mailer',
                    'mail.mailers.mailcow.host',
                    'mail.mailers.mailcow.port',
                    'mail.mailers.mailcow.username',
                    'mail.mailers.mailcow.password',
                    'mail.mailers.mailcow.scheme',
                    'mail.mailers.mailcow.timeout',
                    'mail.mailers.mailcow.local_domain',
                ],
            ],
            'mailcow_inbound' => [
                'name' => 'Inbound Email (Mailcow)',
                'description' => 'Inbound mail routing, DNS and mailbox provisioning.',
                'category' => 'communication',
                'icon' => 'inbox',
                'accent' => 'teal',
                'canToggle' => true,
                'settingKeys' => [
                    'mail.mailcow.inbound.platform_domain',
                    'mail.mailcow.inbound.mx_host',
                    'mail.mailcow.inbound.storage_path',
                    'mail.mailcow.inbound.webhook_secret',
                    'services.mailcow.provisioning.enabled',
                    'services.mailcow.provisioning.base_url',
                    'services.mailcow.provisioning.api_key',
                    'services.mailcow.provisioning.server_ipv4',
                    'services.mailcow.provisioning.server_ipv6',
                    'services.mailcow.provisioning.smtp_tlsa_value',
                    'services.mailcow.provisioning.reply_local_part',
                    'services.mailcow.provisioning.catch_all_enabled',
                    'services.mailcow.provisioning.local_parts',
                ],
            ],
            'mailcast' => [
                'name' => 'Mailcast Reach Editor',
                'description' => 'Email campaign editor and template designs for Reach.',
                'category' => 'marketing',
                'icon' => 'megaphone',
                'accent' => 'purple',
                'canToggle' => true,
                'settingKeys' => [
                    'services.mailcast.enabled',
                    'services.mailcast.base_url',
                    'services.mailcast.api_token',
                    'services.mailcast.timeout',
                ],
            ],
            'google_analytics' => [
                'name' => 'Google Analytics',
                'description' => 'Google Analytics tag on the public marketing and sign-up pages.',
                'category' => 'marketing',
                'icon' => 'chart-column',
                'accent' => 'orange',
                'canToggle' => true,
                'settingKeys' => [
                    GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING,
                    GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING,
                ],
            ],
            'turnstile' => [
                'name' => 'Cloudflare Turnstile',
                'description' => 'Bot protection on sign-in and public forms.',
                'category' => 'security',
                'icon' => 'shield-check',
                'accent' => 'amber',
                'canToggle' => true,
                'settingKeys' => [],
            ],
            'cloudflare_saas' => [
                'name' => 'Cloudflare SaaS',
                'description' => 'Custom gym domains through Cloudflare for SaaS.',
                'category' => 'infrastructure',
                'icon' => 'globe',
                'accent' => 'orange',
                'canToggle' => true,
                'settingKeys' => [
                    'cluster.cloudflare.enabled',
                    'cluster.cloudflare.zone_id',
                    'cluster.cloudflare.base_domain',
                    'cluster.cloudflare.fallback_origin',
                    'cluster.cloudflare.account_id',
                    'cluster.cloudflare.api_token',
                    'cluster.cloudflare.tunnel_api_token',
                ],
            ],
            'launch_automation' => [
                'name' => 'Server Launch Automation',
                'description' => 'NodePanel, Vultr and GitHub access for launching server nodes.',
                'category' => 'infrastructure',
                'icon' => 'server',
                'accent' => 'slate',
                'canToggle' => false,
                'settingKeys' => [
                    'cluster.launch.nodepanel.base_url',
                    'cluster.launch.nodepanel.api_token',
                    'cluster.launch.vultr.shared_api_token',
                    'cluster.launch.vultr.accounts',
                    'cluster.launch.github.api_token',
                    'cluster.launch.github.default_repo',
                    'cluster.launch.nodepanel.defaults',
                    'cluster.launch.bootstrap_ssh.username',
                    'cluster.launch.bootstrap_ssh.private_key',
                    'cluster.launch.auto.enabled',
                    'cluster.launch.auto.vultr_account_id',
                    'cluster.launch.auto.plan',
                    'cluster.launch.auto.os_id',
                ],
            ],
        ];
    }

    public const CATEGORIES = [
        'communication' => 'Communication',
        'payments' => 'Payments',
        'marketing' => 'Marketing',
        'security' => 'Security',
        'infrastructure' => 'Infrastructure',
    ];

    // ------------------------------------------------------------------
    // Endpoints
    // ------------------------------------------------------------------

    /**
     * Full payload for the Integrations tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return array_merge($this->freshState(), [
            'routes' => [
                'state' => route('admin.settings.integrations-hub.state'),
                'save' => route('admin.settings.integrations-hub.save', ['integration' => '__KEY__']),
                'test' => route('admin.settings.integrations-hub.test', ['integration' => '__KEY__']),
                'toggle' => route('admin.settings.integrations-hub.toggle', ['integration' => '__KEY__']),
                'logs' => route('admin.settings.integrations-hub.logs', ['integration' => '__KEY__']),
                'disableAll' => route('admin.settings.integrations-hub.disable-all'),
                'clearCache' => route('admin.settings.integrations-hub.clear-cache'),
                'revokeTokens' => route('admin.settings.integrations-hub.revoke-tokens'),
                'reset' => route('admin.settings.integrations-hub.reset'),
                'legacyPage' => route('admin.settings.integrations'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ]);
    }

    /**
     * Fresh tab state (JSON) — used to refresh metrics without a reload.
     */
    public function state(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['integrationsTab' => $this->freshState()]);
    }

    /**
     * Save one integration's settings (JSON). Delegates to the legacy
     * update endpoint for that integration so validation and persistence
     * stay in one place.
     */
    public function save(Request $request, string $integration): JsonResponse
    {
        $this->authorizeAdmin($request);
        $key = $this->resolveIntegrationKey($integration);

        if ($key === 'turnstile' && $request->boolean('cloudflare_turnstile_enabled')) {
            $siteKey = $request->input('cloudflare_sitekey');
            $secretKey = $request->input('cloudflare_secretkey');
            $secretKey = $this->resolveSecretInput(
                is_string($secretKey) ? $secretKey : '',
                (string) config('services.cloudflare_turnstile.secret', '')
            );

            if (! is_string($siteKey) || trim($siteKey) === '' || trim($secretKey) === '') {
                return $this->turnstileKeysMissingResponse();
            }
        }

        $result = $this->captureLegacyFlash(fn () => match ($key) {
            'twilio' => $this->updateTwilio($request),
            'stripe' => $this->updateStripeIntegration($request),
            'mail_outbound' => $this->updateMailOutbound($request),
            'mailcow_inbound' => $this->updateMailcowInbound($request, app(MailcowInboundSettingsService::class)),
            'mailcast' => $this->updateMailcast($request),
            'google_analytics' => $this->updateGoogleAnalytics($request),
            'turnstile' => $this->updateTurnstile($request),
            'cloudflare_saas' => $this->updateCloudflareSaas($request),
            'launch_automation' => $this->updateLaunchAutomation($request),
        });

        if ($result['ok']) {
            $this->recordIntegrationEvent('system.integration_settings_updated', $request, ['integration' => $key]);
        }

        return response()->json([
            'message' => $result['message'] !== '' ? $result['message'] : 'Integration settings saved.',
            'warning' => $result['warning'],
            'integrationsTab' => $this->freshState(),
        ], $result['ok'] ? 200 : 422);
    }

    /**
     * Run a live connection test for one integration (JSON). The result
     * is stored so the table and health panel reflect it.
     */
    public function test(
        Request $request,
        string $integration,
        CloudflareSaasService $cloudflareSaasService,
        NodePanelApiClient $nodePanelApiClient,
        VultrApiClient $vultrApiClient,
        GitHubDeployKeyService $gitHubDeployKeyService,
        ServerNodeLaunchConfigService $launchConfigService,
    ): JsonResponse {
        $this->authorizeAdmin($request);
        $key = $this->resolveIntegrationKey($integration);

        $startedAt = microtime(true);
        $result = match ($key) {
            'turnstile' => $this->testTurnstileIntegration($request),
            'cloudflare_saas' => $this->testCloudflareSaasIntegration($request, $cloudflareSaasService),
            'stripe' => $this->testStripeIntegration($request),
            'twilio' => $this->captureLegacyFlash(fn () => $this->testTwilio($request), successAsMessage: true),
            'mail_outbound' => $this->testMailOutbound(),
            'mailcast' => $this->testMailcast(),
            'google_analytics' => $this->testGoogleAnalytics(),
            'mailcow_inbound' => $this->testMailcowInbound(),
            'launch_automation' => $this->testLaunchAutomation(
                $request,
                $nodePanelApiClient,
                $vultrApiClient,
                $gitHubDeployKeyService,
                $launchConfigService
            ),
        };

        $ok = (bool) ($result['success'] ?? $result['ok'] ?? false);
        $message = (string) ($result['message'] ?? 'Connection test finished.');
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        Setting::set(self::LAST_TEST_PREFIX.$key, [
            'ok' => $ok,
            'message' => $message,
            'testedAt' => now()->toIso8601String(),
            'durationMs' => $durationMs,
        ], 'json');

        $this->recordIntegrationEvent('system.integration_tested', $request, [
            'integration' => $key,
            'ok' => $ok,
        ]);

        return response()->json([
            'message' => $message,
            'ok' => $ok,
            'integrationsTab' => $this->freshState(),
        ], $ok ? 200 : 422);
    }

    /**
     * Enable or disable one integration (JSON).
     */
    public function toggle(Request $request, string $integration): JsonResponse
    {
        $this->authorizeAdmin($request);
        $key = $this->resolveIntegrationKey($integration);

        if (! (bool) self::definitions()[$key]['canToggle']) {
            return response()->json([
                'message' => 'This integration has no on/off switch — it is active whenever its credentials are configured.',
            ], 422);
        }

        $validated = $request->validate(['enabled' => 'required|boolean']);
        $enabled = (bool) $validated['enabled'];

        if ($key === 'turnstile' && $enabled && ! $this->isConfigured('turnstile')) {
            return $this->turnstileKeysMissingResponse();
        }

        $this->applyToggle($key, $enabled);
        $this->finalizeSettingsWrite();

        $this->recordIntegrationEvent(
            $enabled ? 'system.integration_enabled' : 'system.integration_disabled',
            $request,
            ['integration' => $key]
        );

        $name = (string) self::definitions()[$key]['name'];

        return response()->json([
            'message' => $enabled ? "{$name} is enabled." : "{$name} is disabled. Its saved credentials are kept.",
            'integrationsTab' => $this->freshState(),
        ]);
    }

    /**
     * Recent log rows for one integration (JSON) — real delivery and
     * webhook rows where the platform records them, audit events otherwise.
     */
    public function logs(Request $request, string $integration): JsonResponse
    {
        $this->authorizeAdmin($request);
        $key = $this->resolveIntegrationKey($integration);
        $limit = max(1, min(50, (int) $request->query('limit', 20)));

        return response()->json([
            'integration' => $key,
            'logs' => $this->integrationLogs($key, $limit),
        ]);
    }

    /**
     * Danger zone: switch off every integration that has an on/off
     * switch (JSON). Credentials are kept.
     */
    public function disableAll(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmText($request, 'DISABLE')) {
            return $error;
        }

        $disabled = [];
        foreach (self::definitions() as $key => $definition) {
            if ((bool) $definition['canToggle']) {
                $this->applyToggle($key, false);
                $disabled[] = $key;
            }
        }
        $this->finalizeSettingsWrite();

        $this->recordIntegrationEvent('system.integrations_disabled_all', $request, ['integrations' => $disabled]);

        return response()->json([
            'message' => count($disabled).' integrations with an on/off switch are now disabled. Twilio, outbound email and launch automation have no switch and stay active while configured.',
            'integrationsTab' => $this->freshState(),
        ]);
    }

    /**
     * Danger zone: clear cached settings, config and compiled views (JSON).
     */
    public function clearCache(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $this->finalizeSettingsWrite();
        $this->recordIntegrationEvent('system.integration_cache_cleared', $request);

        return response()->json([
            'message' => 'Cached settings and configuration cleared. Every integration now reads its saved values fresh.',
            'integrationsTab' => $this->freshState(),
        ]);
    }

    /**
     * Danger zone: permanently delete every stored integration secret (JSON).
     */
    public function revokeTokens(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmText($request, 'REVOKE')) {
            return $error;
        }

        $removed = 0;
        foreach (self::SECRET_SETTING_KEYS as $settingKey) {
            if (Setting::query()->where('key', $settingKey)->exists()) {
                $removed++;
            }
            Setting::forget($settingKey);
        }

        // Turnstile's secret lives in the .env file rather than the
        // settings table. Turnstile is switched off with it: left on with no
        // secret, every sign-in on this server fails the security check,
        // software admins included, and only an edit to .env gets anyone in.
        $this->updateEnvFile('CLOUDFLARE_SECRETKEY', '');
        $this->updateEnvFile('CLOUDFLARE_TURNSTILE_ENABLED', 'false');
        config([
            'services.cloudflare_turnstile.secret' => '',
            'services.cloudflare_turnstile.enabled' => false,
        ]);

        $this->finalizeSettingsWrite();
        $this->recordIntegrationEvent('system.integration_tokens_revoked', $request, ['secrets_removed' => $removed]);

        $state = $this->freshState();
        $this->forgetSettingCacheEntries(self::SECRET_SETTING_KEYS);

        return response()->json([
            'message' => 'All stored integration secrets were deleted. Every integration needs new credentials before it can connect again. Turnstile is switched off until its keys are added again.',
            'integrationsTab' => $state,
        ]);
    }

    /**
     * Danger zone: remove every saved integration setting so the values
     * from the server configuration apply again (JSON).
     */
    public function reset(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($error = $this->requireConfirmText($request, 'DELETE')) {
            return $error;
        }

        $keys = $this->allManagedSettingKeys();
        foreach ($keys as $settingKey) {
            Setting::forget($settingKey);
        }

        $this->finalizeSettingsWrite();
        $this->recordIntegrationEvent('system.integrations_reset', $request, ['keys_removed' => count($keys)]);

        $state = $this->freshState();

        // Building the state above re-cached Setting defaults using this
        // request's boot-time config. Purge those entries so the next
        // request recomputes them from the server configuration.
        $this->forgetSettingCacheEntries($keys);

        return response()->json([
            'message' => 'All saved integration settings were removed. The values from the server configuration apply again from the next request.',
            'integrationsTab' => $state,
        ]);
    }

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        $integrations = $this->integrationsPayload();

        return [
            'integrations' => $integrations,
            'categories' => $this->categoriesPayload($integrations),
            'overview' => $this->overview($integrations),
            'webhooks' => $this->webhooksPayload(),
            'apiKeys' => $this->apiKeysPayload(),
            'health' => $this->healthReport($integrations),
            'activity' => $this->recentActivity(6),
            'managed' => $this->managedStates(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function integrationsPayload(): array
    {
        $rows = [];

        foreach (self::definitions() as $key => $definition) {
            $configured = $this->isConfigured($key);
            $enabled = $this->enabledState($key);
            $lastTest = $this->lastTest($key);

            $status = $this->statusFor($definition, $configured, $enabled);
            $health = $this->healthFor($status, $lastTest);

            $rows[] = [
                'key' => $key,
                'name' => $definition['name'],
                'description' => $definition['description'],
                'category' => $definition['category'],
                'categoryLabel' => self::CATEGORIES[$definition['category']],
                'icon' => $definition['icon'],
                'accent' => $definition['accent'],
                'canToggle' => (bool) $definition['canToggle'],
                'enabled' => $enabled,
                'configured' => $configured,
                'status' => $status,
                'health' => $health,
                'lastTest' => $lastTest,
                'lastConfiguredAt' => $this->lastConfiguredAt($definition['settingKeys']),
                'lastActivityAt' => $this->lastActivityAt($key),
                'fields' => $this->fieldsFor($key),
                'webhookProviders' => $this->webhookProvidersFor($key),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $integrations
     * @return array<int, array<string, mixed>>
     */
    private function categoriesPayload(array $integrations): array
    {
        $categories = [];
        foreach (self::CATEGORIES as $key => $label) {
            $members = array_values(array_filter($integrations, fn (array $row): bool => $row['category'] === $key));
            $categories[] = [
                'key' => $key,
                'label' => $label,
                'count' => count($members),
                'active' => count(array_filter($members, fn (array $row): bool => $row['status'] === 'active')),
            ];
        }

        return $categories;
    }

    /**
     * @param  array<int, array<string, mixed>>  $integrations
     * @return array<string, mixed>
     */
    private function overview(array $integrations): array
    {
        $days = self::METRICS_WINDOW_DAYS;

        $email = $this->emailStats($days);
        $emailPrev = $this->emailStats($days, $days);
        $sms = $this->smsStats($days);
        $smsPrev = $this->smsStats($days, $days);
        $webhooks = $this->webhookStats($days);
        $webhooksPrev = $this->webhookStats($days, $days);
        $paymentFailures = $this->paymentFailureCount($days);
        $paymentFailuresPrev = $this->paymentFailureCount($days, $days);

        $successful = $email['sent'] + $sms['total'] + $webhooks['processed'];
        $successfulPrev = $emailPrev['sent'] + $smsPrev['total'] + $webhooksPrev['processed'];
        $failed = $email['failed'] + $webhooks['failed'] + $paymentFailures;
        $failedPrev = $emailPrev['failed'] + $webhooksPrev['failed'] + $paymentFailuresPrev;

        $durations = [];
        foreach ($integrations as $row) {
            $duration = (int) ($row['lastTest']['durationMs'] ?? 0);
            if ($duration > 0) {
                $durations[] = $duration;
            }
        }

        return [
            'windowDays' => $days,
            'totalIntegrations' => count($integrations),
            'activeIntegrations' => count(array_filter($integrations, fn (array $row): bool => $row['status'] === 'active')),
            'inactiveIntegrations' => count(array_filter($integrations, fn (array $row): bool => $row['status'] !== 'active')),
            'successfulCalls' => $this->metricWithTrend($successful, $successfulPrev),
            'failedCalls' => $this->metricWithTrend($failed, $failedPrev),
            'avgResponseMs' => $durations === [] ? null : (int) round(array_sum($durations) / count($durations)),
            'avgResponseSamples' => count($durations),
            'webhookEvents' => $this->metricWithTrend($webhooks['total'], $webhooksPrev['total']),
        ];
    }

    /**
     * @return array{value: int, previous: int, trendPct: float|null}
     */
    private function metricWithTrend(int $value, int $previous): array
    {
        return [
            'value' => $value,
            'previous' => $previous,
            'trendPct' => $previous > 0 ? round(($value - $previous) / $previous * 100, 1) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function webhooksPayload(): array
    {
        $days = self::METRICS_WINDOW_DAYS;
        $twilioConfigured = $this->isConfigured('twilio');
        $mailcowSecretSet = $this->hasSettingOrConfig('mail.mailcow.inbound.webhook_secret', '');

        $endpoints = [
            [
                'key' => 'stripe',
                'integration' => 'stripe',
                'label' => 'Stripe events',
                'url' => route('webhooks.stripe'),
                'secretSet' => trim((string) (Setting::get('services.stripe.webhook_secret', config('services.stripe.webhook_secret', '')) ?? '')) !== '',
                'secretHint' => 'Verified with the Stripe webhook signing secret.',
            ],
            [
                'key' => 'gocardless',
                'integration' => 'stripe',
                'label' => 'GoCardless events',
                'url' => route('webhooks.gocardless'),
                'secretSet' => null,
                'secretHint' => 'Verified per gym with each gym\'s GoCardless webhook secret.',
            ],
            [
                'key' => 'twilio_inbound',
                'integration' => 'twilio',
                'label' => 'Twilio inbound SMS',
                'url' => route('webhooks.twilio.inbound'),
                'secretSet' => $twilioConfigured,
                'secretHint' => 'Requests are verified with the Twilio auth token signature.',
            ],
            [
                'key' => 'twilio_status',
                'integration' => 'twilio',
                'label' => 'Twilio delivery status',
                'url' => route('webhooks.twilio.status'),
                'secretSet' => $twilioConfigured,
                'secretHint' => 'Requests are verified with the Twilio auth token signature.',
            ],
            [
                'key' => 'mailcow_inbound',
                'integration' => 'mailcow_inbound',
                'label' => 'Mailcow inbound mail',
                'url' => null,
                'secretSet' => $mailcowSecretSet,
                'secretHint' => 'Verified with the inbound webhook secret set on the Inbound Email integration.',
            ],
        ];

        $receiptProviders = $this->webhookReceiptsByProvider($days);
        $totalEvents = 0;
        $totalFailed = 0;
        foreach ($endpoints as $index => $endpoint) {
            $stats = $receiptProviders[$this->receiptProviderFor($endpoint['key'])] ?? null;
            $endpoints[$index]['events'] = $stats['total'] ?? null;
            $endpoints[$index]['failed'] = $stats['failed'] ?? null;
            $endpoints[$index]['successRate'] = ($stats && $stats['total'] > 0)
                ? round(($stats['total'] - $stats['failed']) / $stats['total'] * 100, 1)
                : null;
            $endpoints[$index]['lastDeliveryAt'] = $stats['lastAt'] ?? null;
            $totalEvents += (int) ($stats['total'] ?? 0);
            $totalFailed += (int) ($stats['failed'] ?? 0);
        }

        return [
            'windowDays' => $days,
            'totalEndpoints' => count($endpoints),
            'activeEndpoints' => count(array_filter($endpoints, fn (array $row): bool => ($row['secretSet'] ?? null) !== false)),
            'events' => $totalEvents,
            'failed' => $totalFailed,
            'successRate' => $totalEvents > 0 ? round(($totalEvents - $totalFailed) / $totalEvents * 100, 1) : null,
            'endpoints' => $endpoints,
        ];
    }

    private function receiptProviderFor(string $endpointKey): string
    {
        return match ($endpointKey) {
            'stripe' => 'stripe',
            'gocardless' => 'gocardless',
            default => $endpointKey,
        };
    }

    /**
     * @return array<string, array{total: int, failed: int, lastAt: string|null}>
     */
    private function webhookReceiptsByProvider(int $days): array
    {
        try {
            if (! Schema::hasTable('payment_webhook_receipts')) {
                return [];
            }

            $rows = PaymentWebhookReceipt::query()
                ->where('created_at', '>=', now()->subDays($days))
                ->selectRaw("provider, COUNT(*) as total, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, MAX(created_at) as last_at")
                ->groupBy('provider')
                ->get();

            $byProvider = [];
            foreach ($rows as $row) {
                $byProvider[strtolower((string) $row->provider)] = [
                    'total' => (int) $row->total,
                    'failed' => (int) $row->failed,
                    'lastAt' => $row->last_at ? (string) $row->last_at : null,
                ];
            }

            return $byProvider;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Stored credentials, masked. Secrets are never returned — only
     * whether they are set and when they last changed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function apiKeysPayload(): array
    {
        $publishableKey = trim((string) (Setting::get('services.stripe.key', config('services.stripe.key', '')) ?? ''));

        $keys = [
            [
                'key' => 'stripe_publishable',
                'label' => 'Stripe Publishable Key',
                'integration' => 'stripe',
                'kind' => 'public',
                'value' => $publishableKey,
                'set' => $publishableKey !== '',
                'updatedAt' => $this->settingUpdatedAt('services.stripe.key'),
            ],
        ];

        $secretEntries = [
            ['stripe_secret', 'Stripe Secret Key', 'stripe', 'services.stripe.secret'],
            ['stripe_webhook', 'Stripe Webhook Secret', 'stripe', 'services.stripe.webhook_secret'],
            ['twilio_token', 'Twilio Auth Token', 'twilio', 'services.twilio.auth_token'],
            ['mailcast_token', 'Mailcast API Token', 'mailcast', 'services.mailcast.api_token'],
            ['cloudflare_token', 'Cloudflare API Token', 'cloudflare_saas', 'cluster.cloudflare.api_token'],
            ['nodepanel_token', 'NodePanel API Token', 'launch_automation', 'cluster.launch.nodepanel.api_token'],
            ['github_token', 'GitHub API Token', 'launch_automation', 'cluster.launch.github.api_token'],
            ['mailcow_api_key', 'Mailcow API Key', 'mailcow_inbound', 'services.mailcow.provisioning.api_key'],
        ];

        foreach ($secretEntries as [$key, $label, $integration, $settingKey]) {
            $keys[] = [
                'key' => $key,
                'label' => $label,
                'integration' => $integration,
                'kind' => 'secret',
                'value' => null,
                'set' => $this->hasSettingOrConfig($settingKey, $this->configFallbackKey($settingKey)),
                'updatedAt' => $this->settingUpdatedAt($settingKey),
            ];
        }

        return $keys;
    }

    private function configFallbackKey(string $settingKey): string
    {
        // Most integration settings share their key with a config path;
        // cluster launch settings have no config fallback.
        return str_starts_with($settingKey, 'cluster.launch.') ? '' : $settingKey;
    }

    /**
     * @param  array<int, array<string, mixed>>  $integrations
     * @return array<string, mixed>
     */
    private function healthReport(array $integrations): array
    {
        $breakdown = ['healthy' => 0, 'warning' => 0, 'critical' => 0, 'inactive' => 0];
        foreach ($integrations as $row) {
            $bucket = match ($row['health']) {
                'excellent', 'good' => 'healthy',
                'warning' => 'warning',
                'critical' => 'critical',
                default => 'inactive',
            };
            $breakdown[$bucket]++;
        }

        $active = array_values(array_filter($integrations, fn (array $row): bool => $row['status'] === 'active'));
        $tested = array_values(array_filter($active, fn (array $row): bool => is_array($row['lastTest'])));
        $passing = array_values(array_filter($tested, fn (array $row): bool => (bool) ($row['lastTest']['ok'] ?? false)));

        $checks = [];

        $checks[] = [
            'key' => 'connectivity',
            'label' => 'API connectivity',
            'status' => $tested === [] ? 'unknown' : (count($passing) === count($tested) ? 'pass' : 'fail'),
            'detail' => $tested === []
                ? 'No connection test has run yet — open an integration and run Test Connection.'
                : count($passing).' of '.count($tested).' tested integrations passed their last connection test.',
        ];

        $configured = count(array_filter($integrations, fn (array $row): bool => $row['configured']));
        $checks[] = [
            'key' => 'credentials',
            'label' => 'Credentials configured',
            'status' => $configured === count($integrations) ? 'pass' : ($configured > 0 ? 'warn' : 'fail'),
            'detail' => $configured.' of '.count($integrations).' integrations have credentials configured.',
        ];

        $webhooks = $this->webhooksPayload();
        $secretsMissing = count(array_filter(
            $webhooks['endpoints'],
            fn (array $row): bool => ($row['secretSet'] ?? null) === false
        ));
        $checks[] = [
            'key' => 'webhooks',
            'label' => 'Webhook signing',
            'status' => $secretsMissing === 0 ? 'pass' : 'warn',
            'detail' => $secretsMissing === 0
                ? 'Every webhook endpoint that needs a signing secret has one.'
                : $secretsMissing.' webhook '.Str::plural('endpoint', $secretsMissing).' cannot verify signatures yet.',
        ];

        $email = $this->emailStats(self::METRICS_WINDOW_DAYS);
        $emailTotal = $email['sent'] + $email['failed'];
        $failRate = $emailTotal > 0 ? $email['failed'] / $emailTotal * 100 : null;
        $checks[] = [
            'key' => 'delivery_failures',
            'label' => 'Delivery failures',
            'status' => $failRate === null ? 'unknown' : ($failRate < 5 ? 'pass' : ($failRate < 15 ? 'warn' : 'fail')),
            'detail' => $failRate === null
                ? 'No email deliveries in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : number_format($failRate, 1).'% of the last '.self::METRICS_WINDOW_DAYS.' days\' emails failed.',
        ];

        $webhookFailed = (int) $webhooks['failed'];
        $checks[] = [
            'key' => 'webhook_failures',
            'label' => 'Webhook deliveries',
            'status' => $webhooks['events'] === 0 ? 'unknown' : ($webhookFailed === 0 ? 'pass' : 'warn'),
            'detail' => $webhooks['events'] === 0
                ? 'No webhook events in the last '.self::METRICS_WINDOW_DAYS.' days.'
                : $webhookFailed.' of '.$webhooks['events'].' webhook events failed in the last '.self::METRICS_WINDOW_DAYS.' days.',
        ];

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
            'breakdown' => $breakdown,
            'checks' => $checks,
            'computedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * Recent integration activity, newest first: audit events plus real
     * delivery/webhook rows.
     *
     * @return array<int, array<string, mixed>>
     */
    private function recentActivity(int $limit): array
    {
        $items = [];

        try {
            if (Schema::hasTable('audit_logs')) {
                $items = AuditLog::withoutGymScope()
                    ->whereIn('event', self::INTEGRATION_EVENT_KEYS)
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(function (AuditLog $log): array {
                        $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                            ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];
                        $integration = (string) data_get($log->new_values, 'integration', '');

                        return [
                            'id' => 'evt-'.$log->id,
                            'integration' => $integration,
                            'title' => $meta['title'],
                            'detail' => trim(($integration !== '' ? (self::definitions()[$integration]['name'] ?? $integration).' — ' : '').(string) ($log->user?->email ?? '')),
                            'severity' => match ($meta['tone']) {
                                'red' => 'danger',
                                'amber' => 'warning',
                                default => 'ok',
                            },
                            'createdAt' => $log->created_at?->toIso8601String(),
                        ];
                    })
                    ->all();
            }
        } catch (\Throwable) {
            $items = [];
        }

        try {
            if (Schema::hasTable('email_logs')) {
                $emailItems = EmailLog::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (EmailLog $log): array => [
                        'id' => 'email-'.$log->id,
                        'integration' => 'mail_outbound',
                        'title' => in_array((string) $log->status, [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED], true)
                            ? 'Email failed'
                            : 'Email sent',
                        'detail' => Str::limit(trim((string) $log->subject), 60),
                        'severity' => in_array((string) $log->status, [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED], true) ? 'danger' : 'ok',
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ])
                    ->all();
                $items = array_merge($items, $emailItems);
            }
        } catch (\Throwable) {
            // Email history is optional on this node.
        }

        try {
            if (Schema::hasTable('payment_webhook_receipts')) {
                $webhookItems = PaymentWebhookReceipt::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (PaymentWebhookReceipt $receipt): array => [
                        'id' => 'wh-'.$receipt->id,
                        'integration' => 'stripe',
                        'title' => (string) $receipt->status === 'failed'
                            ? ucfirst((string) $receipt->provider).' webhook failed'
                            : ucfirst((string) $receipt->provider).' webhook received',
                        'detail' => (string) $receipt->event_type,
                        'severity' => (string) $receipt->status === 'failed' ? 'danger' : 'ok',
                        'createdAt' => $receipt->created_at?->toIso8601String(),
                    ])
                    ->all();
                $items = array_merge($items, $webhookItems);
            }
        } catch (\Throwable) {
            // Webhook receipts are optional on this node.
        }

        usort($items, fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));

        return array_slice($items, 0, $limit);
    }

    /**
     * Controls from the reference design the backend cannot honour,
     * reported honestly instead of rendered as fake controls.
     *
     * @return array<string, array{reason: string}>
     */
    private function managedStates(): array
    {
        return [
            'webhook_payloads' => [
                'reason' => 'Webhook payloads are not stored — only a hash for de-duplication — so payloads cannot be viewed or replayed from here.',
            ],
            'webhook_retry' => [
                'reason' => 'Stripe, GoCardless and Twilio retry failed deliveries from their side on their own schedules.',
            ],
            'issued_api_keys' => [
                'reason' => 'The platform does not issue its own public API keys. The keys listed here are the stored credentials for outbound integrations.',
            ],
            'permissions' => [
                'reason' => 'Integration scopes and permissions are granted in each provider\'s dashboard when the token is created.',
            ],
            'sync_schedules' => [
                'reason' => 'Integrations deliver events over webhooks as they happen — there is no polling schedule to configure.',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Per-integration state
    // ------------------------------------------------------------------

    private function resolveIntegrationKey(string $integration): string
    {
        $key = strtolower(trim($integration));
        if (! array_key_exists($key, self::definitions())) {
            abort(404, "Unknown integration '{$key}'.");
        }

        return $key;
    }

    private function isConfigured(string $key): bool
    {
        return match ($key) {
            'twilio' => trim((string) (Setting::get('services.twilio.account_sid', config('services.twilio.account_sid', '')) ?? '')) !== ''
                && $this->hasTwilioAuthTokenConfigured(),
            'stripe' => trim((string) (Setting::get('services.stripe.secret', config('services.stripe.secret', '')) ?? '')) !== '',
            'mail_outbound' => trim((string) (Setting::get('mail.mailers.mailcow.host', config('mail.mailers.mailcow.host', '')) ?? '')) !== '',
            'mailcow_inbound' => app(MailcowInboundSettingsService::class)->adminRuntimeReady()
                || $this->hasMailcowApiKeyConfigured(),
            'mailcast' => $this->hasSettingOrConfig('services.mailcast.api_token', 'services.mailcast.api_token'),
            'google_analytics' => GoogleAnalyticsTag::isValidMeasurementId(GoogleAnalyticsTag::platformSettings()['measurement_id']),
            'turnstile' => trim((string) config('services.cloudflare_turnstile.sitekey', '')) !== ''
                && trim((string) config('services.cloudflare_turnstile.secret', '')) !== '',
            'cloudflare_saas' => trim((string) (Setting::get('cluster.cloudflare.zone_id', config('cluster.cloudflare.zone_id', '')) ?? '')) !== ''
                && $this->hasCloudflareApiTokenConfigured(),
            'launch_automation' => trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? '')) !== ''
                || trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? '')) !== ''
                || trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? '')) !== '',
        };
    }

    private function enabledState(string $key): ?bool
    {
        return match ($key) {
            'stripe' => filter_var(Setting::get('services.stripe.billing_enabled', config('services.stripe.billing_enabled', false)), FILTER_VALIDATE_BOOLEAN),
            'mailcast' => filter_var(Setting::get('services.mailcast.enabled', config('services.mailcast.enabled', false)), FILTER_VALIDATE_BOOLEAN),
            'google_analytics' => GoogleAnalyticsTag::platformSettings()['enabled'],
            'turnstile' => (bool) config('services.cloudflare_turnstile.enabled', false),
            'cloudflare_saas' => filter_var(Setting::get('cluster.cloudflare.enabled', config('cluster.cloudflare.enabled', false)), FILTER_VALIDATE_BOOLEAN),
            'mailcow_inbound' => filter_var(Setting::get('services.mailcow.provisioning.enabled', config('services.mailcow.provisioning.enabled', false)), FILTER_VALIDATE_BOOLEAN),
            default => null,
        };
    }

    private function applyToggle(string $key, bool $enabled): void
    {
        switch ($key) {
            case 'stripe':
                Setting::set('services.stripe.billing_enabled', $enabled, 'boolean');
                config(['services.stripe.billing_enabled' => $enabled]);
                break;
            case 'mailcast':
                Setting::set('services.mailcast.enabled', $enabled, 'boolean');
                config(['services.mailcast.enabled' => $enabled]);
                break;
            case 'google_analytics':
                Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, $enabled, 'boolean');
                config(['services.google_analytics.enabled' => $enabled]);
                break;
            case 'turnstile':
                $this->updateEnvFile('CLOUDFLARE_TURNSTILE_ENABLED', $enabled ? 'true' : 'false');
                config(['services.cloudflare_turnstile.enabled' => $enabled]);
                break;
            case 'cloudflare_saas':
                Setting::set('cluster.cloudflare.enabled', $enabled, 'boolean');
                config(['cluster.cloudflare.enabled' => $enabled]);
                break;
            case 'mailcow_inbound':
                Setting::set('services.mailcow.provisioning.enabled', $enabled, 'boolean');
                config(['services.mailcow.provisioning.enabled' => $enabled]);
                break;
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function statusFor(array $definition, bool $configured, ?bool $enabled): string
    {
        if ((bool) $definition['canToggle'] && $enabled === false) {
            return 'inactive';
        }

        return $configured ? 'active' : 'not_configured';
    }

    /**
     * @param  array<string, mixed>|null  $lastTest
     */
    private function healthFor(string $status, ?array $lastTest): string
    {
        if ($status !== 'active') {
            return 'inactive';
        }

        if (! is_array($lastTest)) {
            return 'warning';
        }

        if (! (bool) ($lastTest['ok'] ?? false)) {
            return 'critical';
        }

        $testedAt = strtotime((string) ($lastTest['testedAt'] ?? ''));

        return ($testedAt !== false && $testedAt >= now()->subDays(7)->getTimestamp()) ? 'excellent' : 'good';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastTest(string $key): ?array
    {
        $stored = Setting::get(self::LAST_TEST_PREFIX.$key);
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        return is_array($stored) ? $stored : null;
    }

    /**
     * @param  array<int, string>  $settingKeys
     */
    private function lastConfiguredAt(array $settingKeys): ?string
    {
        if ($settingKeys === []) {
            return null;
        }

        try {
            $latest = Setting::query()->whereIn('key', $settingKeys)->max('updated_at');

            return $latest ? (string) $latest : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function lastActivityAt(string $key): ?string
    {
        try {
            return match ($key) {
                'twilio' => optional(SmsMessage::query()->latest('created_at')->first())->created_at?->toIso8601String(),
                'stripe' => (string) (PaymentWebhookReceipt::query()->where('provider', 'stripe')->max('created_at') ?: '') ?: null,
                'mail_outbound' => (string) (EmailLog::query()->max('created_at') ?: '') ?: null,
                default => null,
            };
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasSettingOrConfig(string $settingKey, string $configKey): bool
    {
        $settingExists = Setting::query()->where('key', $settingKey)->exists();
        if ($settingExists) {
            $value = Setting::get($settingKey);

            return is_string($value) && trim($value) !== '';
        }

        return $configKey !== '' && trim((string) config($configKey, '')) !== '';
    }

    private function settingUpdatedAt(string $settingKey): ?string
    {
        try {
            $row = Setting::query()->where('key', $settingKey)->first();

            return $row?->updated_at?->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, string>
     */
    private function allManagedSettingKeys(): array
    {
        $keys = [];
        foreach (self::definitions() as $key => $definition) {
            $keys = array_merge($keys, $definition['settingKeys']);
            $keys[] = self::LAST_TEST_PREFIX.$key;
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function forgetSettingCacheEntries(array $keys): void
    {
        foreach ($keys as $key) {
            Cache::forget("setting.{$key}");
        }
    }

    // ------------------------------------------------------------------
    // Field schemas (drawer forms)
    // ------------------------------------------------------------------

    /**
     * Field schema for one integration's configure drawer. Secret fields
     * carry `set` instead of a value; blank submissions keep the saved
     * secret (matching the legacy endpoints' resolveSecretInput()).
     *
     * @return array<int, array<string, mixed>>
     */
    private function fieldsFor(string $key): array
    {
        $text = fn (string $name, string $label, string $value, array $extra = []): array => array_merge([
            'name' => $name,
            'label' => $label,
            'type' => 'text',
            'value' => $value,
        ], $extra);

        $secret = fn (string $name, string $label, bool $set, array $extra = []): array => array_merge([
            'name' => $name,
            'label' => $label,
            'type' => 'secret',
            'set' => $set,
        ], $extra);

        $bool = fn (string $name, string $label, bool $value, array $extra = []): array => array_merge([
            'name' => $name,
            'label' => $label,
            'type' => 'boolean',
            'value' => $value,
        ], $extra);

        switch ($key) {
            case 'twilio':
                return [
                    $text('account_sid', 'Account SID', (string) (Setting::get('services.twilio.account_sid', config('services.twilio.account_sid', '')) ?? '')),
                    $secret('auth_token', 'Auth Token', $this->hasTwilioAuthTokenConfigured(), ['clearName' => 'auth_token_clear']),
                    $text('webhook_base_url', 'Webhook Base URL', (string) (Setting::get('services.twilio.webhook_base_url', config('services.twilio.webhook_base_url', '')) ?? ''), ['help' => 'Where Twilio sends replies and delivery reports for gyms on the admin node. Gyms on other nodes use the address of their own node.']),
                    $text('platform_sender', 'Platform Sender ID', (string) (Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')) ?? ''), ['help' => 'Up to 11 characters.']),
                    $text('platform_messaging_service_sid', 'Messaging Service SID', (string) (Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', '')) ?? '')),
                ];

            case 'stripe':
                return [
                    $bool('stripe_billing_enabled', 'Platform billing enabled', (bool) $this->enabledState('stripe')),
                    $text('stripe_publishable_key', 'Publishable Key', trim((string) (Setting::get('services.stripe.key', config('services.stripe.key', '')) ?? '')), ['placeholder' => 'pk_live_…']),
                    $secret('stripe_secret_key', 'Secret Key', trim((string) (Setting::get('services.stripe.secret', config('services.stripe.secret', '')) ?? '')) !== ''),
                    $secret('stripe_webhook_secret', 'Webhook Signing Secret', trim((string) (Setting::get('services.stripe.webhook_secret', config('services.stripe.webhook_secret', '')) ?? '')) !== ''),
                ];

            case 'mail_outbound':
                $mailcowConfig = (array) config('mail.mailers.mailcow', []);

                return [
                    $text('mail_from_address', 'From Address', (string) (Setting::get('mail_from_address', config('mail.from.address')) ?? ''), ['inputType' => 'email']),
                    $text('mail_from_name', 'From Name', (string) (Setting::get('mail_from_name', config('mail.from.name')) ?? '')),
                    [
                        'name' => 'platform_mailer',
                        'label' => 'Platform Mailer',
                        'type' => 'select',
                        'value' => (string) Setting::get('mail.platform_mailer', $this->defaultPlatformMailer()),
                        'options' => $this->platformMailerChoices(),
                    ],
                    $text('mailcow_host', 'SMTP Host', (string) (Setting::get('mail.mailers.mailcow.host', $mailcowConfig['host'] ?? '') ?? '')),
                    $text('mailcow_port', 'SMTP Port', (string) Setting::get('mail.mailers.mailcow.port', $mailcowConfig['port'] ?? 587), ['inputType' => 'number']),
                    $text('mailcow_username', 'SMTP Username', (string) (Setting::get('mail.mailers.mailcow.username', $mailcowConfig['username'] ?? '') ?? '')),
                    $secret('mailcow_password', 'SMTP Password', $this->hasMailcowPasswordConfigured(), ['clearName' => 'mailcow_password_clear']),
                    [
                        'name' => 'mailcow_scheme',
                        'label' => 'Encryption',
                        'type' => 'select',
                        'value' => (string) Setting::get('mail.mailers.mailcow.scheme', $mailcowConfig['scheme'] ?? 'smtp'),
                        'options' => ['smtp', 'smtps'],
                        'help' => 'smtp = STARTTLS, smtps = SSL/TLS.',
                    ],
                    $text('mailcow_timeout', 'Timeout (seconds)', (string) Setting::get('mail.mailers.mailcow.timeout', $mailcowConfig['timeout'] ?? 60), ['inputType' => 'number']),
                    $text('mailcow_ehlo_domain', 'EHLO Domain', (string) (Setting::get('mail.mailers.mailcow.local_domain', $mailcowConfig['local_domain'] ?? '') ?? '')),
                ];

            case 'mailcow_inbound':
                $runtime = app(MailcowInboundSettingsService::class)->adminRuntimeSettings();
                $provisioningConfig = (array) config('services.mailcow.provisioning', []);

                return [
                    $text('mailcow_inbound_platform_domain', 'Platform Domain', (string) ($runtime['platform_domain'] ?? '')),
                    $text('mailcow_inbound_mx_host', 'MX Host', (string) ($runtime['mx_host'] ?? '')),
                    $text('mailcow_inbound_storage_path', 'Storage Path', (string) ($runtime['storage_path'] ?? 'mailcow-inbound')),
                    $secret('mailcow_inbound_webhook_secret', 'Inbound Webhook Secret', (bool) ($runtime['webhook_secret_set'] ?? false)),
                    $bool('mailcow_provisioning_enabled', 'Mailbox provisioning enabled', (bool) $this->enabledState('mailcow_inbound')),
                    $text('mailcow_api_base_url', 'Mailcow API Base URL', (string) Setting::get('services.mailcow.provisioning.base_url', $provisioningConfig['base_url'] ?? '')),
                    $secret('mailcow_api_key', 'Mailcow API Key', $this->hasMailcowApiKeyConfigured(), ['clearName' => 'mailcow_api_key_clear']),
                    $text('mailcow_server_ipv4', 'Server IPv4', (string) (Setting::get('services.mailcow.provisioning.server_ipv4', $provisioningConfig['server_ipv4'] ?? '') ?? '')),
                    $text('mailcow_server_ipv6', 'Server IPv6', (string) (Setting::get('services.mailcow.provisioning.server_ipv6', $provisioningConfig['server_ipv6'] ?? '') ?? '')),
                    $text('mailcow_smtp_tlsa_value', 'SMTP TLSA Value', (string) (Setting::get('services.mailcow.provisioning.smtp_tlsa_value', $provisioningConfig['smtp_tlsa_value'] ?? '') ?? '')),
                    $text('mailcow_tenant_reply_local_part', 'Reply Local Part', (string) Setting::get('services.mailcow.provisioning.reply_local_part', $provisioningConfig['reply_local_part'] ?? 'reply')),
                    $bool('mailcow_tenant_catch_all_enabled', 'Catch-all mailbox', filter_var(Setting::get('services.mailcow.provisioning.catch_all_enabled', $provisioningConfig['catch_all_enabled'] ?? true), FILTER_VALIDATE_BOOLEAN)),
                    $text('mailcow_tenant_local_parts', 'Tenant Local Parts', $this->formatLocalPartsForField(), ['help' => 'Comma-separated, e.g. reply, support.']),
                ];

            case 'mailcast':
                return [
                    $bool('mailcast_enabled', 'Mailcast enabled', (bool) $this->enabledState('mailcast')),
                    $text('mailcast_base_url', 'Base URL', (string) Setting::get('services.mailcast.base_url', config('services.mailcast.base_url', 'https://mailcast.co'))),
                    $secret('mailcast_api_token', 'API Token', $this->hasSettingOrConfig('services.mailcast.api_token', 'services.mailcast.api_token'), ['clearName' => 'mailcast_api_token_clear']),
                    $text('mailcast_timeout', 'Timeout (seconds)', (string) max(5, (int) Setting::get('services.mailcast.timeout', config('services.mailcast.timeout', 15))), ['inputType' => 'number']),
                ];

            case 'google_analytics':
                $googleAnalytics = GoogleAnalyticsTag::platformSettings();

                return [
                    $bool('google_analytics_enabled', 'Google Analytics enabled', $googleAnalytics['enabled']),
                    $text('google_analytics_measurement_id', 'Measurement ID', $googleAnalytics['measurement_id'], [
                        'placeholder' => 'G-XXXXXXXXXX',
                        'help' => 'In Google Analytics: Admin → Data streams → your web stream.',
                    ]),
                ];

            case 'turnstile':
                return [
                    $bool('cloudflare_turnstile_enabled', 'Turnstile enabled', (bool) config('services.cloudflare_turnstile.enabled', false)),
                    $text('cloudflare_sitekey', 'Site Key', (string) config('services.cloudflare_turnstile.sitekey', '')),
                    $secret('cloudflare_secretkey', 'Secret Key', trim((string) config('services.cloudflare_turnstile.secret', '')) !== ''),
                ];

            case 'cloudflare_saas':
                return [
                    $bool('cloudflare_saas_enabled', 'Cloudflare SaaS enabled', (bool) $this->enabledState('cloudflare_saas')),
                    $text('cloudflare_saas_zone_id', 'Zone ID', (string) (Setting::get('cluster.cloudflare.zone_id', config('cluster.cloudflare.zone_id', '')) ?? '')),
                    $text('cloudflare_account_id', 'Account ID', (string) (Setting::get('cluster.cloudflare.account_id', config('cluster.cloudflare.account_id', '')) ?? '')),
                    $text('cloudflare_saas_base_domain', 'Base Domain', (string) Setting::get('cluster.cloudflare.base_domain', config('cluster.cloudflare.base_domain', 'gyms.software'))),
                    $text('cloudflare_saas_fallback_origin', 'Fallback Origin', (string) (Setting::get('cluster.cloudflare.fallback_origin', config('cluster.cloudflare.fallback_origin', '')) ?? ''), [
                        'help' => 'The zone\'s Fallback Origin as set in Cloudflare under SSL/TLS → Custom Hostnames, for example app.gyms.software. Gyms on the admin node reach it through Cloudflare\'s Default origin server, so change it in Cloudflare first and copy the name here.',
                    ]),
                    $secret('cloudflare_saas_api_token', 'API Token', $this->hasCloudflareApiTokenConfigured(), ['clearName' => 'cloudflare_saas_api_token_clear']),
                    $secret('cloudflare_tunnel_api_token', 'Tunnel API Token', $this->hasCloudflareTunnelApiTokenConfigured(), ['clearName' => 'cloudflare_tunnel_api_token_clear']),
                ];

            case 'launch_automation':
                $launchConfig = app(ServerNodeLaunchConfigService::class);
                $repo = $launchConfig->githubDefaultRepo();
                $nodePanelDefaults = $launchConfig->nodePanelDefaults();

                return [
                    $text('launch_nodepanel_base_url', 'NodePanel Base URL', $launchConfig->nodePanelBaseUrl()),
                    $secret('launch_nodepanel_api_token', 'NodePanel API Token', trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? '')) !== '', ['clearName' => 'launch_nodepanel_api_token_clear']),
                    $secret('launch_vultr_shared_api_token', 'Vultr Shared API Token', trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? '')) !== '', ['clearName' => 'launch_vultr_shared_api_token_clear']),
                    [
                        'name' => 'launch_vultr_accounts_json',
                        'label' => 'Vultr Accounts (JSON)',
                        'type' => 'textarea',
                        'value' => json_encode($launchConfig->maskedVultrAccounts(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]',
                        'help' => 'Tokens are masked — leave them masked to keep the saved values.',
                    ],
                    $secret('launch_github_api_token', 'GitHub API Token', trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? '')) !== '', ['clearName' => 'launch_github_api_token_clear']),
                    $text('launch_github_default_repo_owner', 'GitHub Repo Owner', (string) ($repo['owner'] ?? '')),
                    $text('launch_github_default_repo_name', 'GitHub Repo Name', (string) ($repo['name'] ?? '')),
                    $text('launch_github_default_repo_branch', 'GitHub Repo Branch', (string) ($repo['branch'] ?? 'main')),
                    $text('launch_nodepanel_default_site_type', 'NodePanel Site Type', (string) ($nodePanelDefaults['siteType'] ?? 'laravel')),
                    $text('launch_nodepanel_default_php_version', 'NodePanel PHP Version', (string) ($nodePanelDefaults['phpVersion'] ?? '8.4')),
                    $text('launch_nodepanel_default_database_engine', 'NodePanel Database Engine', (string) ($nodePanelDefaults['databaseEngine'] ?? 'mariadb')),
                    $text('launch_bootstrap_ssh_username', 'Bootstrap SSH Username', $launchConfig->bootstrapSshUsername()),
                    $secret('launch_bootstrap_ssh_private_key', 'Bootstrap SSH Private Key', trim((string) (Setting::get('cluster.launch.bootstrap_ssh.private_key', '') ?? '')) !== '', [
                        'clearName' => 'launch_bootstrap_ssh_private_key_clear',
                        'multiline' => true,
                    ]),
                    $bool('launch_auto_enabled', 'Launch a node for each paid signup', $launchConfig->autoLaunchEnabled(), [
                        'help' => 'When on, a gym gets its own Vultr node in the location its owner picks during onboarding, once the signup payment has gone through.',
                    ]),
                    $text('launch_auto_vultr_account_id', 'Auto-launch Vultr Account ID', $launchConfig->autoLaunchVultrAccountId(), [
                        'help' => 'Blank uses the first Vultr account above.',
                    ]),
                    $text('launch_auto_plan', 'Auto-launch Plan', $launchConfig->autoLaunchPlan(), [
                        'help' => 'vc2-1c-1gb is the $5/month plan.',
                    ]),
                    $text('launch_auto_os_id', 'Auto-launch OS ID', $launchConfig->autoLaunchOsIdSetting(), [
                        'help' => 'Blank uses the account default, then Ubuntu (2284).',
                    ]),
                ];
        }

        return [];
    }

    private function formatLocalPartsForField(): string
    {
        $provisioningConfig = (array) config('services.mailcow.provisioning', []);
        $parts = Setting::get('services.mailcow.provisioning.local_parts', $provisioningConfig['local_parts'] ?? ['reply']);
        if (is_string($parts)) {
            $decoded = json_decode($parts, true);
            $parts = is_array($decoded) ? $decoded : [$parts];
        }

        return implode(', ', array_map('strval', is_array($parts) ? $parts : ['reply']));
    }

    /**
     * @return array<int, string>
     */
    private function webhookProvidersFor(string $key): array
    {
        return match ($key) {
            'stripe' => ['stripe', 'gocardless'],
            'twilio' => ['twilio_inbound', 'twilio_status'],
            'mailcow_inbound' => ['mailcow_inbound'],
            default => [],
        };
    }

    // ------------------------------------------------------------------
    // Connection tests without a legacy delegate
    // ------------------------------------------------------------------

    /**
     * @return array{success: bool, message: string}
     */
    private function testMailOutbound(): array
    {
        $mailer = (string) Setting::get('mail.platform_mailer', $this->defaultPlatformMailer());
        $result = app(SmtpConnectionTester::class)->test($mailer);

        return [
            'success' => (bool) $result['ok'],
            'message' => (string) $result['message'],
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function testMailcast(): array
    {
        $enabled = filter_var(Setting::get('services.mailcast.enabled', config('services.mailcast.enabled', false)), FILTER_VALIDATE_BOOLEAN);
        if (! $enabled) {
            return ['success' => false, 'message' => 'Mailcast is disabled. Enable it first, then test again.'];
        }

        $token = trim((string) (Setting::get('services.mailcast.api_token', config('services.mailcast.api_token', '')) ?? ''));
        if ($token === '') {
            return ['success' => false, 'message' => 'Mailcast test failed: no API token is configured.'];
        }

        $baseUrl = rtrim((string) Setting::get('services.mailcast.base_url', config('services.mailcast.base_url', 'https://mailcast.co')), '/');

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->withToken($token)
                ->get($baseUrl.'/api/v1/workspaces', ['per_page' => 1]);
        } catch (\Throwable) {
            return ['success' => false, 'message' => "Mailcast test failed: could not reach {$baseUrl}."];
        }

        if ($response->status() === 401 || $response->status() === 403) {
            return ['success' => false, 'message' => 'Mailcast test failed: the API token was rejected (HTTP '.$response->status().').'];
        }

        if ($response->serverError()) {
            return ['success' => false, 'message' => 'Mailcast test failed: HTTP '.$response->status().' from '.$baseUrl.'.'];
        }

        return ['success' => true, 'message' => "Mailcast is reachable at {$baseUrl} and accepted the API token."];
    }

    /**
     * Google serves the tag script for any ID, real or made up, so there is no
     * remote check worth running. This confirms the tag is on with a valid ID
     * and says where to watch hits arrive.
     *
     * @return array{success: bool, message: string}
     */
    private function testGoogleAnalytics(): array
    {
        $settings = GoogleAnalyticsTag::platformSettings();
        $measurementId = $settings['measurement_id'];

        if (! $settings['enabled']) {
            return ['success' => false, 'message' => 'Google Analytics is disabled. Enable it first, then test again.'];
        }

        if ($measurementId === '') {
            return ['success' => false, 'message' => 'Google Analytics test failed: no measurement ID is saved.'];
        }

        if (! GoogleAnalyticsTag::isValidMeasurementId($measurementId)) {
            return ['success' => false, 'message' => "Google Analytics test failed: {$measurementId} is not a measurement ID. Measurement IDs start with G-."];
        }

        return [
            'success' => true,
            'message' => "The {$measurementId} tag is on the public marketing and sign-up pages. Google can't confirm the ID from here, so open Reports → Realtime in Google Analytics and check that your own visit shows up.",
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function testMailcowInbound(): array
    {
        $service = app(MailcowInboundSettingsService::class);
        $runtime = $service->adminRuntimeSettings();
        $dnsStatus = $runtime['dns_status'] ?? null;

        if (! is_array($dnsStatus)) {
            return [
                'success' => false,
                'message' => 'Inbound email test could not run: the platform domain or MX host is missing.',
            ];
        }

        $ready = (bool) data_get($dnsStatus, 'ready', false);
        $message = trim((string) data_get($dnsStatus, 'message', ''));

        return [
            'success' => $ready,
            'message' => 'DNS check '.($ready ? 'passed' : 'failed').($message !== '' ? ': '.$message : '.'),
        ];
    }

    /**
     * Runs each configured launch sub-service test and aggregates.
     *
     * @return array{success: bool, message: string}
     */
    private function testLaunchAutomation(
        Request $request,
        NodePanelApiClient $nodePanelApiClient,
        VultrApiClient $vultrApiClient,
        GitHubDeployKeyService $gitHubDeployKeyService,
        ServerNodeLaunchConfigService $launchConfigService,
    ): array {
        $results = [];

        if (trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? '')) !== '') {
            $results['NodePanel'] = $this->testNodePanelLaunchIntegration($request, $nodePanelApiClient, $launchConfigService);
        }
        if ($launchConfigService->maskedVultrAccounts() !== []
            || trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? '')) !== '') {
            $results['Vultr'] = $this->testVultrLaunchIntegration($request, $vultrApiClient, $launchConfigService);
        }
        if (trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? '')) !== '') {
            $results['GitHub'] = $this->testGitHubLaunchIntegration($request, $gitHubDeployKeyService, $launchConfigService);
        }

        if ($results === []) {
            return [
                'success' => false,
                'message' => 'Launch automation test failed: no NodePanel, Vultr or GitHub token is configured.',
            ];
        }

        $failed = array_filter($results, fn (array $result): bool => ! ($result['success'] ?? false));
        $summary = implode(' ', array_map(
            fn (string $name, array $result): string => $name.': '.(($result['success'] ?? false) ? 'passed.' : (string) $result['message']),
            array_keys($results),
            $results
        ));

        return [
            'success' => $failed === [],
            'message' => $summary,
        ];
    }

    // ------------------------------------------------------------------
    // Metrics
    // ------------------------------------------------------------------

    /**
     * @return array{sent: int, failed: int}
     */
    private function emailStats(int $days, int $offsetDays = 0): array
    {
        try {
            if (! Schema::hasTable('email_logs')) {
                return ['sent' => 0, 'failed' => 0];
            }

            $to = now()->subDays($offsetDays);
            $from = $to->copy()->subDays($days);

            $rows = EmailLog::query()
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status');

            $failedStatuses = [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED];
            $failed = 0;
            $sent = 0;
            foreach ($rows as $status => $count) {
                if (in_array((string) $status, $failedStatuses, true)) {
                    $failed += (int) $count;
                } else {
                    $sent += (int) $count;
                }
            }

            return ['sent' => $sent, 'failed' => $failed];
        } catch (\Throwable) {
            return ['sent' => 0, 'failed' => 0];
        }
    }

    /**
     * @return array{total: int}
     */
    private function smsStats(int $days, int $offsetDays = 0): array
    {
        try {
            $to = now()->subDays($offsetDays);
            $from = $to->copy()->subDays($days);

            return [
                'total' => SmsMessage::query()
                    ->where('created_at', '>=', $from)
                    ->where('created_at', '<', $to)
                    ->count(),
            ];
        } catch (\Throwable) {
            // SMS messages live in tenant storage and may not be
            // reachable from this node.
            return ['total' => 0];
        }
    }

    /**
     * @return array{total: int, processed: int, failed: int}
     */
    private function webhookStats(int $days, int $offsetDays = 0): array
    {
        try {
            if (! Schema::hasTable('payment_webhook_receipts')) {
                return ['total' => 0, 'processed' => 0, 'failed' => 0];
            }

            $to = now()->subDays($offsetDays);
            $from = $to->copy()->subDays($days);

            $row = PaymentWebhookReceipt::query()
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $to)
                ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
                ->first();

            $total = (int) ($row->total ?? 0);
            $failed = (int) ($row->failed ?? 0);

            return ['total' => $total, 'processed' => $total - $failed, 'failed' => $failed];
        } catch (\Throwable) {
            return ['total' => 0, 'processed' => 0, 'failed' => 0];
        }
    }

    private function paymentFailureCount(int $days, int $offsetDays = 0): int
    {
        try {
            if (! Schema::hasTable('stripe_payment_failures')) {
                return 0;
            }

            $to = now()->subDays($offsetDays);
            $from = $to->copy()->subDays($days);

            return StripePaymentFailure::query()
                ->where('occurred_at', '>=', $from)
                ->where('occurred_at', '<', $to)
                ->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function integrationLogs(string $key, int $limit): array
    {
        $items = [];

        if ($key === 'mail_outbound') {
            try {
                $items = EmailLog::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (EmailLog $log): array => [
                        'at' => $log->created_at?->toIso8601String(),
                        'title' => ucfirst((string) $log->status),
                        'detail' => Str::limit(trim((string) $log->subject), 80).' → '.(string) $log->recipient_email,
                        'severity' => in_array((string) $log->status, [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED], true) ? 'danger' : 'ok',
                    ])
                    ->all();
            } catch (\Throwable) {
                $items = [];
            }
        }

        if ($key === 'stripe') {
            try {
                $items = PaymentWebhookReceipt::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (PaymentWebhookReceipt $receipt): array => [
                        'at' => $receipt->created_at?->toIso8601String(),
                        'title' => (string) $receipt->event_type,
                        'detail' => ucfirst((string) $receipt->provider).' — '.(string) $receipt->status
                            .($receipt->reason_code ? ' ('.(string) $receipt->reason_code.')' : ''),
                        'severity' => (string) $receipt->status === 'failed' ? 'danger' : 'ok',
                    ])
                    ->all();
            } catch (\Throwable) {
                $items = [];
            }
        }

        if ($key === 'twilio') {
            try {
                $items = SmsMessage::query()
                    ->latest('created_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (SmsMessage $message): array => [
                        'at' => $message->created_at?->toIso8601String(),
                        'title' => ucfirst((string) ($message->direction ?: 'outbound')).' SMS',
                        'detail' => trim((string) $message->twilio_status.' — '.$this->maskPhone((string) $message->to_number)),
                        'severity' => in_array((string) $message->twilio_status, ['failed', 'undelivered'], true) ? 'danger' : 'ok',
                    ])
                    ->all();
            } catch (\Throwable) {
                $items = [];
            }
        }

        if ($items !== []) {
            return $items;
        }

        // Every other integration: its audit trail from this page.
        try {
            return AuditLog::withoutGymScope()
                ->whereIn('event', self::INTEGRATION_EVENT_KEYS)
                ->where('new_values->integration', $key)
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                        ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                    return [
                        'at' => $log->created_at?->toIso8601String(),
                        'title' => $meta['title'],
                        'detail' => (string) ($log->user?->email ?? ''),
                        'severity' => $meta['tone'] === 'red' ? 'danger' : 'ok',
                    ];
                })
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    private function maskPhone(string $number): string
    {
        $trimmed = trim($number);
        if (strlen($trimmed) <= 4) {
            return $trimmed;
        }

        return substr($trimmed, 0, 4).str_repeat('•', max(0, strlen($trimmed) - 7)).substr($trimmed, -3);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Run a legacy redirect-based endpoint and convert its flashed
     * outcome into a structured result. Validation errors thrown inside
     * the delegate surface as normal 422 JSON responses.
     *
     * @return array{ok: bool, message: string, warning: string, success?: bool}
     */
    private function captureLegacyFlash(\Closure $call, bool $successAsMessage = false): array
    {
        $call();

        $session = session();
        $success = (string) ($session->get('success') ?? '');
        $error = (string) ($session->get('error') ?? '');
        $warning = (string) ($session->get('warning') ?? '');
        $session->forget(['success', 'error', 'warning']);

        $result = [
            'ok' => $success !== '' && $error === '',
            'message' => $success !== '' ? $success : $error,
            'warning' => $warning,
        ];

        if ($successAsMessage) {
            $result['success'] = $result['ok'];
        }

        return $result;
    }

    private function requireConfirmText(Request $request, string $expected): ?JsonResponse
    {
        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);

        if (strtoupper(trim((string) $validated['confirm_text'])) !== $expected) {
            return response()->json([
                'message' => "Type {$expected} to confirm this action.",
                'errors' => ['confirm_text' => ["Type {$expected} exactly to confirm."]],
            ], 422);
        }

        return null;
    }

    /**
     * Turnstile switched on without both keys used to fail every password
     * sign-in on this server, software admins included, until .env was edited
     * by hand. Sign-in now skips the check when a key is missing, but the
     * contact and waitlist forms still need both keys, so it stays refused.
     */
    private function turnstileKeysMissingResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Add the Turnstile site key and secret key before switching it on.',
            'errors' => ['cloudflare_secretkey' => ['Add the site key and secret key first.']],
        ], 422);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordIntegrationEvent(string $event, Request $request, array $context = []): void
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
