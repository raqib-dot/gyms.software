<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Services\CloudflareSaasService;
use App\Services\ClusterSyncJobService;
use App\Services\GitHubDeployKeyService;
use App\Services\LocaleResolver;
use App\Services\LoginSecurityClusterSyncService;
use App\Services\MailcowInboundSettingsService;
use App\Services\MailcowProvisioningService;
use App\Services\NodePanelApiClient;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\SoftDeletePurgeService;
use App\Services\TwilioConfigService;
use App\Services\VultrApiClient;
use App\Services\VultrRegionCatalogService;
use App\Support\GoogleAnalyticsTag;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AdminSettingsController extends Controller
{
    use ReadsScalarQueryInput;

    private const MASKED_SECRET_PLACEHOLDER = '********';

    /**
     * Ensure user is a software admin.
     */
    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    public function integrations(Request $request, TwilioConfigService $twilioConfig): View
    {
        $this->authorizeAdmin($request);

        $resolvedTwilio = $twilioConfig->resolveConfig();
        $settings = $this->settingsViewData($request);
        $twilio = [
            'account_sid' => (string) ($resolvedTwilio['account_sid'] ?? ''),
            'auth_token_set' => $this->hasTwilioAuthTokenConfigured(),
            'webhook_base_url' => (string) ($resolvedTwilio['webhook_base_url'] ?? ''),
            'platform_sender' => (string) Setting::get('services.twilio.platform_sender', config('services.twilio.platform_sender', '')),
            'platform_messaging_service_sid' => (string) Setting::get('services.twilio.platform_messaging_service_sid', config('services.twilio.platform_messaging_service_sid', '')),
        ];

        return view('admin.settings.integrations', [
            'adminIntegrationsPayload' => $this->integrationsPagePayload($request, $settings, $twilio),
        ]);
    }

    /**
     * Build the JSON payload consumed by the React Platform Integrations page.
     *
     * @param array<string,mixed> $settings
     * @param array<string,mixed> $twilio
     * @return array<string,mixed>
     */
    private function integrationsPagePayload(Request $request, array $settings, array $twilio): array
    {
        $masked = fn (bool $set): string => $set ? self::MASKED_SECRET_PLACEHOLDER : '';
        $field = fn (string $name, mixed $default): mixed => old($name, $default);

        $errorBag = $request->session()->get('errors');
        $fieldErrors = [];
        if ($errorBag instanceof \Illuminate\Support\ViewErrorBag) {
            foreach ($errorBag->getBag('default')->toArray() as $name => $messages) {
                $fieldErrors[$name] = (string) ($messages[0] ?? '');
            }
        }

        $mailcowInboundDnsStatus = is_array($settings['mailcow_inbound_dns_status'] ?? null) ? $settings['mailcow_inbound_dns_status'] : [];
        $dnsCheckedAt = (string) data_get($mailcowInboundDnsStatus, 'checked_at', '');
        $dnsCheckedAtHuman = '';
        if ($dnsCheckedAt !== '') {
            try {
                $dnsCheckedAtHuman = \Illuminate\Support\Carbon::parse($dnsCheckedAt)->diffForHumans();
            } catch (\Throwable) {
                $dnsCheckedAtHuman = '';
            }
        }

        $platformProvisioning = is_array($settings['mailcow_inbound_platform_provisioning'] ?? null)
            ? $settings['mailcow_inbound_platform_provisioning']
            : [];
        $platformStatus = trim((string) data_get($platformProvisioning, 'status', 'not_provisioned'));
        $platformStatus = $platformStatus !== '' ? $platformStatus : 'not_provisioned';
        $platformDomain = trim((string) data_get($platformProvisioning, 'domain', $settings['mailcow_inbound_platform_domain'] ?? 'gyms.software'));
        $platformReplyMailbox = trim((string) data_get($platformProvisioning, 'reply_mailbox', $platformDomain !== '' ? 'reply@'.$platformDomain : ''));
        $platformMx = data_get($platformProvisioning, 'mx');
        $platformDkim = data_get($platformProvisioning, 'dkim');

        $outboundProvisioning = is_array($settings['mailcow_outbound_platform_provisioning'] ?? null)
            ? $settings['mailcow_outbound_platform_provisioning']
            : [];
        $outboundProvisioned = ($outboundProvisioning['status'] ?? null) === 'provisioned';
        $outboundMailbox = (string) ($outboundProvisioning['mailbox'] ?? '');

        $launchVultrSeed = $this->launchVultrBuilderSeed($settings);
        $googleAnalytics = GoogleAnalyticsTag::platformSettings();

        $enabledFlags = [
            (bool) ($settings['cloudflare_turnstile_enabled'] ?? false),
            (bool) ($settings['cloudflare_saas_enabled'] ?? false),
            (bool) ($settings['stripe_billing_enabled'] ?? false),
            (bool) ($settings['mailcast_enabled'] ?? false),
            $googleAnalytics['enabled'],
            (bool) ($settings['mailcow_provisioning_enabled'] ?? false),
        ];
        $enabledCount = count(array_filter($enabledFlags));

        $credentialFlags = [
            filled($settings['cloudflare_secretkey'] ?? ''),
            (bool) ($settings['cloudflare_saas_api_token_set'] ?? false),
            (bool) ($settings['cloudflare_tunnel_api_token_set'] ?? false),
            filled($settings['stripe_secret_key'] ?? ''),
            (bool) ($settings['mailcast_api_token_set'] ?? false),
            (bool) ($settings['mailcow_api_key_set'] ?? false),
            (bool) ($settings['mailcow_password_set'] ?? false),
            (bool) ($settings['mailcow_inbound_webhook_secret_set'] ?? false),
            (bool) ($settings['launch_nodepanel_api_token_set'] ?? false),
            (bool) ($settings['launch_vultr_shared_api_token_set'] ?? false),
            (bool) ($settings['launch_github_api_token_set'] ?? false),
            (bool) ($settings['launch_bootstrap_ssh_private_key_set'] ?? false),
            (bool) ($twilio['auth_token_set'] ?? false),
        ];
        $credentialCount = count(array_filter($credentialFlags));

        return [
            'csrf' => csrf_token(),
            'errors' => $fieldErrors,
            'header' => [
                'title' => 'Platform Integrations',
                'subtitle' => 'All integration settings in one place — each section saves independently.',
                'backUrl' => route('admin.settings.index'),
                'backLabel' => 'Back to System Settings',
            ],
            'stats' => [
                [
                    'key' => 'enabled',
                    'label' => 'Active integrations',
                    'value' => $enabledCount.' of '.count($enabledFlags),
                    'hint' => 'Toggled on across the sections below',
                    'tone' => 'blue',
                    'icon' => 'plug',
                ],
                [
                    'key' => 'credentials',
                    'label' => 'Stored credentials',
                    'value' => $credentialCount.' of '.count($credentialFlags),
                    'hint' => 'Secrets and API tokens saved',
                    'tone' => $credentialCount > 0 ? 'green' : 'neutral',
                    'icon' => 'key',
                ],
                [
                    'key' => 'inbound',
                    'label' => 'Inbound mail route',
                    'value' => ($settings['mailcow_inbound_ready'] ?? false) ? 'Ready' : 'Incomplete',
                    'hint' => filled($settings['mailcow_inbound_platform_domain'] ?? '')
                        ? (string) $settings['mailcow_inbound_platform_domain']
                        : 'No platform domain set',
                    'tone' => ($settings['mailcow_inbound_ready'] ?? false) ? 'green' : 'amber',
                    'icon' => 'mail',
                ],
                [
                    'key' => 'outbound',
                    'label' => 'Outbound mailer',
                    'value' => strtoupper((string) ($settings['platform_mailer'] ?? '')),
                    'hint' => $outboundProvisioned && $outboundMailbox !== ''
                        ? 'Provisioned sender '.$outboundMailbox
                        : 'No provisioned sender yet',
                    'tone' => 'violet',
                    'icon' => 'send',
                ],
            ],
            'turnstile' => [
                'title' => 'Cloudflare Turnstile',
                'subtitle' => 'Protect sign-in and 2FA screens using the existing Turnstile values.',
                'action' => route('admin.settings.integrations.turnstile.update'),
                'testAction' => route('admin.settings.test-integration', ['integration' => 'turnstile']),
                'enabled' => (bool) ($settings['cloudflare_turnstile_enabled'] ?? false),
                'values' => [
                    'cloudflare_sitekey' => (string) $field('cloudflare_sitekey', $settings['cloudflare_sitekey'] ?? ''),
                    'cloudflare_secretkey' => (string) $field('cloudflare_secretkey', $masked(filled($settings['cloudflare_secretkey'] ?? ''))),
                ],
            ],
            'cloudflareSaas' => [
                'title' => 'Cloudflare SaaS Custom Hostnames',
                'subtitle' => 'Manage the existing SaaS hostname and tunnel credentials with the same stored values.',
                'action' => route('admin.settings.integrations.cloudflare-saas.update'),
                'testAction' => route('admin.settings.test-integration', ['integration' => 'cloudflare_saas']),
                'enabled' => (bool) ($settings['cloudflare_saas_enabled'] ?? false),
                'baseDomainSample' => (string) ($settings['cloudflare_saas_base_domain'] ?? 'gyms.software'),
                'values' => [
                    'cloudflare_saas_zone_id' => (string) $field('cloudflare_saas_zone_id', $settings['cloudflare_saas_zone_id'] ?? ''),
                    'cloudflare_saas_base_domain' => (string) $field('cloudflare_saas_base_domain', $settings['cloudflare_saas_base_domain'] ?? ''),
                    'cloudflare_saas_fallback_origin' => (string) $field('cloudflare_saas_fallback_origin', $settings['cloudflare_saas_fallback_origin'] ?? ''),
                    'cloudflare_saas_api_token' => (string) $field('cloudflare_saas_api_token', $masked((bool) ($settings['cloudflare_saas_api_token_set'] ?? false))),
                    'cloudflare_tunnel_api_token' => (string) $field('cloudflare_tunnel_api_token', $masked((bool) ($settings['cloudflare_tunnel_api_token_set'] ?? false))),
                    'cloudflare_account_id' => (string) $field('cloudflare_account_id', $settings['cloudflare_account_id'] ?? ''),
                ],
            ],
            'launch' => [
                'title' => 'NodePanel / Vultr — Infrastructure Launch Automation',
                'subtitle' => 'Keep using the current launch automation settings while giving each area a cleaner admin surface.',
                'action' => route('admin.settings.integrations.launch-automation.update'),
                'testActions' => [
                    ['label' => 'Test NodePanel Launch', 'action' => route('admin.settings.test-integration', ['integration' => 'nodepanel_launch'])],
                    ['label' => 'Test Vultr Launch', 'action' => route('admin.settings.test-integration', ['integration' => 'vultr_launch'])],
                    ['label' => 'Test GitHub Launch', 'action' => route('admin.settings.test-integration', ['integration' => 'github_launch'])],
                ],
                'values' => [
                    'launch_nodepanel_base_url' => (string) $field('launch_nodepanel_base_url', $settings['launch_nodepanel_base_url'] ?? ''),
                    'launch_nodepanel_api_token' => (string) $field('launch_nodepanel_api_token', $masked((bool) ($settings['launch_nodepanel_api_token_set'] ?? false))),
                    'launch_vultr_shared_api_token' => (string) $field('launch_vultr_shared_api_token', $masked((bool) ($settings['launch_vultr_shared_api_token_set'] ?? false))),
                    'launch_github_api_token' => (string) $field('launch_github_api_token', $masked((bool) ($settings['launch_github_api_token_set'] ?? false))),
                    'launch_github_default_repo_owner' => (string) $field('launch_github_default_repo_owner', $settings['launch_github_default_repo']['owner'] ?? ''),
                    'launch_github_default_repo_name' => (string) $field('launch_github_default_repo_name', $settings['launch_github_default_repo']['name'] ?? ''),
                    'launch_github_default_repo_branch' => (string) $field('launch_github_default_repo_branch', $settings['launch_github_default_repo']['branch'] ?? 'main'),
                    'launch_bootstrap_ssh_username' => (string) $field('launch_bootstrap_ssh_username', $settings['launch_bootstrap_ssh_username'] ?? 'root'),
                    'launch_bootstrap_ssh_private_key' => (string) $field('launch_bootstrap_ssh_private_key', $masked((bool) ($settings['launch_bootstrap_ssh_private_key_set'] ?? false))),
                    'launch_nodepanel_default_site_type' => (string) $field('launch_nodepanel_default_site_type', $settings['launch_nodepanel_defaults']['siteType'] ?? 'laravel'),
                    'launch_nodepanel_default_php_version' => (string) $field('launch_nodepanel_default_php_version', $settings['launch_nodepanel_defaults']['phpVersion'] ?? '8.4'),
                    'launch_nodepanel_default_database_engine' => (string) $field('launch_nodepanel_default_database_engine', $settings['launch_nodepanel_defaults']['databaseEngine'] ?? 'mariadb'),
                    'launch_auto_vultr_account_id' => (string) $field('launch_auto_vultr_account_id', $settings['launch_auto_vultr_account_id'] ?? ''),
                    'launch_auto_plan' => (string) $field('launch_auto_plan', $settings['launch_auto_plan'] ?? ServerNodeLaunchConfigService::DEFAULT_AUTO_LAUNCH_PLAN),
                    'launch_auto_os_id' => (string) $field('launch_auto_os_id', $settings['launch_auto_os_id'] ?? ''),
                ],
                'autoLaunchEnabled' => (bool) old('launch_auto_enabled', $settings['launch_auto_enabled'] ?? false),
                'vultrAccounts' => $launchVultrSeed,
                'vultrRegionOptions' => array_map(static fn (array $region): array => [
                    'value' => $region['id'],
                    'label' => $region['city'].', '.$region['country_name'].' ('.$region['id'].')',
                ], VultrRegionCatalogService::shipped()),
                'vultrPlanOptions' => ['vc2-1c-1gb', 'vc2-1c-2gb', 'vc2-2c-4gb', 'vc2-4c-8gb', 'vc2-6c-16gb'],
            ],
            'stripe' => [
                'title' => 'Stripe Recurring Billing',
                'subtitle' => 'Reuse the current Stripe platform billing values and save them independently here.',
                'action' => route('admin.settings.integrations.stripe.update'),
                'testAction' => route('admin.settings.test-integration', ['integration' => 'stripe']),
                'enabled' => (bool) ($settings['stripe_billing_enabled'] ?? false),
                'values' => [
                    'stripe_publishable_key' => (string) $field('stripe_publishable_key', $settings['stripe_publishable_key'] ?? ''),
                    'stripe_secret_key' => (string) $field('stripe_secret_key', $masked(filled($settings['stripe_secret_key'] ?? ''))),
                    'stripe_webhook_secret' => (string) $field('stripe_webhook_secret', $masked(filled($settings['stripe_webhook_secret'] ?? ''))),
                ],
            ],
            'mailcast' => [
                'title' => 'MailCast Reach Editor',
                'subtitle' => 'Manage the current MailCast endpoint, token, and timeout with the same saved values.',
                'action' => route('admin.settings.integrations.mailcast.update'),
                'enabled' => (bool) ($settings['mailcast_enabled'] ?? false),
                'values' => [
                    'mailcast_base_url' => (string) $field('mailcast_base_url', $settings['mailcast_base_url'] ?? 'https://mailcast.co'),
                    'mailcast_api_token' => (string) $field('mailcast_api_token', $masked((bool) ($settings['mailcast_api_token_set'] ?? false))),
                    'mailcast_timeout' => (int) $field('mailcast_timeout', $settings['mailcast_timeout'] ?? 15),
                ],
            ],
            'googleAnalytics' => [
                'title' => 'Google Analytics',
                'subtitle' => 'Adds the Google Analytics tag to the public marketing and sign-up pages.',
                'action' => route('admin.settings.integrations.google-analytics.update'),
                'enabled' => $googleAnalytics['enabled'],
                'values' => [
                    'google_analytics_measurement_id' => (string) $field('google_analytics_measurement_id', $googleAnalytics['measurement_id']),
                ],
            ],
            'inbound' => [
                'title' => 'Inbound Mail',
                'subtitle' => 'Receive incoming Conversations mail through your Mailcow server webhook route.',
                'action' => route('admin.settings.integrations.mailcow-inbound.update'),
                'recheckDnsAction' => route('admin.settings.integrations.mailcow-inbound.dns.recheck'),
                'provisionPlatformAction' => route('admin.settings.integrations.mailcow-platform.provision'),
                'ready' => (bool) ($settings['mailcow_inbound_ready'] ?? false),
                'webhookUrl' => url('/api/internal/mailcow/inbound'),
                'provisioningEnabled' => (bool) old('mailcow_provisioning_enabled', $settings['mailcow_provisioning_enabled'] ?? false),
                'catchAllEnabled' => (bool) old('mailcow_tenant_catch_all_enabled', $settings['mailcow_tenant_catch_all_enabled'] ?? true),
                'labels' => [
                    'activeProvider' => 'Active inbound provider',
                    'activeProviderHelp' => 'Mailcow is the configured inbound route for all platform Conversations mail.',
                    'routeTitle' => 'Mailcow inbound Conversations route',
                    'routeHelp' => 'Point Mailcow/Postfix to the signed webhook below and route domain MX records to your Mailcow host.',
                    'provisioningTitle' => 'Mailcow API provisioning',
                    'provisioningHelp' => 'Create domains, reply mailboxes, catch-all aliases, and DNS output from the Mailcow API.',
                    'provisionPlatformButton' => 'Provision Platform Mailcow Inbox',
                    'recheckDnsButton' => 'Recheck Mailcow DNS',
                ],
                'hints' => [
                    'mailcow_inbound_mx_host' => 'MAILCOW_MX_HOST',
                    'mailcow_provisioning_enabled' => 'MAILCOW_PROVISIONING_ENABLED',
                    'mailcow_api_base_url' => 'MAILCOW_API_BASE_URL',
                    'mailcow_api_key' => 'MAILCOW_API_KEY',
                    'mailcow_server_ipv4' => 'MAILCOW_SERVER_IPV4',
                    'mailcow_server_ipv6' => 'MAILCOW_SERVER_IPV6',
                    'mailcow_smtp_tlsa_value' => 'MAILCOW_SMTP_TLSA_VALUE',
                    'mailcow_tenant_reply_local_part' => 'MAILCOW_TENANT_REPLY_LOCAL_PART',
                    'mailcow_tenant_local_parts' => 'MAILCOW_TENANT_LOCAL_PARTS',
                    'mailcow_tenant_catch_all_enabled' => 'MAILCOW_TENANT_CATCH_ALL_ENABLED',
                ],
                'values' => [
                    'mailcow_inbound_platform_domain' => (string) $field('mailcow_inbound_platform_domain', $settings['mailcow_inbound_platform_domain'] ?? ''),
                    'mailcow_inbound_mx_host' => (string) $field('mailcow_inbound_mx_host', $settings['mailcow_inbound_mx_host'] ?? ''),
                    'mailcow_inbound_storage_path' => (string) $field('mailcow_inbound_storage_path', $settings['mailcow_inbound_storage_path'] ?? 'mailcow-inbound'),
                    'mailcow_inbound_webhook_secret' => (string) $field('mailcow_inbound_webhook_secret', $masked((bool) ($settings['mailcow_inbound_webhook_secret_set'] ?? false))),
                    'mailcow_api_base_url' => (string) $field('mailcow_api_base_url', $settings['mailcow_api_base_url'] ?? ''),
                    'mailcow_api_key' => (string) $field('mailcow_api_key', $masked((bool) ($settings['mailcow_api_key_set'] ?? false))),
                    'mailcow_server_ipv4' => (string) $field('mailcow_server_ipv4', $settings['mailcow_server_ipv4'] ?? ''),
                    'mailcow_server_ipv6' => (string) $field('mailcow_server_ipv6', $settings['mailcow_server_ipv6'] ?? ''),
                    'mailcow_smtp_tlsa_value' => (string) $field('mailcow_smtp_tlsa_value', $settings['mailcow_smtp_tlsa_value'] ?? ''),
                    'mailcow_tenant_reply_local_part' => (string) $field('mailcow_tenant_reply_local_part', $settings['mailcow_tenant_reply_local_part'] ?? 'reply'),
                    'mailcow_tenant_local_parts' => (string) $field('mailcow_tenant_local_parts', $settings['mailcow_tenant_local_parts'] ?? 'reply'),
                ],
                'dns' => [
                    'title' => 'Expected Mailcow DNS records',
                    'records' => is_array(data_get($mailcowInboundDnsStatus, 'expected_records')) ? array_values(data_get($mailcowInboundDnsStatus, 'expected_records')) : [],
                    'statuses' => is_array(data_get($mailcowInboundDnsStatus, 'statuses')) ? array_values(data_get($mailcowInboundDnsStatus, 'statuses')) : [],
                    'description' => (string) data_get($mailcowInboundDnsStatus, 'message', 'Publish these records so Mailcow mail delivery, authentication, and client autodiscovery can verify cleanly.'),
                    'checkedAtHuman' => $dnsCheckedAtHuman,
                ],
                'platformCatchAll' => [
                    'status' => $platformStatus,
                    'statusLabel' => ucfirst(str_replace('_', ' ', $platformStatus)),
                    'provisioned' => $platformStatus === 'provisioned',
                    'domain' => $platformDomain !== '' ? $platformDomain : 'gyms.software',
                    'replyMailbox' => $platformReplyMailbox,
                    'catchAllAddress' => trim((string) data_get($platformProvisioning, 'catch_all_alias.address', $platformDomain !== '' ? '@'.$platformDomain : '')),
                    'catchAllGoto' => trim((string) data_get($platformProvisioning, 'catch_all_alias.goto', $platformReplyMailbox)),
                    'mx' => is_array($platformMx) ? ['name' => (string) data_get($platformMx, 'name'), 'value' => (string) data_get($platformMx, 'value')] : null,
                    'dkim' => is_array($platformDkim) ? ['name' => (string) data_get($platformDkim, 'name'), 'value' => (string) data_get($platformDkim, 'value')] : null,
                    'message' => (string) ($platformProvisioning['message'] ?? ''),
                ],
            ],
            'outbound' => [
                'title' => 'Platform Outbound Mailer',
                'subtitle' => 'Choose Mailcow or another backend transport for shared platform email.',
                'action' => route('admin.settings.integrations.mail-outbound.update'),
                'provisionAction' => route('admin.settings.integrations.mail-outbound.provision'),
                'provisionButtonLabel' => 'Provision Platform Outbound Mailer',
                'platform_mailer' => (string) old('platform_mailer', $settings['platform_mailer'] ?? ''),
                'mailerChoices' => array_values((array) ($settings['platform_mailer_choices'] ?? [])),
                'provisioned' => $outboundProvisioned,
                'provisionedMailbox' => $outboundMailbox,
                'provisionedHost' => (string) data_get($outboundProvisioning, 'smtp.host', ''),
                'provisioningMessage' => (string) ($outboundProvisioning['message'] ?? ''),
                'values' => [
                    'mailcow_host' => (string) $field('mailcow_host', $settings['mailcow_host'] ?? ''),
                    'mailcow_port' => (int) $field('mailcow_port', $settings['mailcow_port'] ?? 587),
                    'mailcow_scheme' => (string) $field('mailcow_scheme', $settings['mailcow_scheme'] ?? 'smtp'),
                    'mailcow_timeout' => (int) $field('mailcow_timeout', $settings['mailcow_timeout'] ?? 60),
                    'mailcow_username' => (string) $field('mailcow_username', $settings['mailcow_username'] ?? ''),
                    'mailcow_password' => (string) $field('mailcow_password', $masked((bool) ($settings['mailcow_password_set'] ?? false))),
                    'mailcow_ehlo_domain' => (string) $field('mailcow_ehlo_domain', $settings['mailcow_ehlo_domain'] ?? ''),
                    'mail_from_address' => (string) $field('mail_from_address', $settings['mail_from_address'] ?? ''),
                    'mail_from_name' => (string) $field('mail_from_name', $settings['mail_from_name'] ?? ''),
                ],
            ],
            'twilio' => [
                'title' => 'Twilio Platform SMS',
                'subtitle' => 'Twilio stays here too so the existing cluster-aware SMS setup remains alongside the other integrations.',
                'action' => route('admin.settings.integrations.twilio.update'),
                'testAction' => route('admin.settings.integrations.twilio.test'),
                'inboundWebhookPath' => route('webhooks.twilio.inbound', [], false),
                'values' => [
                    'account_sid' => (string) $field('account_sid', $twilio['account_sid'] ?? ''),
                    'webhook_base_url' => (string) $field('webhook_base_url', $twilio['webhook_base_url'] ?? ''),
                    'auth_token' => (string) $field('auth_token', $masked((bool) ($twilio['auth_token_set'] ?? false))),
                    'platform_messaging_service_sid' => (string) $field('platform_messaging_service_sid', $twilio['platform_messaging_service_sid'] ?? ''),
                    'platform_sender' => (string) $field('platform_sender', $twilio['platform_sender'] ?? ''),
                ],
            ],
        ];
    }

    /**
     * Seed rows for the Vultr accounts builder, honouring re-submitted old input.
     *
     * @param array<string,mixed> $settings
     * @return array<int,array<string,mixed>>
     */
    private function launchVultrBuilderSeed(array $settings): array
    {
        $seed = is_array($settings['launch_vultr_accounts'] ?? null) ? array_values($settings['launch_vultr_accounts']) : [];

        $oldJson = trim((string) old('launch_vultr_accounts_json', ''));
        if ($oldJson === '') {
            return $seed;
        }

        $decoded = json_decode($oldJson, true);
        if (! is_array($decoded)) {
            return $seed;
        }

        $rebuilt = [];
        foreach ($decoded as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = trim((string) ($row['id'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            $defaultRegion = trim((string) ($row['default_region'] ?? ''));
            $defaultPlan = trim((string) ($row['default_plan'] ?? ''));
            $defaultOsId = trim((string) ($row['default_os_id'] ?? ''));
            $sshKeyId = trim((string) ($row['ssh_key_id'] ?? ''));
            $hasToken = trim((string) ($row['token'] ?? '')) !== ''
                || filter_var($row['keep_token'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($id === '' && $label === '' && $defaultRegion === '' && $defaultPlan === '' && $defaultOsId === '' && $sshKeyId === '' && ! $hasToken) {
                continue;
            }

            $rebuilt[] = [
                'id' => $id,
                'label' => $label,
                'has_token' => $hasToken,
                'default_region' => $defaultRegion !== '' ? $defaultRegion : null,
                'default_plan' => $defaultPlan !== '' ? $defaultPlan : null,
                'default_os_id' => $defaultOsId !== '' ? $defaultOsId : null,
                'ssh_key_id' => $sshKeyId !== '' ? $sshKeyId : null,
            ];
        }

        return $rebuilt;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsViewData(Request $request): array
    {
        $launchConfig = app(ServerNodeLaunchConfigService::class);
        $localeResolver = app(LocaleResolver::class);
        $mailcowInboundSettings = app(MailcowInboundSettingsService::class);
        $mailcowInboundRuntime = $mailcowInboundSettings->adminRuntimeSettings();
        $mailcowConfig = (array) config('mail.mailers.mailcow', []);
        $mailcowProvisioningConfig = (array) config('services.mailcow.provisioning', []);
        $mailcowProvisioningLocalParts = Setting::get(
            'services.mailcow.provisioning.local_parts',
            $mailcowProvisioningConfig['local_parts'] ?? ['reply']
        );
        $mailFromAddress = Setting::get('mail_from_address', config('mail.from.address'));
        $mailcowOutboundPlatformProvisioning = Setting::get('mail.mailcow.outbound.platform_provisioning', []);
        $mailcowOutboundPlatformProvisioning = is_array($mailcowOutboundPlatformProvisioning)
            ? $mailcowOutboundPlatformProvisioning
            : [];

        return [
            'app_name' => Setting::get('app_name', config('app.name')),
            'app_url' => config('app.url'),
            'mail_from_address' => $mailFromAddress,
            'mail_from_name' => Setting::get('mail_from_name', config('mail.from.name')),
            'platform_mailer' => (string) Setting::get('mail.platform_mailer', $this->defaultPlatformMailer()),
            'platform_mailer_choices' => $this->platformMailerChoices(),
            'mailcow_host' => (string) Setting::get('mail.mailers.mailcow.host', $mailcowConfig['host'] ?? ''),
            'mailcow_port' => (int) Setting::get('mail.mailers.mailcow.port', $mailcowConfig['port'] ?? 587),
            'mailcow_username' => (string) Setting::get('mail.mailers.mailcow.username', $mailcowConfig['username'] ?? ''),
            'mailcow_password_set' => $this->hasMailcowPasswordConfigured(),
            'mailcow_scheme' => (string) Setting::get('mail.mailers.mailcow.scheme', $mailcowConfig['scheme'] ?? 'smtp'),
            'mailcow_timeout' => (int) Setting::get('mail.mailers.mailcow.timeout', $mailcowConfig['timeout'] ?? 60),
            'mailcow_ehlo_domain' => (string) Setting::get('mail.mailers.mailcow.local_domain', $mailcowConfig['local_domain'] ?? ''),
            'mailcow_outbound_platform_provisioning' => $mailcowOutboundPlatformProvisioning,
            'inbound_provider' => MailcowInboundSettingsService::PROVIDER_MAILCOW,
            'inbound_provider_choices' => [MailcowInboundSettingsService::PROVIDER_MAILCOW],
            'mailcow_inbound_platform_domain' => (string) ($mailcowInboundRuntime['platform_domain'] ?? ''),
            'mailcow_inbound_mx_host' => (string) ($mailcowInboundRuntime['mx_host'] ?? ''),
            'mailcow_inbound_storage_path' => (string) ($mailcowInboundRuntime['storage_path'] ?? 'mailcow-inbound'),
            'mailcow_inbound_webhook_secret_set' => (bool) ($mailcowInboundRuntime['webhook_secret_set'] ?? false),
            'mailcow_provisioning_enabled' => filter_var(
                Setting::get('services.mailcow.provisioning.enabled', $mailcowProvisioningConfig['enabled'] ?? false),
                FILTER_VALIDATE_BOOLEAN
            ),
            'mailcow_api_base_url' => (string) Setting::get(
                'services.mailcow.provisioning.base_url',
                $mailcowProvisioningConfig['base_url'] ?? ''
            ),
            'mailcow_api_key_set' => $this->hasMailcowApiKeyConfigured(),
            'mailcow_server_ipv4' => (string) Setting::get(
                'services.mailcow.provisioning.server_ipv4',
                $mailcowProvisioningConfig['server_ipv4'] ?? ''
            ),
            'mailcow_server_ipv6' => (string) Setting::get(
                'services.mailcow.provisioning.server_ipv6',
                $mailcowProvisioningConfig['server_ipv6'] ?? ''
            ),
            'mailcow_smtp_tlsa_value' => (string) Setting::get(
                'services.mailcow.provisioning.smtp_tlsa_value',
                $mailcowProvisioningConfig['smtp_tlsa_value'] ?? ''
            ),
            'mailcow_tenant_reply_local_part' => (string) Setting::get(
                'services.mailcow.provisioning.reply_local_part',
                $mailcowProvisioningConfig['reply_local_part'] ?? 'reply'
            ),
            'mailcow_tenant_catch_all_enabled' => filter_var(
                Setting::get('services.mailcow.provisioning.catch_all_enabled', $mailcowProvisioningConfig['catch_all_enabled'] ?? true),
                FILTER_VALIDATE_BOOLEAN
            ),
            'mailcow_tenant_local_parts' => $this->formatMailcowLocalParts($mailcowProvisioningLocalParts),
            'mailcow_inbound_platform_provisioning' => is_array($mailcowInboundRuntime['platform_provisioning'] ?? null)
                ? $mailcowInboundRuntime['platform_provisioning']
                : [],
            'mailcow_inbound_dns_status' => is_array($mailcowInboundRuntime['dns_status'] ?? null)
                ? $mailcowInboundRuntime['dns_status']
                : null,
            'mailcow_inbound_ready' => $mailcowInboundSettings->adminRuntimeReady(),
            'debug_mode' => Setting::get('debug_mode', config('app.debug')),
            'localization_ip_country_enabled' => filter_var(
                Setting::get('localization.ip_country.enabled', config('localization.ip_country.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'localization_accept_language_enabled' => filter_var(
                Setting::get('localization.accept_language.enabled', config('localization.accept_language.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'localization_country_locale_map_json' => json_encode(
                $this->normalizeCountryLocaleMap(
                    Setting::get('localization.country_locale_map', config('localization.country_locale_map', [])),
                    $localeResolver
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) ?: '{}',
            'cloudflare_turnstile_enabled' => (bool) config('services.cloudflare_turnstile.enabled', false),
            'cloudflare_sitekey' => (string) config('services.cloudflare_turnstile.sitekey', ''),
            'cloudflare_secretkey' => (string) config('services.cloudflare_turnstile.secret', ''),
            'cloudflare_saas_enabled' => filter_var(
                Setting::get('cluster.cloudflare.enabled', config('cluster.cloudflare.enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'cloudflare_saas_zone_id' => (string) Setting::get('cluster.cloudflare.zone_id', config('cluster.cloudflare.zone_id', '')),
            'cloudflare_saas_base_domain' => (string) Setting::get('cluster.cloudflare.base_domain', config('cluster.cloudflare.base_domain', 'gyms.software')),
            'cloudflare_saas_fallback_origin' => (string) Setting::get('cluster.cloudflare.fallback_origin', config('cluster.cloudflare.fallback_origin', '')),
            'cloudflare_saas_api_token_set' => $this->hasCloudflareApiTokenConfigured(),
            'cloudflare_tunnel_api_token_set' => $this->hasCloudflareTunnelApiTokenConfigured(),
            'cloudflare_account_id' => (string) Setting::get('cluster.cloudflare.account_id', config('cluster.cloudflare.account_id', '')),
            'stripe_billing_enabled' => filter_var(
                Setting::get('services.stripe.billing_enabled', config('services.stripe.billing_enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'stripe_publishable_key' => (string) Setting::get('services.stripe.key', config('services.stripe.key', '')),
            'stripe_secret_key' => (string) Setting::get('services.stripe.secret', config('services.stripe.secret', '')),
            'stripe_webhook_secret' => (string) Setting::get('services.stripe.webhook_secret', config('services.stripe.webhook_secret', '')),
            'mailcast_enabled' => filter_var(
                Setting::get('services.mailcast.enabled', config('services.mailcast.enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'mailcast_base_url' => (string) Setting::get('services.mailcast.base_url', config('services.mailcast.base_url', 'https://mailcast.co')),
            'mailcast_api_token_set' => trim((string) (Setting::get('services.mailcast.api_token', config('services.mailcast.api_token', '')) ?? '')) !== '',
            'mailcast_timeout' => max(5, (int) Setting::get('services.mailcast.timeout', config('services.mailcast.timeout', 15))),
            'launch_nodepanel_base_url' => $launchConfig->nodePanelBaseUrl(),
            'launch_nodepanel_api_token_set' => trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? '')) !== '',
            'launch_vultr_accounts' => $launchConfig->maskedVultrAccounts(),
            'launch_vultr_shared_api_token_set' => trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? '')) !== '',
            'launch_github_api_token_set' => trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? '')) !== '',
            'launch_github_default_repo' => $launchConfig->githubDefaultRepo(),
            'launch_nodepanel_defaults' => $launchConfig->nodePanelDefaults(),
            'launch_bootstrap_ssh_username' => $launchConfig->bootstrapSshUsername(),
            'launch_bootstrap_ssh_private_key_set' => trim((string) (Setting::get('cluster.launch.bootstrap_ssh.private_key', '') ?? '')) !== '',
            'launch_auto_enabled' => $launchConfig->autoLaunchEnabled(),
            'launch_auto_vultr_account_id' => $launchConfig->autoLaunchVultrAccountId(),
            'launch_auto_plan' => $launchConfig->autoLaunchPlan(),
            'launch_auto_os_id' => $launchConfig->autoLaunchOsIdSetting(),
        ];
    }

    public function updateTurnstile(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'cloudflare_turnstile_enabled' => 'nullable|boolean',
            'cloudflare_sitekey' => 'nullable|string|max:255',
            'cloudflare_secretkey' => 'nullable|string|max:255',
        ]);

        $enabled = $request->boolean('cloudflare_turnstile_enabled');
        $siteKey = trim((string) ($validated['cloudflare_sitekey'] ?? ''));
        $secretKey = $this->resolveSecretInput(
            (string) ($validated['cloudflare_secretkey'] ?? ''),
            (string) config('services.cloudflare_turnstile.secret', '')
        );

        $this->updateEnvFile('CLOUDFLARE_TURNSTILE_ENABLED', $enabled ? 'true' : 'false');
        $this->updateEnvFile('CLOUDFLARE_SITEKEY', $siteKey);
        $this->updateEnvFile('CLOUDFLARE_SECRETKEY', $secretKey);

        config([
            'services.cloudflare_turnstile.enabled' => $enabled,
            'services.cloudflare_turnstile.sitekey' => $siteKey,
            'services.cloudflare_turnstile.secret' => $secretKey,
        ]);

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Cloudflare Turnstile settings updated successfully.');
    }

    public function updateCloudflareSaas(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'cloudflare_saas_enabled' => 'nullable|boolean',
            'cloudflare_saas_zone_id' => 'nullable|string|max:255',
            'cloudflare_saas_base_domain' => 'nullable|string|max:255',
            'cloudflare_saas_fallback_origin' => 'nullable|string|max:255',
            'cloudflare_saas_api_token' => 'nullable|string|max:5000',
            'cloudflare_saas_api_token_clear' => 'nullable|boolean',
            'cloudflare_tunnel_api_token' => 'nullable|string|max:5000',
            'cloudflare_tunnel_api_token_clear' => 'nullable|boolean',
            'cloudflare_account_id' => 'nullable|string|max:255',
        ]);

        Setting::set('cluster.cloudflare.enabled', $request->boolean('cloudflare_saas_enabled'), 'boolean');
        Setting::set('cluster.cloudflare.zone_id', trim((string) ($validated['cloudflare_saas_zone_id'] ?? '')));
        Setting::set('cluster.cloudflare.base_domain', $this->normalizeBaseDomain((string) ($validated['cloudflare_saas_base_domain'] ?? 'gyms.software')));
        Setting::set('cluster.cloudflare.fallback_origin', $this->normalizeFallbackOrigin((string) ($validated['cloudflare_saas_fallback_origin'] ?? '')));
        Setting::set('cluster.cloudflare.account_id', trim((string) ($validated['cloudflare_account_id'] ?? '')));

        $newApiToken = $this->resolveSecretInput(
            (string) ($validated['cloudflare_saas_api_token'] ?? ''),
            (string) (Setting::get('cluster.cloudflare.api_token', config('cluster.cloudflare.api_token', '')) ?? '')
        );
        if ($request->boolean('cloudflare_saas_api_token_clear')) {
            Setting::set('cluster.cloudflare.api_token', '', 'encrypted');
        } else {
            Setting::set('cluster.cloudflare.api_token', $newApiToken, 'encrypted');
        }

        $newTunnelToken = $this->resolveSecretInput(
            (string) ($validated['cloudflare_tunnel_api_token'] ?? ''),
            (string) (Setting::get('cluster.cloudflare.tunnel_api_token', config('cluster.cloudflare.tunnel_api_token', '')) ?? '')
        );
        if ($request->boolean('cloudflare_tunnel_api_token_clear')) {
            Setting::set('cluster.cloudflare.tunnel_api_token', '', 'encrypted');
        } else {
            Setting::set('cluster.cloudflare.tunnel_api_token', $newTunnelToken, 'encrypted');
        }

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Cloudflare SaaS settings updated successfully.');
    }

    public function updateLaunchAutomation(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'launch_nodepanel_base_url' => 'nullable|string|max:255',
            'launch_nodepanel_api_token' => 'nullable|string|max:5000',
            'launch_nodepanel_api_token_clear' => 'nullable|boolean',
            'launch_vultr_accounts_json' => 'nullable|string|max:65000',
            'launch_vultr_shared_api_token' => 'nullable|string|max:5000',
            'launch_vultr_shared_api_token_clear' => 'nullable|boolean',
            'launch_github_api_token' => 'nullable|string|max:5000',
            'launch_github_api_token_clear' => 'nullable|boolean',
            'launch_github_default_repo_owner' => 'nullable|string|max:255',
            'launch_github_default_repo_name' => 'nullable|string|max:255',
            'launch_github_default_repo_branch' => 'nullable|string|max:255',
            'launch_nodepanel_default_site_type' => 'nullable|string|max:60',
            'launch_nodepanel_default_php_version' => 'nullable|string|max:60',
            'launch_nodepanel_default_database_engine' => 'nullable|string|max:60',
            'launch_bootstrap_ssh_username' => 'nullable|string|max:120',
            'launch_bootstrap_ssh_private_key' => 'nullable|string|max:65000',
            'launch_bootstrap_ssh_private_key_clear' => 'nullable|boolean',
            'launch_auto_enabled' => 'nullable|boolean',
            'launch_auto_vultr_account_id' => 'nullable|string|max:120',
            'launch_auto_plan' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z0-9-]+$/'],
            'launch_auto_os_id' => ['nullable', 'string', 'max:60', 'regex:/^[0-9]+$/'],
        ]);

        Setting::set('cluster.launch.nodepanel.base_url', trim((string) ($validated['launch_nodepanel_base_url'] ?? '')));

        // Auto-launch of a gym's own node after paid signup.
        Setting::set('cluster.launch.auto.enabled', $request->boolean('launch_auto_enabled'), 'boolean');
        Setting::set('cluster.launch.auto.vultr_account_id', trim((string) ($validated['launch_auto_vultr_account_id'] ?? '')));
        $autoPlan = trim((string) ($validated['launch_auto_plan'] ?? ''));
        Setting::set('cluster.launch.auto.plan', $autoPlan !== '' ? $autoPlan : ServerNodeLaunchConfigService::DEFAULT_AUTO_LAUNCH_PLAN);
        Setting::set('cluster.launch.auto.os_id', trim((string) ($validated['launch_auto_os_id'] ?? '')));

        $nodePanelToken = $this->resolveSecretInput(
            (string) ($validated['launch_nodepanel_api_token'] ?? ''),
            (string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? '')
        );
        if ($request->boolean('launch_nodepanel_api_token_clear')) {
            Setting::set('cluster.launch.nodepanel.api_token', '', 'encrypted');
        } else {
            Setting::set('cluster.launch.nodepanel.api_token', $nodePanelToken, 'encrypted');
        }

        $vultrSharedToken = $this->resolveSecretInput(
            (string) ($validated['launch_vultr_shared_api_token'] ?? ''),
            (string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? '')
        );
        if ($request->boolean('launch_vultr_shared_api_token_clear')) {
            Setting::set('cluster.launch.vultr.shared_api_token', '', 'encrypted');
        } else {
            Setting::set('cluster.launch.vultr.shared_api_token', $vultrSharedToken, 'encrypted');
        }

        $configService = app(ServerNodeLaunchConfigService::class);
        $resolvedVultrAccounts = $this->resolveVultrAccountsFromRequest($request, $configService);
        if ($resolvedVultrAccounts['error'] !== null) {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', (string) $resolvedVultrAccounts['error']);
        }

        if ($resolvedVultrAccounts['provided']) {
            Setting::set(
                'cluster.launch.vultr.accounts',
                json_encode($resolvedVultrAccounts['accounts'], JSON_UNESCAPED_SLASHES),
                'encrypted'
            );
        }

        $githubToken = $this->resolveSecretInput(
            (string) ($validated['launch_github_api_token'] ?? ''),
            (string) (Setting::get('cluster.launch.github.api_token', '') ?? '')
        );
        if ($request->boolean('launch_github_api_token_clear')) {
            Setting::set('cluster.launch.github.api_token', '', 'encrypted');
        } else {
            Setting::set('cluster.launch.github.api_token', $githubToken, 'encrypted');
        }

        $repoDefaults = [
            'owner' => trim((string) ($validated['launch_github_default_repo_owner'] ?? '')),
            'name' => trim((string) ($validated['launch_github_default_repo_name'] ?? '')),
            'branch' => trim((string) ($validated['launch_github_default_repo_branch'] ?? 'main')),
        ];
        if ($repoDefaults['branch'] === '') {
            $repoDefaults['branch'] = 'main';
        }
        Setting::set('cluster.launch.github.default_repo', $repoDefaults, 'json');

        Setting::set('cluster.launch.nodepanel.defaults', $this->buildNodePanelDefaultsFromInput($validated), 'json');

        $bootstrapUsername = trim((string) ($validated['launch_bootstrap_ssh_username'] ?? 'root'));
        Setting::set('cluster.launch.bootstrap_ssh.username', $bootstrapUsername !== '' ? $bootstrapUsername : 'root');

        $bootstrapPrivateKey = $this->resolveSecretInput(
            (string) ($validated['launch_bootstrap_ssh_private_key'] ?? ''),
            (string) (Setting::get('cluster.launch.bootstrap_ssh.private_key', '') ?? '')
        );
        if ($request->boolean('launch_bootstrap_ssh_private_key_clear')) {
            Setting::set('cluster.launch.bootstrap_ssh.private_key', '', 'encrypted');
        } else {
            Setting::set('cluster.launch.bootstrap_ssh.private_key', $bootstrapPrivateKey, 'encrypted');
        }

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Infrastructure launch automation settings updated successfully.');
    }

    public function updateStripeIntegration(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'stripe_billing_enabled' => 'nullable|boolean',
            'stripe_publishable_key' => 'nullable|string|max:255',
            'stripe_secret_key' => 'nullable|string|max:255',
            'stripe_webhook_secret' => 'nullable|string|max:255',
        ]);

        $billingEnabled = $request->boolean('stripe_billing_enabled');
        $publishableKey = trim((string) ($validated['stripe_publishable_key'] ?? ''));
        $secretKey = $this->resolveSecretInput(
            (string) ($validated['stripe_secret_key'] ?? ''),
            (string) Setting::get('services.stripe.secret', config('services.stripe.secret', ''))
        );
        $webhookSecret = $this->resolveSecretInput(
            (string) ($validated['stripe_webhook_secret'] ?? ''),
            (string) Setting::get('services.stripe.webhook_secret', config('services.stripe.webhook_secret', ''))
        );

        Setting::set('services.stripe.billing_enabled', $billingEnabled, 'boolean');
        Setting::set('services.stripe.key', $publishableKey);
        Setting::set('services.stripe.secret', $secretKey, 'encrypted');
        Setting::set('services.stripe.webhook_secret', $webhookSecret, 'encrypted');

        config([
            'services.stripe.billing_enabled' => $billingEnabled,
            'services.stripe.key' => $publishableKey,
            'services.stripe.secret' => $secretKey,
            'services.stripe.webhook_secret' => $webhookSecret,
        ]);

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Stripe recurring billing settings updated successfully.');
    }

    public function updateMailcast(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'mailcast_enabled' => 'nullable|boolean',
            'mailcast_base_url' => 'nullable|string|max:255',
            'mailcast_api_token' => 'nullable|string|max:5000',
            'mailcast_api_token_clear' => 'nullable|boolean',
            'mailcast_timeout' => 'nullable|integer|min:5|max:120',
        ]);

        $enabled = $request->boolean('mailcast_enabled');
        $baseUrl = $this->normalizeMailcastBaseUrl((string) ($validated['mailcast_base_url'] ?? 'https://mailcast.co'));
        $timeout = max(5, (int) ($validated['mailcast_timeout'] ?? 15));
        $apiToken = $this->resolveSecretInput(
            (string) ($validated['mailcast_api_token'] ?? ''),
            trim((string) (Setting::get('services.mailcast.api_token', config('services.mailcast.api_token', '')) ?? ''))
        );

        Setting::set('services.mailcast.enabled', $enabled, 'boolean');
        Setting::set('services.mailcast.base_url', $baseUrl);
        Setting::set('services.mailcast.timeout', $timeout, 'integer');
        if ($request->boolean('mailcast_api_token_clear')) {
            Setting::set('services.mailcast.api_token', '', 'encrypted');
            $apiToken = '';
        } else {
            Setting::set('services.mailcast.api_token', $apiToken, 'encrypted');
        }

        $mailcastSettings = [
            'services.mailcast.enabled' => $enabled ? '1' : '0',
            'services.mailcast.base_url' => $baseUrl,
            'services.mailcast.api_token' => $apiToken,
            'services.mailcast.timeout' => (string) $timeout,
        ];

        $mailcastSyncSummary = $this->syncMailcastSettingsToClientNodes($mailcastSettings);

        $this->finalizeSettingsWrite();

        $redirect = redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'MailCast Reach Editor settings updated successfully.');

        if (($mailcastSyncSummary['attempted'] ?? 0) > 0 && ($mailcastSyncSummary['failed'] ?? 0) > 0) {
            $redirect->with('warning', 'MailCast settings were saved, but sync to some child nodes failed: '.implode(', ', $mailcastSyncSummary['failed_nodes'] ?? []));
        }

        return $redirect;
    }

    /**
     * The platform's own Google Analytics tag. Only the admin node serves the
     * marketing pages, so nothing is synced to client nodes.
     */
    public function updateGoogleAnalytics(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'google_analytics_enabled' => 'nullable|boolean',
            'google_analytics_measurement_id' => ['nullable', 'string', 'max:32', 'regex:'.GoogleAnalyticsTag::MEASUREMENT_ID_RULE],
        ], [
            'google_analytics_measurement_id.regex' => 'Enter a Google Analytics measurement ID. It starts with G-, like G-XXXXXXXXXX.',
        ]);

        $enabled = $request->boolean('google_analytics_enabled');
        $measurementId = GoogleAnalyticsTag::normalizeMeasurementId($validated['google_analytics_measurement_id'] ?? '');

        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, $enabled, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, $measurementId);

        $this->finalizeSettingsWrite();

        $redirect = redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Google Analytics settings updated.');

        if ($enabled && $measurementId === '') {
            $redirect->with('warning', 'Google Analytics is on, but no tag loads until you add a measurement ID.');
        }

        return $redirect;
    }

    public function updateMailcowInbound(
        Request $request,
        MailcowInboundSettingsService $mailcowInboundSettings,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $this->validateMailcowInboundSettingsRequest($request);
        $this->saveMailcowInboundSettingsFromRequest($request, $mailcowInboundSettings, $validated);

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Inbound mail settings updated successfully.');
    }

    public function recheckMailcowInboundDns(
        Request $request,
        MailcowInboundSettingsService $mailcowInboundSettings,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $this->validateMailcowInboundSettingsRequest($request);
        if ($validated !== []) {
            $this->saveMailcowInboundSettingsFromRequest($request, $mailcowInboundSettings, $validated);
        }

        $dnsStatus = $mailcowInboundSettings->adminRuntimeSettings()['dns_status'] ?? null;
        $this->finalizeSettingsWrite();

        if (! is_array($dnsStatus)) {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', 'Mailcow DNS recheck could not run because the inbound domain or Mailcow MX host is missing.');
        }

        $message = trim((string) data_get($dnsStatus, 'message'));
        $message = $message !== '' ? $message : 'DNS lookup completed.';

        return redirect()
            ->route('admin.settings.integrations')
            ->with(data_get($dnsStatus, 'ready') ? 'success' : 'warning', 'Mailcow DNS recheck complete: '.$message);
    }

    public function provisionMailcowPlatform(
        Request $request,
        MailcowInboundSettingsService $mailcowInboundSettings,
        MailcowProvisioningService $mailcowProvisioning,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            abort(403, 'Platform Mailcow provisioning is only available on the admin node.');
        }

        $validated = $this->validateMailcowInboundSettingsRequest($request);

        if ($validated !== []) {
            $this->saveMailcowInboundSettingsFromRequest($request, $mailcowInboundSettings, $validated);
        }

        $domain = trim((string) (
            $validated['mailcow_inbound_platform_domain']
            ?? Setting::get('mail.mailcow.inbound.platform_domain', 'gyms.software')
        ));

        $result = $mailcowProvisioning->provisionPlatformDomain($domain !== '' ? $domain : null);

        $this->finalizeSettingsWrite();

        $status = (string) ($result['status'] ?? '');
        $message = trim((string) ($result['message'] ?? ''));
        if ($status !== 'provisioned') {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', $message !== ''
                    ? 'Platform Mailcow inbox provisioning did not complete: '.$message
                    : 'Platform Mailcow inbox provisioning did not complete.');
        }

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Platform Mailcow inbox provisioned for '.($result['domain'] ?? $domain).'.');
    }

    public function provisionMailcowOutbound(
        Request $request,
        MailcowProvisioningService $mailcowProvisioning,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            abort(403, 'Platform outbound Mailcow provisioning is only available on the admin node.');
        }

        $result = $mailcowProvisioning->provisionPlatformOutboundMailer();

        $this->finalizeSettingsWrite();

        $status = (string) ($result['status'] ?? '');
        $message = trim((string) ($result['message'] ?? ''));
        if ($status !== 'provisioned') {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', $message !== ''
                    ? 'Platform outbound Mailcow mailer provisioning did not complete: '.$message
                    : 'Platform outbound Mailcow mailer provisioning did not complete.');
        }

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Platform outbound Mailcow mailer provisioned for '.($result['mailbox'] ?? 'noreply@gyms.software').'.');
    }

    public function updateMailOutbound(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'mail_from_address' => 'nullable|email|max:255',
            'mail_from_name' => 'nullable|string|max:255',
            'platform_mailer' => 'nullable|string|in:mailcow,smtp,sendmail,postmark,resend,log,array',
            'mailcow_host' => 'nullable|string|max:255',
            'mailcow_port' => 'nullable|integer|min:1|max:65535',
            'mailcow_username' => 'nullable|string|max:255',
            'mailcow_password' => 'nullable|string|max:5000',
            'mailcow_password_clear' => 'nullable|boolean',
            'mailcow_scheme' => 'nullable|string|in:smtp,smtps',
            'mailcow_timeout' => 'nullable|integer|min:1|max:120',
            'mailcow_ehlo_domain' => 'nullable|string|max:255',
        ]);

        Setting::set('mail_from_address', (string) ($validated['mail_from_address'] ?? ''));
        Setting::set('mail_from_name', (string) ($validated['mail_from_name'] ?? ''));

        $platformMailer = $this->normalizePlatformMailer((string) ($validated['platform_mailer'] ?? $this->defaultPlatformMailer()));
        Setting::set('mail.platform_mailer', $platformMailer);

        $mailcowConfig = (array) config('mail.mailers.mailcow', []);
        $mailcowHost = trim((string) ($validated['mailcow_host'] ?? ($mailcowConfig['host'] ?? '')));
        $mailcowPort = (int) ($validated['mailcow_port'] ?? ($mailcowConfig['port'] ?? 587));
        $mailcowUsername = trim((string) ($validated['mailcow_username'] ?? ($mailcowConfig['username'] ?? '')));
        $mailcowScheme = trim((string) ($validated['mailcow_scheme'] ?? ($mailcowConfig['scheme'] ?? 'smtp')));
        $mailcowTimeout = (int) ($validated['mailcow_timeout'] ?? ($mailcowConfig['timeout'] ?? 60));
        $mailcowEhloDomain = trim((string) ($validated['mailcow_ehlo_domain'] ?? ($mailcowConfig['local_domain'] ?? '')));
        $mailcowPassword = $this->resolveSecretInput(
            (string) ($validated['mailcow_password'] ?? ''),
            (string) (Setting::get('mail.mailers.mailcow.password', $mailcowConfig['password'] ?? '') ?? '')
        );

        Setting::set('mail.mailers.mailcow.host', $mailcowHost);
        Setting::set('mail.mailers.mailcow.port', max(1, $mailcowPort), 'integer');
        Setting::set('mail.mailers.mailcow.username', $mailcowUsername);
        Setting::set('mail.mailers.mailcow.scheme', $mailcowScheme !== '' ? $mailcowScheme : 'smtp');
        Setting::set('mail.mailers.mailcow.timeout', max(1, $mailcowTimeout), 'integer');
        Setting::set('mail.mailers.mailcow.local_domain', $mailcowEhloDomain);
        if ($request->boolean('mailcow_password_clear')) {
            Setting::set('mail.mailers.mailcow.password', '', 'encrypted');
            $mailcowPassword = '';
        } else {
            Setting::set('mail.mailers.mailcow.password', $mailcowPassword, 'encrypted');
        }

        config([
            'mail.from.address' => (string) ($validated['mail_from_address'] ?? ''),
            'mail.from.name' => (string) ($validated['mail_from_name'] ?? ''),
            'mail.mailers.cluster_relay.admin_mailer' => $platformMailer,
            'mail.mailers.mailcow.host' => $mailcowHost,
            'mail.mailers.mailcow.port' => max(1, $mailcowPort),
            'mail.mailers.mailcow.username' => $mailcowUsername,
            'mail.mailers.mailcow.password' => $mailcowPassword,
            'mail.mailers.mailcow.scheme' => $mailcowScheme !== '' ? $mailcowScheme : 'smtp',
            'mail.mailers.mailcow.timeout' => max(1, $mailcowTimeout),
            'mail.mailers.mailcow.local_domain' => $mailcowEhloDomain,
        ]);

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Outbound mail settings updated successfully.');
    }

    public function updateTwilio(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'account_sid' => ['nullable', 'string', 'max:255'],
            'auth_token' => ['nullable', 'string', 'max:5000'],
            'auth_token_clear' => ['nullable', 'boolean'],
            'webhook_base_url' => ['nullable', 'url', 'max:255'],
            'platform_sender' => ['nullable', 'string', 'max:11'],
            'platform_messaging_service_sid' => ['nullable', 'string', 'max:34'],
        ]);

        $accountSid = trim((string) ($validated['account_sid'] ?? ''));
        $webhookBaseUrl = rtrim(trim((string) ($validated['webhook_base_url'] ?? '')), '/');
        $platformSender = trim((string) ($validated['platform_sender'] ?? ''));
        $platformMessagingServiceSid = trim((string) ($validated['platform_messaging_service_sid'] ?? ''));

        Setting::set('services.twilio.account_sid', $accountSid);
        Setting::set('services.twilio.webhook_base_url', $webhookBaseUrl);
        Setting::set('services.twilio.platform_sender', $platformSender);
        Setting::set('services.twilio.platform_messaging_service_sid', $platformMessagingServiceSid);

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

        $resolvedAuthToken = $clearAuthToken
            ? ''
            : ($newAuthToken !== '' ? $newAuthToken : (string) Setting::get('services.twilio.auth_token', ''));

        config([
            'services.twilio.account_sid' => $accountSid,
            'services.twilio.auth_token' => $resolvedAuthToken,
            'services.twilio.webhook_base_url' => $webhookBaseUrl,
            'services.twilio.platform_sender' => $platformSender,
            'services.twilio.platform_messaging_service_sid' => $platformMessagingServiceSid,
        ]);

        $this->finalizeSettingsWrite();

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', 'Twilio settings updated successfully.');
    }

    public function testTwilio(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $accountSid = trim($this->scalarInput($request, 'account_sid', (string) Setting::get('services.twilio.account_sid', '')));
        $submittedAuthToken = $this->resolveSecretInput(
            $this->scalarInput($request, 'auth_token'),
            trim((string) Setting::get('services.twilio.auth_token', ''))
        );
        $authToken = $submittedAuthToken !== ''
            ? $submittedAuthToken
            : trim((string) Setting::get('services.twilio.auth_token', ''));

        if ($accountSid === '' || $authToken === '') {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', 'Twilio test failed: Account SID and Auth Token are required.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->withBasicAuth($accountSid, $authToken)
                ->get("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}.json");
        } catch (\Throwable) {
            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', 'Twilio test failed: unable to reach Twilio API endpoint.');
        }

        if (! $response->ok()) {
            $errorMessage = trim((string) ($response->json('message') ?? $response->json('detail') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return redirect()
                ->route('admin.settings.integrations')
                ->with('error', 'Twilio test failed: HTTP '.$response->status().'.'.$suffix);
        }

        $resolvedSid = trim((string) ($response->json('sid') ?? $accountSid));
        $friendlyName = trim((string) ($response->json('friendly_name') ?? ''));
        $message = $friendlyName !== ''
            ? "Twilio test passed for {$friendlyName} ({$resolvedSid})."
            : "Twilio test passed for account {$resolvedSid}.";

        return redirect()
            ->route('admin.settings.integrations')
            ->with('success', $message);
    }

    /**
     * Test third-party integration connectivity/configuration from admin settings.
     */
    public function testIntegration(
        Request $request,
        string $integration,
        CloudflareSaasService $cloudflareSaasService,
        NodePanelApiClient $nodePanelApiClient,
        VultrApiClient $vultrApiClient,
        GitHubDeployKeyService $gitHubDeployKeyService,
        ServerNodeLaunchConfigService $launchConfigService
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $integrationKey = strtolower(trim($integration));

        $result = match ($integrationKey) {
            'turnstile' => $this->testTurnstileIntegration($request),
            'cloudflare_saas' => $this->testCloudflareSaasIntegration($request, $cloudflareSaasService),
            'stripe' => $this->testStripeIntegration($request),
            'nodepanel_launch' => $this->testNodePanelLaunchIntegration($request, $nodePanelApiClient, $launchConfigService),
            'vultr_launch' => $this->testVultrLaunchIntegration($request, $vultrApiClient, $launchConfigService),
            'github_launch' => $this->testGitHubLaunchIntegration($request, $gitHubDeployKeyService, $launchConfigService),
            default => [
                'success' => false,
                'message' => "Unknown integration '{$integrationKey}'.",
            ],
        };

        $flashKey = ($result['success'] ?? false) ? 'success' : 'error';
        $message = (string) ($result['message'] ?? 'Integration test finished.');

        return redirect()->route('admin.settings.integrations')->with($flashKey, $message);
    }

    /**
     * @param  array<string, string>  $settings
     * @return array{attempted:int, failed:int, failed_nodes:array<int, string>}
     */
    protected function syncMailcastSettingsToClientNodes(array $settings): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->get();

        if ($nodes->isEmpty()) {
            return [
                'attempted' => 0,
                'failed' => 0,
                'failed_nodes' => [],
            ];
        }

        /** @var ClusterSyncJobService $clusterSyncJobs */
        $clusterSyncJobs = app(ClusterSyncJobService::class);
        $failedNodes = [];

        foreach ($nodes as $node) {
            $dispatch = $clusterSyncJobs->dispatchToNodeOrQueue(
                node: $node,
                eventType: 'platform_mailcast_settings_sync',
                endpoint: '/api/internal/config/mailcast/sync',
                payload: [
                    'settings' => $settings,
                ],
                direction: 'admin_to_client',
                timeoutSeconds: 20,
                queueOnFailure: false,
                auditPayload: [
                    'settings' => $this->redactedMailcastSettings($settings),
                ],
                persistDelivered: false,
            );

            if (($dispatch['success'] ?? false) === true) {
                continue;
            }

            $failedNodes[] = $this->labelNode($node);
        }

        $failedNodes = array_values(array_unique($failedNodes));

        return [
            'attempted' => $nodes->count(),
            'failed' => count($failedNodes),
            'failed_nodes' => $failedNodes,
        ];
    }

    private function normalizeMailcastBaseUrl(?string $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return 'https://mailcast.co';
        }

        if (! preg_match('#^https?://#i', $raw)) {
            $raw = 'https://'.ltrim($raw, '/');
        }

        $parts = parse_url($raw);
        if (! is_array($parts) || empty($parts['host'])) {
            return 'https://mailcast.co';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (! in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':'.(int) $parts['port'] : '';

        return rtrim($scheme.'://'.$host.$port, '/');
    }

    /**
     * @param  array<string, string>  $settings
     * @return array<string, string>
     */
    protected function redactedMailcastSettings(array $settings): array
    {
        $redacted = $settings;

        if (array_key_exists('services.mailcast.api_token', $redacted) && trim((string) $redacted['services.mailcast.api_token']) !== '') {
            $redacted['services.mailcast.api_token'] = '[REDACTED]';
        }

        return $redacted;
    }

    protected function labelNode(ServerNode $node): string
    {
        $name = trim((string) $node->name);
        if ($name !== '') {
            return $name;
        }

        $url = trim((string) $node->url);
        if ($url !== '') {
            return $url;
        }

        return (string) ($node->uuid ?: ('node#'.$node->id));
    }

    /**
     * Send a security action or emergency mode to every gym server. A
     * failure here must not undo or hide what was already done on this server.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function sendToGymServers(string $action, array $data = []): array
    {
        try {
            return app(LoginSecurityClusterSyncService::class)->syncSecurityAction($action, $data);
        } catch (\Throwable $e) {
            report($e);

            return ['error' => true];
        }
    }

    /**
     * One short sentence on how the gym servers took the change. Empty when
     * there are no other servers or nothing was sent.
     *
     * @param  array<int, array<string, mixed>>  $results
     */
    protected function gymServersNote(array $results): string
    {
        $attempted = 0;
        $failed = [];
        $retrying = [];

        foreach ($results as $result) {
            if (! empty($result['error'])) {
                return ' This change could not be sent to the gym servers. Check the server nodes page.';
            }

            $attempted = max($attempted, (int) ($result['attempted'] ?? 0));
            $failed = array_merge($failed, (array) ($result['failed_nodes'] ?? []));
            $retrying = array_merge($retrying, (array) ($result['queued_nodes'] ?? []));
        }

        if ($attempted === 0) {
            return '';
        }

        $failed = array_values(array_unique($failed));
        $retrying = array_values(array_unique($retrying));

        if ($failed === []) {
            return " Also done on all {$attempted} gym server(s).";
        }

        $note = ' Not yet done on '.count($failed)." of {$attempted} gym server(s).";
        if ($retrying !== []) {
            $note .= ' Retrying: '.implode(', ', $retrying).'.';
        }

        $notRetrying = array_values(array_diff($failed, $retrying));
        if ($notRetrying !== []) {
            $note .= ' Failed: '.implode(', ', $notRetrying).'.';
        }

        return $note;
    }

    /**
     * Remove the cached config file (same effect as artisan config:clear).
     */
    protected function clearConfigCacheFile(): void
    {
        $configCachePath = app()->getCachedConfigPath();

        if (File::exists($configCachePath)) {
            File::delete($configCachePath);
        }
    }

    /**
     * Remove compiled Blade files (same effect as artisan view:clear).
     */
    protected function clearCompiledViews(): void
    {
        $compiledPath = config('view.compiled');
        if (! is_string($compiledPath) || $compiledPath === '' || ! File::isDirectory($compiledPath)) {
            return;
        }

        $compiledViews = File::glob(rtrim($compiledPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'*.php') ?: [];

        foreach ($compiledViews as $compiledView) {
            File::delete($compiledView);
        }
    }

    protected function finalizeSettingsWrite(): void
    {
        $this->forgetCachedSettings();
        $this->clearConfigCacheFile();
        $this->clearCompiledViews();
    }

    /**
     * Forget what a settings save can make stale: every cached setting, and the
     * Vultr region list fetched with the launch token.
     *
     * Not Cache::flush(). The default store also holds pending signup codes,
     * login and OTP throttles and kiosk PIN lockouts, and flushing it on every
     * admin save expired signup codes mid-signup and reset every limit.
     */
    protected function forgetCachedSettings(): void
    {
        Setting::clearCache();
        app(VultrRegionCatalogService::class)->forgetLiveCache();
    }

    /**
     * @return array<string, mixed>
     */
    private function validateMailcowInboundSettingsRequest(Request $request): array
    {
        return $request->validate([
            'mailcow_inbound_platform_domain' => 'nullable|string|max:255',
            'mailcow_inbound_mx_host' => 'nullable|string|max:255',
            'mailcow_inbound_storage_path' => 'nullable|string|max:255',
            'mailcow_inbound_webhook_secret' => 'nullable|string|max:5000',
            'mailcow_provisioning_enabled' => 'nullable|boolean',
            'mailcow_api_base_url' => 'nullable|string|max:255',
            'mailcow_api_key' => 'nullable|string|max:5000',
            'mailcow_api_key_clear' => 'nullable|boolean',
            'mailcow_server_ipv4' => 'nullable|ipv4',
            'mailcow_server_ipv6' => 'nullable|ipv6',
            'mailcow_smtp_tlsa_value' => 'nullable|string|max:255',
            'mailcow_tenant_reply_local_part' => 'nullable|string|max:64',
            'mailcow_tenant_catch_all_enabled' => 'nullable|boolean',
            'mailcow_tenant_local_parts' => 'nullable|string|max:255',
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function saveMailcowInboundSettingsFromRequest(
        Request $request,
        MailcowInboundSettingsService $mailcowInboundSettings,
        array $validated
    ): void {
        $mailcowWebhookSecret = $this->resolveSecretInput(
            (string) ($validated['mailcow_inbound_webhook_secret'] ?? ''),
            $mailcowInboundSettings->webhookSecret()
        );

        $mailcowInboundSettings->saveAdminRuntimeSettings([
            'platform_domain' => $validated['mailcow_inbound_platform_domain'] ?? '',
            'mx_host' => $validated['mailcow_inbound_mx_host'] ?? '',
            'storage_path' => $validated['mailcow_inbound_storage_path'] ?? 'mailcow-inbound',
            'webhook_secret' => $mailcowWebhookSecret,
        ]);
        $this->saveMailcowProvisioningSettings($request, $validated);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function saveMailcowProvisioningSettings(Request $request, array $validated): void
    {
        $mailcowProvisioningConfig = (array) config('services.mailcow.provisioning', []);
        $mxHost = strtolower(trim((string) (
            $validated['mailcow_inbound_mx_host']
            ?? Setting::get('mail.mailcow.inbound.mx_host', $mailcowProvisioningConfig['mx_host'] ?? '')
        ), '.'));
        $baseUrl = rtrim(trim((string) (
            $validated['mailcow_api_base_url']
            ?? $mailcowProvisioningConfig['base_url']
            ?? ''
        )), '/');
        $serverIpv4 = trim((string) (
            $validated['mailcow_server_ipv4']
            ?? Setting::get('services.mailcow.provisioning.server_ipv4', $mailcowProvisioningConfig['server_ipv4'] ?? '')
        ));
        $serverIpv6 = trim((string) (
            $validated['mailcow_server_ipv6']
            ?? Setting::get('services.mailcow.provisioning.server_ipv6', $mailcowProvisioningConfig['server_ipv6'] ?? '')
        ));
        $smtpTlsaValue = preg_replace('/\s+/', ' ', strtolower(trim((string) (
            $validated['mailcow_smtp_tlsa_value']
            ?? Setting::get('services.mailcow.provisioning.smtp_tlsa_value', $mailcowProvisioningConfig['smtp_tlsa_value'] ?? '')
        )))) ?? '';
        $existingApiKey = trim((string) (
            Setting::get('services.mailcow.provisioning.api_key', $mailcowProvisioningConfig['api_key'] ?? '')
            ?? ''
        ));
        $apiKey = $this->resolveSecretInput(
            (string) ($validated['mailcow_api_key'] ?? ''),
            $existingApiKey
        );
        $replyLocalPart = $this->normalizeMailcowLocalPart((string) (
            $validated['mailcow_tenant_reply_local_part']
            ?? $mailcowProvisioningConfig['reply_local_part']
            ?? 'reply'
        ));
        $replyLocalPart = $replyLocalPart !== '' ? $replyLocalPart : 'reply';
        $localParts = $this->normalizeMailcowLocalParts((string) ($validated['mailcow_tenant_local_parts'] ?? ''));
        if ($localParts === []) {
            $localParts = [$replyLocalPart];
        }

        Setting::set('services.mailcow.provisioning.enabled', $request->boolean('mailcow_provisioning_enabled'), 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', $baseUrl);
        Setting::set('services.mailcow.provisioning.mx_host', $mxHost);
        Setting::set('services.mailcow.provisioning.server_ipv4', $serverIpv4);
        Setting::set('services.mailcow.provisioning.server_ipv6', $serverIpv6);
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', $smtpTlsaValue);
        Setting::set('services.mailcow.provisioning.reply_local_part', $replyLocalPart);
        Setting::set('services.mailcow.provisioning.catch_all_enabled', $request->boolean('mailcow_tenant_catch_all_enabled'), 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', $localParts, 'json');

        if ($request->boolean('mailcow_api_key_clear')) {
            Setting::set('services.mailcow.provisioning.api_key', '', 'encrypted');
        } else {
            Setting::set('services.mailcow.provisioning.api_key', $apiKey, 'encrypted');
        }
    }

    private function formatMailcowLocalParts(mixed $value): string
    {
        return implode(', ', $this->normalizeMailcowLocalParts($value));
    }

    /**
     * @return array<int, string>
     */
    private function normalizeMailcowLocalParts(mixed $value): array
    {
        $parts = is_array($value)
            ? $value
            : preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);

        $normalized = [];
        foreach ($parts ?: [] as $part) {
            $part = $this->normalizeMailcowLocalPart((string) $part);
            if ($part !== '') {
                $normalized[] = $part;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function normalizeMailcowLocalPart(string $localPart): string
    {
        return trim((string) preg_replace('/[^a-z0-9]/', '', strtolower($localPart)), '.');
    }

    protected function resolveSecretInput(string $submittedValue, string $existingValue = ''): string
    {
        $value = trim($submittedValue);

        if ($value === '' || $value === self::MASKED_SECRET_PLACEHOLDER) {
            return $existingValue;
        }

        return $value;
    }

    /**
     * Purge all soft-deleted rows (system-wide).
     *
     * This is destructive and cannot be undone.
     */
    public function purgeSoftDeletedRows(Request $request, SoftDeletePurgeService $purgeService): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'confirm_text' => ['required', 'string', 'max:20'],
        ]);

        $confirmText = strtoupper(trim((string) ($validated['confirm_text'] ?? '')));
        if ($confirmText !== 'PURGE') {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Confirmation text did not match. Type PURGE to run this action.',
                    'errors' => [
                        'confirm_text' => ['Confirmation text did not match. Type PURGE to run this action.'],
                    ],
                ], 422);
            }

            return redirect()->route('admin.settings.index')
                ->with('error', 'Confirmation text did not match. Type PURGE to run this action.');
        }

        $connectionCandidates = array_values(array_unique(array_filter([
            DB::getDefaultConnection(),
            (string) config('tenancy.tenant_connection', 'tenant'),
        ])));

        $processedDatabases = [];
        $results = [];
        $errors = [];

        foreach ($connectionCandidates as $connectionName) {
            try {
                $connection = DB::connection($connectionName);
                $databaseName = (string) ($connection->getDatabaseName() ?? '');

                if ($databaseName !== '' && in_array($databaseName, $processedDatabases, true)) {
                    continue;
                }

                if ($databaseName !== '') {
                    $processedDatabases[] = $databaseName;
                }

                $schema = Schema::connection($connectionName);
                if ($schema->hasTable('gyms') && $schema->hasColumn('gyms', 'deleted_at')) {
                    $deletedGymRows = (int) Gym::on($connectionName)->onlyTrashed()->forceDelete();
                    if ($deletedGymRows > 0) {
                        $key = $connectionName.'.gyms';
                        $results[$key] = ($results[$key] ?? 0) + $deletedGymRows;
                    }
                }

                foreach ($purgeService->purgeAllSoftDeletedRows($connectionName) as $table => $count) {
                    $key = $connectionName.'.'.$table;
                    $results[$key] = ($results[$key] ?? 0) + (int) $count;
                }
            } catch (\Throwable $e) {
                $errors[] = $connectionName.': '.$e->getMessage();
            }
        }

        try {
            AuditLog::logCustomEvent('system.soft_deletes_purged', null, null, [
                'rows_removed' => array_sum($results),
                'tables' => count($results),
                'errors' => $errors,
            ]);
        } catch (\Throwable) {
            // Audit logging must never block the purge result.
        }

        if (! $results && ! $errors) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Soft-delete purge complete — nothing to remove.',
                    'results' => [],
                ]);
            }

            return redirect()->route('admin.settings.index')
                ->with('success', 'Soft-delete purge complete — nothing to remove.');
        }

        if ($request->expectsJson()) {
            $total = array_sum($results);
            $tableCount = count($results);
            $message = $results
                ? "Soft-delete purge complete — removed {$total} row(s) across {$tableCount} table(s)."
                : 'Soft-delete purge finished with errors.';

            if ($errors) {
                $message .= ' Connection errors: '.implode(' | ', $errors);
            }

            return response()->json([
                'message' => $message,
                'results' => $results,
                'errors' => $errors,
            ], $errors && ! $results ? 500 : 200);
        }

        $redirect = redirect()->route('admin.settings.index');

        if ($results) {
            $total = array_sum($results);
            $tableCount = count($results);

            $redirect = $redirect
                ->with('success', "Soft-delete purge complete — removed {$total} row(s) across {$tableCount} table(s).")
                ->with('purge_soft_deletes_results', $results);
        }

        if ($errors) {
            $redirect = $redirect->with('error', 'Soft-delete purge connection errors: '.implode(' | ', $errors));
        }

        return $redirect;
    }

    /**
     * Update a value in the .env file.
     */
    protected function updateEnvFile(string $key, string $value): void
    {
        $envPath = base_path('.env');

        if (! file_exists($envPath)) {
            return;
        }

        $envContent = file_get_contents($envPath);
        $pattern = "/^{$key}=.*/m";
        $replacement = "{$key}={$value}";

        if (preg_match($pattern, $envContent)) {
            // Key exists, update it
            $envContent = preg_replace($pattern, $replacement, $envContent);
        } else {
            // Key doesn't exist, append it
            $envContent .= "\n{$replacement}";
        }

        file_put_contents($envPath, $envContent);
    }

    /**
     * @return array<string, string>
     */
    protected function normalizeCountryLocaleMap(mixed $rawMap, LocaleResolver $resolver): array
    {
        if (! is_array($rawMap)) {
            return [];
        }

        $normalized = [];

        foreach ($rawMap as $countryCode => $locale) {
            if (! is_string($countryCode) || ! is_string($locale)) {
                continue;
            }

            $normalizedCountryCode = strtoupper(trim($countryCode));
            if (preg_match('/^[A-Z]{2}$/', $normalizedCountryCode) !== 1) {
                continue;
            }

            $normalizedLocale = $resolver->normalizeToSupported($locale);
            if ($normalizedLocale === null) {
                continue;
            }

            $normalized[$normalizedCountryCode] = $normalizedLocale;
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    protected function parseCountryLocaleMapJson(string $rawJson, LocaleResolver $resolver): array
    {
        $candidate = trim($rawJson);
        if ($candidate === '') {
            return [];
        }

        $decoded = json_decode($candidate, true);
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('Country to locale map must be valid JSON.');
        }

        $normalized = [];

        foreach ($decoded as $countryCode => $locale) {
            if (! is_string($countryCode) || trim($countryCode) === '') {
                throw new \InvalidArgumentException('Each country entry must use a 2-letter country code key.');
            }

            if (! is_string($locale) || trim($locale) === '') {
                throw new \InvalidArgumentException("Country '{$countryCode}' must map to a locale string.");
            }

            $normalizedCountryCode = strtoupper(trim($countryCode));
            if (preg_match('/^[A-Z]{2}$/', $normalizedCountryCode) !== 1) {
                throw new \InvalidArgumentException("Invalid country code '{$countryCode}'. Use 2-letter country codes like ES, BR, DE.");
            }

            $normalizedLocale = $resolver->normalizeToSupported($locale);
            if ($normalizedLocale === null) {
                throw new \InvalidArgumentException("Country '{$countryCode}' has an unsupported locale '{$locale}'.");
            }

            $normalized[$normalizedCountryCode] = $normalizedLocale;
        }

        ksort($normalized);

        return $normalized;
    }

    private function normalizeBaseDomain(string $raw): string
    {
        $candidate = strtolower(trim($raw));
        if ($candidate === '') {
            return 'gyms.software';
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = trim($candidate, " \t\n\r\0\x0B./");
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        return $candidate !== '' ? $candidate : 'gyms.software';
    }

    private function normalizeFallbackOrigin(string $raw): string
    {
        $candidate = trim($raw);
        if ($candidate === '') {
            return '';
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            $port = parse_url($candidate, PHP_URL_PORT);

            if (is_string($host) && $host !== '') {
                return is_int($port) && $port > 0 ? $host.':'.$port : $host;
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        return $candidate;
    }

    /**
     * @return array{
     *   provided: bool,
     *   accounts: array<int, array{
     *     id: string,
     *     label: string,
     *     token: string,
     *     default_region: string|null,
     *     default_plan: string|null,
     *     default_os_id: string|null,
     *     ssh_key_id: string|null
     *   }>,
     *   error: string|null
     * }
     */
    protected function resolveVultrAccountsFromRequest(
        Request $request,
        ServerNodeLaunchConfigService $launchConfigService
    ): array {
        $accountsJson = trim($this->scalarInput($request, 'launch_vultr_accounts_json'));
        $storedAccounts = $launchConfigService->vultrAccounts();
        $submittedSharedToken = $this->resolveSecretInput(
            $this->scalarInput($request, 'launch_vultr_shared_api_token'),
            trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? ''))
        );
        $storedSharedToken = trim((string) (Setting::get('cluster.launch.vultr.shared_api_token', '') ?? ''));
        $resolvedSharedToken = $submittedSharedToken !== '' ? $submittedSharedToken : $storedSharedToken;

        if ($accountsJson === '') {
            return [
                'provided' => false,
                'accounts' => $storedAccounts,
                'error' => null,
            ];
        }

        $decoded = json_decode($accountsJson, true);
        if (! is_array($decoded)) {
            return [
                'provided' => true,
                'accounts' => [],
                'error' => 'Vultr accounts JSON is invalid.',
            ];
        }

        $existingById = [];
        foreach ($storedAccounts as $storedAccount) {
            $accountId = trim((string) ($storedAccount['id'] ?? ''));
            if ($accountId === '') {
                continue;
            }

            $existingById[$accountId] = $storedAccount;
        }

        $accounts = [];
        $seenIds = [];

        foreach ($decoded as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = trim((string) ($row['id'] ?? ''));
            $label = trim((string) ($row['label'] ?? ''));
            $submittedToken = trim((string) ($row['token'] ?? ''));
            $keepToken = filter_var($row['keep_token'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $defaultRegion = $this->normalizeOptionalLaunchString($row['default_region'] ?? null);
            $defaultPlan = $this->normalizeOptionalLaunchString($row['default_plan'] ?? null);
            $defaultOsId = $this->normalizeOptionalLaunchString($row['default_os_id'] ?? null);
            $sshKeyId = $this->normalizeOptionalLaunchString($row['ssh_key_id'] ?? null);

            $hasAnyValue = $id !== ''
                || $label !== ''
                || $submittedToken !== ''
                || $keepToken
                || $defaultRegion !== null
                || $defaultPlan !== null
                || $defaultOsId !== null
                || $sshKeyId !== null;

            if (! $hasAnyValue) {
                continue;
            }

            if ($id === '') {
                return [
                    'provided' => true,
                    'accounts' => [],
                    'error' => 'Each Vultr account entry must include an ID.',
                ];
            }

            if (isset($seenIds[$id])) {
                return [
                    'provided' => true,
                    'accounts' => [],
                    'error' => "Duplicate Vultr account ID '{$id}' detected.",
                ];
            }
            $seenIds[$id] = true;

            if ($label === '') {
                return [
                    'provided' => true,
                    'accounts' => [],
                    'error' => "Vultr account '{$id}' is missing a label.",
                ];
            }

            $existingToken = trim((string) ($existingById[$id]['token'] ?? ''));
            $resolvedToken = $submittedToken !== ''
                ? $submittedToken
                : (($keepToken || $existingToken !== '') ? $existingToken : $resolvedSharedToken);

            if ($resolvedToken === '') {
                return [
                    'provided' => true,
                    'accounts' => [],
                    'error' => "Vultr account '{$id}' is missing an API token.",
                ];
            }

            $accounts[] = [
                'id' => $id,
                'label' => $label,
                'token' => $resolvedToken,
                'default_region' => $defaultRegion,
                'default_plan' => $defaultPlan,
                'default_os_id' => $defaultOsId,
                'ssh_key_id' => $sshKeyId,
            ];
        }

        return [
            'provided' => true,
            'accounts' => $accounts,
            'error' => null,
        ];
    }

    private function normalizeOptionalLaunchString(mixed $value): ?string
    {
        $resolved = trim((string) ($value ?? ''));

        return $resolved === '' ? null : $resolved;
    }

    protected function hasCloudflareApiTokenConfigured(): bool
    {
        $tokenSettingExists = Setting::query()
            ->where('key', 'cluster.cloudflare.api_token')
            ->exists();

        if ($tokenSettingExists) {
            $dbToken = Setting::get('cluster.cloudflare.api_token');

            return is_string($dbToken) && trim($dbToken) !== '';
        }

        $envToken = (string) config('cluster.cloudflare.api_token', '');

        return trim($envToken) !== '';
    }

    protected function hasCloudflareTunnelApiTokenConfigured(): bool
    {
        $tokenSettingExists = Setting::query()
            ->where('key', 'cluster.cloudflare.tunnel_api_token')
            ->exists();

        if ($tokenSettingExists) {
            $dbToken = Setting::get('cluster.cloudflare.tunnel_api_token');

            return is_string($dbToken) && trim($dbToken) !== '';
        }

        $envToken = (string) config('cluster.cloudflare.tunnel_api_token', '');

        return trim($envToken) !== '';
    }

    protected function hasMailcowPasswordConfigured(): bool
    {
        $tokenSettingExists = Setting::query()
            ->where('key', 'mail.mailers.mailcow.password')
            ->exists();

        if ($tokenSettingExists) {
            $dbToken = Setting::get('mail.mailers.mailcow.password');

            return is_string($dbToken) && trim($dbToken) !== '';
        }

        $envToken = (string) config('mail.mailers.mailcow.password', '');

        return trim($envToken) !== '';
    }

    protected function hasMailcowApiKeyConfigured(): bool
    {
        $tokenSettingExists = Setting::query()
            ->where('key', 'services.mailcow.provisioning.api_key')
            ->exists();

        if ($tokenSettingExists) {
            $dbToken = Setting::get('services.mailcow.provisioning.api_key');

            return is_string($dbToken) && trim($dbToken) !== '';
        }

        $envToken = (string) config('services.mailcow.provisioning.api_key', '');

        return trim($envToken) !== '';
    }

    protected function hasTwilioAuthTokenConfigured(): bool
    {
        $tokenSettingExists = Setting::query()
            ->where('key', 'services.twilio.auth_token')
            ->exists();

        if ($tokenSettingExists) {
            $dbToken = Setting::get('services.twilio.auth_token');

            return is_string($dbToken) && trim($dbToken) !== '';
        }

        $envToken = (string) config('services.twilio.auth_token', '');

        return trim($envToken) !== '';
    }

    /**
     * @return array<int, string>
     */
    protected function platformMailerChoices(): array
    {
        $mailers = (array) config('mail.mailers', []);
        $choices = [];

        foreach (['mailcow', 'smtp', 'sendmail', 'postmark', 'resend', 'log', 'array'] as $mailer) {
            if (isset($mailers[$mailer])) {
                $choices[] = $mailer;
            }
        }

        return $choices;
    }

    protected function defaultPlatformMailer(): string
    {
        return $this->normalizePlatformMailer((string) config(
            'mail.mailers.cluster_relay.admin_mailer',
            config('mail.default', 'log')
        ));
    }

    protected function normalizePlatformMailer(string $mailer): string
    {
        $candidate = trim($mailer);
        $choices = $this->platformMailerChoices();

        if (in_array($candidate, $choices, true)) {
            return $candidate;
        }

        return $choices[0] ?? 'log';
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testTurnstileIntegration(Request $request): array
    {
        $hasSubmittedTurnstileFields = $request->exists('cloudflare_sitekey')
            || $request->exists('cloudflare_secretkey')
            || $request->exists('cloudflare_turnstile_enabled');

        $enabled = $hasSubmittedTurnstileFields
            ? $request->boolean('cloudflare_turnstile_enabled')
            : (bool) config('services.cloudflare_turnstile.enabled', false);

        $siteKey = $hasSubmittedTurnstileFields
            ? trim($this->scalarInput($request, 'cloudflare_sitekey'))
            : trim((string) config('services.cloudflare_turnstile.sitekey', ''));

        $secret = $hasSubmittedTurnstileFields
            ? $this->resolveSecretInput(
                $this->scalarInput($request, 'cloudflare_secretkey'),
                trim((string) config('services.cloudflare_turnstile.secret', ''))
            )
            : trim((string) config('services.cloudflare_turnstile.secret', ''));

        if (! $enabled) {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile is disabled. Enable it first, then test again.',
            ];
        }

        if ($siteKey === '' || $secret === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile requires both Site Key and Secret Key.',
            ];
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(10)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    // Intentionally invalid token to verify connectivity + secret validity.
                    'response' => 'admin-settings-integration-test-token',
                ]);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile test failed: unable to reach siteverify endpoint.',
            ];
        }

        if (! $response->ok()) {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile test failed: HTTP '.$response->status().' from siteverify endpoint.',
            ];
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile test failed: invalid JSON response.',
            ];
        }

        $errorCodes = array_map('strval', (array) ($payload['error-codes'] ?? []));

        if (in_array('invalid-input-secret', $errorCodes, true)) {
            return [
                'success' => false,
                'message' => 'Cloudflare Turnstile test failed: Secret Key is invalid for this site.',
            ];
        }

        if (($payload['success'] ?? false) === true) {
            return [
                'success' => true,
                'message' => 'Cloudflare Turnstile test passed.',
            ];
        }

        $codes = $errorCodes !== [] ? implode(', ', $errorCodes) : 'none';

        return [
            'success' => true,
            'message' => "Cloudflare Turnstile is reachable and key configuration looks valid (test response codes: {$codes}).",
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testCloudflareSaasIntegration(Request $request, CloudflareSaasService $cloudflareSaasService): array
    {
        $runtime = $cloudflareSaasService->runtimeConfig();
        $hasSubmittedSaasFields = $request->exists('cloudflare_saas_enabled')
            || $request->exists('cloudflare_saas_zone_id')
            || $request->exists('cloudflare_saas_api_token');

        $enabled = $hasSubmittedSaasFields
            ? $request->boolean('cloudflare_saas_enabled')
            : (bool) ($runtime['enabled'] ?? false);

        if (! $enabled) {
            return [
                'success' => false,
                'message' => 'Cloudflare SaaS is disabled. Enable it first, then test again.',
            ];
        }

        $zoneId = $hasSubmittedSaasFields
            ? trim($this->scalarInput($request, 'cloudflare_saas_zone_id'))
            : trim((string) ($runtime['zone_id'] ?? ''));

        $submittedApiToken = $this->resolveSecretInput(
            $this->scalarInput($request, 'cloudflare_saas_api_token'),
            trim((string) (Setting::get('cluster.cloudflare.api_token', config('cluster.cloudflare.api_token', '')) ?? ''))
        );
        $storedApiToken = trim((string) (Setting::get('cluster.cloudflare.api_token', config('cluster.cloudflare.api_token', '')) ?? ''));
        $apiToken = $submittedApiToken !== '' ? $submittedApiToken : $storedApiToken;

        if ($zoneId === '' || $apiToken === '') {
            return [
                'success' => false,
                'message' => 'Cloudflare SaaS is missing required config (Zone ID or API token).',
            ];
        }

        try {
            $response = Http::baseUrl('https://api.cloudflare.com/client/v4/')
                ->withToken($apiToken)
                ->acceptJson()
                ->timeout(15)
                ->get("zones/{$zoneId}/custom_hostnames", [
                    'page' => 1,
                    'per_page' => 1,
                ]);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Cloudflare SaaS test failed: unable to reach Cloudflare API endpoint.',
            ];
        }
        if (! $response->ok()) {
            $errorMessage = trim((string) ($response->json('errors.0.message') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return [
                'success' => false,
                'message' => 'Cloudflare SaaS test failed: HTTP '.$response->status().'.'.$suffix,
            ];
        }

        $payload = $response->json();
        if (! is_array($payload) || ($payload['success'] ?? false) !== true) {
            $errorMessage = trim((string) ($response->json('errors.0.message') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return [
                'success' => false,
                'message' => 'Cloudflare SaaS test failed: Cloudflare API returned unsuccessful response.'.$suffix,
            ];
        }

        $count = (int) ($payload['result_info']['total_count'] ?? 0);

        return [
            'success' => true,
            'message' => "Cloudflare SaaS test passed for zone {$zoneId} (custom hostnames visible: {$count}).",
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testStripeIntegration(Request $request): array
    {
        $hasSubmittedStripeFields = $request->exists('stripe_billing_enabled')
            || $request->exists('stripe_publishable_key')
            || $request->exists('stripe_secret_key');

        $billingEnabled = $hasSubmittedStripeFields
            ? $request->boolean('stripe_billing_enabled')
            : (bool) config('services.stripe.billing_enabled', false);

        $publishableKey = $hasSubmittedStripeFields
            ? trim($this->scalarInput($request, 'stripe_publishable_key'))
            : trim((string) config('services.stripe.key', ''));

        $submittedSecretKey = $this->resolveSecretInput(
            $this->scalarInput($request, 'stripe_secret_key'),
            trim((string) config('services.stripe.secret', ''))
        );
        $secretKey = $submittedSecretKey !== ''
            ? $submittedSecretKey
            : trim((string) config('services.stripe.secret', ''));

        if ($secretKey === '') {
            return [
                'success' => false,
                'message' => 'Stripe test failed: Secret Key is missing.',
            ];
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(10)
                ->withBasicAuth($secretKey, '')
                ->get('https://api.stripe.com/v1/account');
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Stripe test failed: unable to reach Stripe API endpoint.',
            ];
        }

        if (! $response->ok()) {
            $errorMessage = trim((string) ($response->json('error.message') ?? ''));
            $suffix = $errorMessage !== '' ? ' '.$errorMessage : '';

            return [
                'success' => false,
                'message' => 'Stripe test failed: HTTP '.$response->status().'.'.$suffix,
            ];
        }

        $accountId = (string) ($response->json('id') ?? '');
        $mode = str_starts_with($secretKey, 'sk_live_')
            ? 'live'
            : (str_starts_with($secretKey, 'sk_test_') ? 'test' : 'unknown');

        $parts = [
            'Stripe test passed'.($accountId !== '' ? " (account {$accountId})" : '').'.',
            "Detected key mode: {$mode}.",
        ];

        if (! $billingEnabled) {
            $parts[] = 'Billing toggle is currently disabled.';
        }

        if ($publishableKey === '') {
            $parts[] = 'Publishable Key is empty.';
        }

        return [
            'success' => true,
            'message' => implode(' ', $parts),
        ];
    }

    /**
     * @param array<string, mixed> $validated
     * @return array{siteType: string, phpVersion: string, databaseEngine: string}
     */
    protected function buildNodePanelDefaultsFromInput(array $validated): array
    {
        $siteType = strtolower(trim((string) ($validated['launch_nodepanel_default_site_type'] ?? 'laravel')));
        if (!in_array($siteType, ['php', 'laravel', 'symfony', 'static'], true)) {
            $siteType = 'laravel';
        }

        $databaseEngine = strtolower(trim((string) ($validated['launch_nodepanel_default_database_engine'] ?? 'mariadb')));
        if (!in_array($databaseEngine, ['mysql', 'mariadb'], true)) {
            $databaseEngine = 'mariadb';
        }

        return [
            'siteType' => $siteType,
            'phpVersion' => app(ServerNodeLaunchConfigService::class)->normalizeNodePanelPhpVersion(
                (string) ($validated['launch_nodepanel_default_php_version'] ?? '8.4')
            ),
            'databaseEngine' => $databaseEngine,
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testNodePanelLaunchIntegration(
        Request $request,
        NodePanelApiClient $nodePanelApiClient,
        ServerNodeLaunchConfigService $launchConfigService
    ): array {
        $baseUrl = trim($this->scalarInput($request, 'launch_nodepanel_base_url'));
        if ($baseUrl === '') {
            $baseUrl = $launchConfigService->nodePanelBaseUrl();
        }

        $submittedToken = $this->resolveSecretInput(
            $this->scalarInput($request, 'launch_nodepanel_api_token'),
            trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? ''))
        );
        $storedToken = trim((string) (Setting::get('cluster.launch.nodepanel.api_token', '') ?? ''));
        $token = $submittedToken !== '' ? $submittedToken : $storedToken;

        if ($baseUrl === '') {
            return [
                'success' => false,
                'message' => 'NodePanel launch test failed: base URL is missing.',
            ];
        }

        if ($token === '') {
            return [
                'success' => false,
                'message' => 'NodePanel launch test failed: API token is missing.',
            ];
        }

        try {
            $payload = $nodePanelApiClient->testConnection($baseUrl, $token);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'NodePanel launch test failed: '.$e->getMessage(),
            ];
        }

        $workspace = trim((string) data_get($payload, 'workspace.name', ''));
        $scopes = data_get($payload, 'effectiveScopes');
        $scopeCount = is_array($scopes) ? count($scopes) : 0;

        return [
            'success' => true,
            'message' => 'NodePanel launch test passed.'
                . ($workspace !== '' ? " Workspace: {$workspace}." : '')
                . ($scopeCount > 0 ? " Credential has {$scopeCount} scopes." : ''),
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testVultrLaunchIntegration(
        Request $request,
        VultrApiClient $vultrApiClient,
        ServerNodeLaunchConfigService $launchConfigService
    ): array {
        $resolved = $this->resolveVultrAccountsFromRequest($request, $launchConfigService);
        if ($resolved['error'] !== null) {
            return [
                'success' => false,
                'message' => 'Vultr launch test failed: '.$resolved['error'],
            ];
        }

        $accounts = $resolved['accounts'];

        if ($accounts === []) {
            return [
                'success' => false,
                'message' => 'Vultr launch test failed: no account is configured.',
            ];
        }

        $account = $accounts[0];
        $token = trim((string) ($account['token'] ?? ''));
        if ($token === '') {
            return [
                'success' => false,
                'message' => 'Vultr launch test failed: selected account token is empty.',
            ];
        }

        try {
            $accountPayload = $vultrApiClient->testAccount($token);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Vultr launch test failed: '.$e->getMessage(),
            ];
        }

        $name = trim((string) ($accountPayload['name'] ?? $account['label'] ?? 'configured account'));

        return [
            'success' => true,
            'message' => "Vultr launch test passed for {$name}.",
        ];
    }

    /**
     * @return array{success: bool, message: string}
     */
    protected function testGitHubLaunchIntegration(
        Request $request,
        GitHubDeployKeyService $gitHubDeployKeyService,
        ServerNodeLaunchConfigService $launchConfigService
    ): array {
        $submittedToken = $this->resolveSecretInput(
            $this->scalarInput($request, 'launch_github_api_token'),
            trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? ''))
        );
        $storedToken = trim((string) (Setting::get('cluster.launch.github.api_token', '') ?? ''));
        $token = $submittedToken !== '' ? $submittedToken : $storedToken;

        if ($token === '') {
            return [
                'success' => false,
                'message' => 'GitHub launch test failed: API token is missing.',
            ];
        }

        $defaults = $launchConfigService->githubDefaultRepo();
        $owner = trim($this->scalarInput($request, 'launch_github_default_repo_owner', (string) $defaults['owner']));
        $repo = trim($this->scalarInput($request, 'launch_github_default_repo_name', (string) $defaults['name']));

        if ($owner === '' || $repo === '') {
            return [
                'success' => false,
                'message' => 'GitHub launch test failed: default repository owner/name is missing.',
            ];
        }

        try {
            $payload = $gitHubDeployKeyService->testRepositoryAccess($token, $owner, $repo);
            $gitHubDeployKeyService->testDeployKeyAccess($token, $owner, $repo);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'GitHub launch test failed: '.$e->getMessage(),
            ];
        }

        $fullName = trim((string) ($payload['full_name'] ?? ($owner.'/'.$repo)));
        $hasAdminPermission = (bool) data_get($payload, 'permissions.admin', false);
        $adminSuffix = $hasAdminPermission ? ' (admin permission confirmed)' : '';

        return [
            'success' => true,
            'message' => "GitHub launch test passed for {$fullName}{$adminSuffix}.",
        ];
    }
}
