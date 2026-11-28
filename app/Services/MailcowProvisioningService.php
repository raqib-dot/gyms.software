<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Setting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MailcowProvisioningService
{
    private bool $attemptedAdminConfigSync = false;

    public function __construct(
        protected ServerConnector $serverConnector,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function ensureTenantDomain(Gym $gym, ?string $catchAllLocalPart = null): array
    {
        $domain = $this->normalizeDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === '') {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Gym has no custom domain to provision.',
            ];
        }

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'skipped' => true,
                'domain' => $domain,
                'message' => 'Mailcow provisioning is not configured.',
            ];
        }

        return $this->ensureDomainProvisioned(
            domain: $domain,
            description: 'Gyms Software tenant: '.(string) ($gym->name ?: $domain),
            displayName: (string) ($gym->name ?: 'Gym'),
            passwordIdentity: (string) ($gym->uuid ?? $gym->id ?? $domain),
            catchAllLocalPart: $catchAllLocalPart,
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function ensurePlatformDomain(?string $domain = null): array
    {
        $domain = $this->normalizeDomain($domain ?? (string) Setting::get(
            'mail.mailcow.inbound.platform_domain',
            'gyms.software'
        ));

        if ($domain === '') {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Platform inbound domain is not configured.',
            ];
        }

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'skipped' => true,
                'domain' => $domain,
                'message' => 'Mailcow provisioning is not configured.',
            ];
        }

        return $this->ensureDomainProvisioned(
            domain: $domain,
            description: 'Gyms Software platform inbound',
            displayName: 'Gyms Software',
            passwordIdentity: 'platform|'.$domain,
            mxHost: $this->platformMxHost(),
        );
    }

    public function autoProvisionTenantDomain(Gym $gym): void
    {
        if (! (bool) config('services.mailcow.provisioning.auto_provision_tenant_domains', false)) {
            return;
        }

        $domain = $this->normalizeDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === '') {
            return;
        }

        $this->provisionTenantDomain($gym);
    }

    /**
     * @return array<string,mixed>
     */
    public function provisionTenantDomain(Gym $gym, ?string $catchAllLocalPart = null): array
    {
        $domain = $this->normalizeDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === '') {
            $result = [
                'success' => false,
                'skipped' => true,
                'message' => 'Gym has no custom domain to provision.',
            ];
            $this->recordProvisioningResult($gym, $domain, $result);

            return $result;
        }

        // Mailcow only accepts API calls from whitelisted IPs, and only the
        // admin node's is listed, so a gym's own node asks the admin to do it.
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return $this->provisionTenantDomainThroughAdmin($gym, $domain, $catchAllLocalPart);
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $previousMailboxes = array_filter(
            array_map('strtolower', (array) data_get($settings, 'mailcow.provisioning.mailboxes', [])),
            static fn (string $mb) => filter_var($mb, FILTER_VALIDATE_EMAIL) !== false,
        );

        try {
            $result = $this->ensureTenantDomain($gym, $catchAllLocalPart);
            $newMailboxes = array_map('strtolower', $result['mailboxes'] ?? []);
            $staleMailboxes = array_values(array_diff($previousMailboxes, $newMailboxes));
            if ($staleMailboxes !== []) {
                $this->deleteStaleMailboxes($staleMailboxes);
            }
            data_set($settings, 'mailcow.provisioning', [
                'status' => ($result['success'] ?? false) ? 'provisioned' : 'skipped',
                'domain' => $domain,
                'mode' => $result['mode'] ?? ReachConversationAliasService::MODE_OFF,
                'reply_mailbox' => $result['reply_mailbox'] ?? null,
                'catch_all_alias' => $result['catch_all_alias'] ?? null,
                'mailboxes' => $result['mailboxes'] ?? [],
                'aliases' => $result['aliases'] ?? [],
                'dkim' => $result['dkim'] ?? null,
                'mx' => $result['mx'] ?? null,
                'dns_records' => $result['dns_records'] ?? [],
                'message' => $result['message'] ?? null,
                'updated_at' => now()->toIso8601String(),
            ]);
        } catch (\Throwable $exception) {
            data_set($settings, 'mailcow.provisioning', [
                'status' => 'failed',
                'domain' => $domain,
                'message' => $exception->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ]);
        }

        $gym->forceFill(['settings' => $settings])->saveQuietly();
        app(ReachConversationRouteRegistry::class)->forget();

        $freshGym = $gym->fresh();
        if ((string) data_get($settings, 'mailcow.provisioning.status') === 'provisioned' && $freshGym instanceof Gym) {
            $this->deleteManagedPlatformSender($freshGym);
            $freshGym = $freshGym->fresh();
        }

        return (array) data_get(($freshGym instanceof Gym ? $freshGym->settings : $settings), 'mailcow.provisioning', []);
    }

    /**
     * Save a provisioning record the admin node produced onto this node's copy
     * of the gym. The mailbox passwords derive from the admin's app key, so
     * the record is marked for the mailbox puller to leave to the admin.
     *
     * @param  array<string,mixed>  $provisioning
     */
    public function storeAdminProvisioning(Gym $gym, array $provisioning): void
    {
        $provisioning['managed_by'] = 'admin';

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'mailcow.provisioning', $provisioning);
        $gym->forceFill(['settings' => $settings])->saveQuietly();
        app(ReachConversationRouteRegistry::class)->forget();
    }

    /**
     * @return array<string,mixed>
     */
    private function provisionTenantDomainThroughAdmin(Gym $gym, string $domain, ?string $catchAllLocalPart): array
    {
        try {
            $response = $this->serverConnector->postToAdmin('/api/internal/mailcow/tenant-domain/provision', [
                'gym_uuid' => (string) $gym->uuid,
                'custom_domain' => $domain,
                'reply_local_part' => $catchAllLocalPart,
            ], 120);
        } catch (\Throwable $exception) {
            // Leave any existing record alone: the admin being unreachable
            // says nothing about the mailbox itself.
            return [
                'status' => 'failed',
                'domain' => $domain,
                'message' => 'Could not reach the admin node: '.$exception->getMessage(),
            ];
        }

        $provisioning = $response->json('provisioning');
        if (! is_array($provisioning) || $provisioning === []) {
            $message = trim((string) ($response->json('message') ?? ''));

            return [
                'status' => 'failed',
                'domain' => $domain,
                'message' => $message !== ''
                    ? $message
                    : 'The admin node returned HTTP '.$response->status().'.',
            ];
        }

        $this->storeAdminProvisioning($gym, $provisioning);

        return (array) data_get($gym->fresh()?->settings, 'mailcow.provisioning', $provisioning);
    }

    /**
     * @return array<string,mixed>
     */
    public function provisionPlatformDomain(?string $domain = null): array
    {
        $domain = $this->normalizeDomain($domain ?? (string) Setting::get(
            'mail.mailcow.inbound.platform_domain',
            'gyms.software'
        ));

        try {
            $result = $this->ensurePlatformDomain($domain);
            $settings = [
                'status' => ($result['success'] ?? false) ? 'provisioned' : 'skipped',
                'domain' => $domain !== '' ? $domain : null,
                'mode' => $result['mode'] ?? ReachConversationAliasService::MODE_OFF,
                'reply_mailbox' => $result['reply_mailbox'] ?? null,
                'catch_all_alias' => $result['catch_all_alias'] ?? null,
                'mailboxes' => $result['mailboxes'] ?? [],
                'aliases' => $result['aliases'] ?? [],
                'dkim' => $result['dkim'] ?? null,
                'mx' => $result['mx'] ?? null,
                'dns_records' => $result['dns_records'] ?? [],
                'message' => $result['message'] ?? null,
                'updated_at' => now()->toIso8601String(),
            ];
        } catch (\Throwable $exception) {
            $settings = [
                'status' => 'failed',
                'domain' => $domain !== '' ? $domain : null,
                'message' => $exception->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ];
        }

        Setting::set('mail.mailcow.inbound.platform_provisioning', $settings, 'json');
        app(ReachConversationRouteRegistry::class)->forget();

        return $settings;
    }

    /**
     * @return array<string,mixed>
     */
    public function provisionPlatformOutboundMailer(?string $domain = null): array
    {
        $domain = $this->normalizeDomain($domain ?? (string) Setting::get(
            'mail.mailcow.inbound.platform_domain',
            'gyms.software'
        ));

        try {
            $result = $this->ensurePlatformOutboundMailbox($domain);

            if ($result['success'] ?? false) {
                $this->applyPlatformOutboundMailSettings($result);
            }

            $smtp = (array) ($result['smtp'] ?? []);
            $from = (array) ($result['from'] ?? []);
            $settings = [
                'status' => ($result['success'] ?? false) ? 'provisioned' : 'skipped',
                'domain' => $domain !== '' ? $domain : null,
                'mailbox' => $result['mailbox'] ?? null,
                'smtp' => [
                    'host' => $smtp['host'] ?? null,
                    'port' => $smtp['port'] ?? null,
                    'username' => $smtp['username'] ?? null,
                    'scheme' => $smtp['scheme'] ?? null,
                    'timeout' => $smtp['timeout'] ?? null,
                    'local_domain' => $smtp['local_domain'] ?? null,
                ],
                'from' => [
                    'address' => $from['address'] ?? null,
                    'name' => $from['name'] ?? null,
                ],
                'message' => $result['message'] ?? null,
                'updated_at' => now()->toIso8601String(),
            ];
        } catch (\Throwable $exception) {
            $settings = [
                'status' => 'failed',
                'domain' => $domain !== '' ? $domain : null,
                'message' => $exception->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ];
        }

        Setting::set('mail.mailcow.outbound.platform_provisioning', $settings, 'json');

        return $settings;
    }

    /**
     * @return array<string,mixed>
     */
    public function provisionManagedPlatformSender(Gym $gym, string $emailPrefix): array
    {
        $domain = $this->normalizeDomain((string) Setting::get(
            'mail.mailcow.inbound.platform_domain',
            'gyms.software'
        ));
        $prefix = $this->normalizeLocalPart($emailPrefix);
        $localPart = $this->normalizeLocalPart($prefix.'gym');

        if ($domain === '' || $localPart === 'gym') {
            $result = [
                'status' => 'failed',
                'message' => 'Managed sender domain or prefix is invalid.',
                'updated_at' => now()->toIso8601String(),
            ];
            $this->recordManagedSenderResult($gym, $result);

            return $result;
        }

        try {
            $result = $this->ensureManagedPlatformSenderMailbox(
                gym: $gym,
                domain: $domain,
                localPart: $localPart,
            );
        } catch (\Throwable $exception) {
            $result = [
                'status' => 'failed',
                'domain' => $domain,
                'local_part' => $localPart,
                'address' => $localPart.'@'.$domain,
                'message' => $exception->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ];
        }

        $this->recordManagedSenderResult($gym, $result);

        return $result;
    }

    /**
     * @return array<string,mixed>
     */
    public function deleteManagedPlatformSender(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $mailbox = strtolower(trim((string) data_get($settings, 'mail.managed_sender.address', '')));

        if ($mailbox === '' || ! filter_var($mailbox, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => true,
                'skipped' => true,
                'message' => 'No managed platform sender mailbox is configured.',
            ];
        }

        if (! $this->isConfigured()) {
            data_set($settings, 'mail.managed_sender.cleanup', [
                'status' => 'failed',
                'message' => 'Mailcow provisioning is not configured.',
                'updated_at' => now()->toIso8601String(),
            ]);
            $gym->forceFill(['settings' => $settings])->saveQuietly();

            return [
                'success' => false,
                'mailbox' => $mailbox,
                'message' => 'Mailcow provisioning is not configured.',
            ];
        }

        try {
            $this->assertMailcowSuccess($this->client()->post('/api/v1/delete/mailbox', [
                'items' => [$mailbox],
            ]), 'delete managed platform mailbox');

            data_forget($settings, 'mail.managed_sender');
            $gym->forceFill(['settings' => $settings])->saveQuietly();

            return [
                'success' => true,
                'mailbox' => $mailbox,
            ];
        } catch (\Throwable $exception) {
            data_set($settings, 'mail.managed_sender.cleanup', [
                'status' => 'failed',
                'message' => $exception->getMessage(),
                'updated_at' => now()->toIso8601String(),
            ]);
            $gym->forceFill(['settings' => $settings])->saveQuietly();

            return [
                'success' => false,
                'mailbox' => $mailbox,
                'message' => $exception->getMessage(),
            ];
        }
    }

    public function isConfigured(): bool
    {
        return (bool) $this->configurationStatus()['configured'];
    }

    /**
     * @return array{configured:bool,enabled:bool,base_url_set:bool,api_key_set:bool,missing:array<int,string>,message:string}
     */
    public function configurationStatus(): array
    {
        $settings = $this->currentProvisioningSettings();
        $enabled = (bool) ($settings['enabled'] ?? false);
        $baseUrlSet = (string) ($settings['base_url'] ?? '') !== '';
        $apiKeySet = (string) ($settings['api_key'] ?? '') !== '';
        $missing = [];

        if (! $baseUrlSet) {
            $missing[] = 'Set Mailcow API base URL';
        }

        if (! $apiKeySet) {
            $missing[] = 'Add Mailcow API key';
        }

        return [
            'configured' => $missing === [],
            'enabled' => $enabled,
            'base_url_set' => $baseUrlSet,
            'api_key_set' => $apiKeySet,
            'missing' => $missing,
            'message' => $missing === []
                ? 'Mailcow API provisioning is configured.'
                : $this->mailcowConfigurationMessage($missing),
        ];
    }

    /**
     * The newest lines of the Mailcow server's Postfix log, in the order
     * Mailcow returns them (newest first).
     *
     * @return array<int,array{time:int,program:string,message:string}>
     */
    public function postfixLog(int $lines): array
    {
        $response = $this->client()->get('/api/v1/get/logs/postfix/'.max(1, $lines));
        $this->assertMailcowSuccess($response, 'read Postfix log');

        $rows = [];
        foreach ((array) $response->json() as $row) {
            if (! is_array($row) || ! is_string($row['message'] ?? null)) {
                continue;
            }

            $rows[] = [
                'time' => (int) ($row['time'] ?? 0),
                'program' => (string) ($row['program'] ?? ''),
                'message' => $row['message'],
            ];
        }

        return $rows;
    }

    /**
     * @param  string[]  $mailboxes  Full email addresses to delete (e.g. oldreply@domain.com)
     */
    private function deleteStaleMailboxes(array $mailboxes): void
    {
        if ($mailboxes === []) {
            return;
        }

        try {
            $this->assertMailcowSuccess($this->client()->post('/api/v1/delete/mailbox', [
                'items' => $mailboxes,
            ]), 'delete stale mailbox');
        } catch (\Throwable) {
            // Best-effort: old mailbox may already be gone; don't fail the provisioning.
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout((int) config('services.mailcow.provisioning.timeout', 20))
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'X-API-Key' => $this->apiKey(),
            ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function ensureDomainProvisioned(
        string $domain,
        string $description,
        string $displayName,
        string $passwordIdentity,
        ?string $mxHost = null,
        ?string $catchAllLocalPart = null,
    ): array {
        $replyLocalPart = $this->replyLocalPart();
        $catchAllTargetLocalPart = $this->normalizeLocalPart((string) $catchAllLocalPart);
        $catchAllTargetLocalPart = $catchAllTargetLocalPart !== '' ? $catchAllTargetLocalPart : $replyLocalPart;
        $localParts = $this->localParts($replyLocalPart);
        $localParts[] = $catchAllTargetLocalPart;
        $localParts = array_values(array_unique($localParts));
        $replyMailbox = $catchAllTargetLocalPart.'@'.$domain;
        $aliases = $this->aliases();
        $catchAllAlias = $this->catchAllEnabled()
            ? [
                'address' => '@'.$domain,
                'goto' => $replyMailbox,
            ]
            : null;

        $domainLimits = [
            'aliases' => max(10, count($aliases) + count($localParts) + ($catchAllAlias !== null ? 1 : 0)),
            'mailboxes' => max(10, count($localParts)),
            'defquota' => $this->mailboxQuotaMb(),
            'maxquota' => $this->mailboxQuotaMb(),
            'quota' => max($this->mailboxQuotaMb() * max(1, count($localParts)), $this->mailboxQuotaMb()),
        ];

        $this->assertMailcowSuccess($this->client()->post('/api/v1/add/domain', array_merge($domainLimits, [
            'domain' => $domain,
            'description' => $description,
            'active' => 1,
            'relay_all_recipients' => 0,
            'relay_unknown_only' => 0,
        ])), 'add domain');

        // Always sync domain limits — add/domain is a no-op for existing domains so quota
        // would not increase when new mailboxes are added after a reply address change.
        $this->assertMailcowSuccess($this->client()->post('/api/v1/edit/domain', [
            'items' => [$domain],
            'attr' => array_merge($domainLimits, ['description' => $description, 'active' => 1]),
        ]), 'edit domain');

        $mailboxes = [];
        foreach ($localParts as $localPart) {
            $password = $this->mailboxPassword($passwordIdentity, $localPart);
            $this->assertMailcowSuccess($this->client()->post('/api/v1/add/mailbox', [
                'local_part' => $localPart,
                'domain' => $domain,
                'name' => $this->mailboxDisplayName($displayName, $localPart),
                'quota' => $this->mailboxQuotaMb(),
                'password' => $password,
                'password2' => $password,
                'active' => 1,
                'force_pw_update' => 0,
                'tls_enforce_in' => 1,
                'tls_enforce_out' => 1,
            ]), 'add mailbox');

            $mailboxes[] = $localPart.'@'.$domain;
        }

        $createdAliases = [];
        foreach ($aliases as $aliasLocalPart => $targetLocalPart) {
            $aliasAddress = $this->normalizeLocalPart((string) $aliasLocalPart).'@'.$domain;
            $targetAddress = $this->normalizeLocalPart((string) $targetLocalPart).'@'.$domain;

            $this->assertMailcowSuccess($this->client()->post('/api/v1/add/alias', [
                'address' => $aliasAddress,
                'goto' => $targetAddress,
                'active' => 1,
            ]), 'add alias');

            $createdAliases[] = $aliasAddress;
        }

        if ($catchAllAlias !== null) {
            $this->assertMailcowSuccess($this->client()->post('/api/v1/add/alias', [
                'address' => $catchAllAlias['address'],
                'goto' => $catchAllAlias['goto'],
                'active' => 1,
            ]), 'add catch-all alias');
        }

        $dkim = $this->fetchDkim($domain);
        $mx = $this->mxRecord($domain, $mxHost);

        return [
            'success' => true,
            'domain' => $domain,
            'mode' => $catchAllAlias !== null
                ? ReachConversationAliasService::MODE_CATCH_ALL_DOMAIN
                : ReachConversationAliasService::MODE_OFF,
            'reply_mailbox' => $replyMailbox,
            'catch_all_alias' => $catchAllAlias,
            'mailboxes' => $mailboxes,
            'aliases' => $createdAliases,
            'dkim' => $dkim,
            'mx' => $mx,
            'dns_records' => app(MailcowInboundSettingsService::class)->buildExpectedDnsRecordsForDomain($domain, $mxHost, $dkim),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function ensurePlatformOutboundMailbox(string $domain): array
    {
        if ($domain === '') {
            return [
                'success' => false,
                'skipped' => true,
                'message' => 'Platform outbound domain is not configured.',
            ];
        }

        if (! $this->isConfigured()) {
            return [
                'success' => false,
                'skipped' => true,
                'domain' => $domain,
                'message' => 'Mailcow provisioning is not configured.',
            ];
        }

        $localPart = $this->platformOutboundLocalPart();
        $mailbox = $localPart.'@'.$domain;
        $password = $this->mailboxPassword('platform-outbound|'.$domain, $localPart);
        $smtpHost = $this->platformMxHost() ?: $this->provisioningMxHost();
        $domainLimits = $this->platformOutboundDomainLimits();

        $this->assertMailcowSuccess($this->client()->post('/api/v1/add/domain', [
            'domain' => $domain,
            'description' => 'Gyms Software platform outbound',
            'aliases' => $domainLimits['aliases'],
            'mailboxes' => $domainLimits['mailboxes'],
            'defquota' => $domainLimits['defquota'],
            'maxquota' => $domainLimits['maxquota'],
            'quota' => $domainLimits['quota'],
            'active' => 1,
            'relay_all_recipients' => 0,
            'relay_unknown_only' => 0,
        ]), 'add outbound domain');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/edit/domain', [
            'items' => [$domain],
            'attr' => [
                'active' => 1,
                'aliases' => $domainLimits['aliases'],
                'mailboxes' => $domainLimits['mailboxes'],
                'defquota' => $domainLimits['defquota'],
                'maxquota' => $domainLimits['maxquota'],
                'quota' => $domainLimits['quota'],
                'relay_all_recipients' => 0,
                'relay_unknown_only' => 0,
            ],
        ]), 'edit outbound domain capacity');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/add/mailbox', [
            'local_part' => $localPart,
            'domain' => $domain,
            'name' => $this->platformOutboundFromName(),
            'quota' => $this->mailboxQuotaMb(),
            'password' => $password,
            'password2' => $password,
            'active' => 1,
            'force_pw_update' => 0,
            'tls_enforce_in' => 1,
            'tls_enforce_out' => 1,
        ]), 'add outbound mailbox');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/edit/mailbox', [
            'items' => [$mailbox],
            'attr' => [
                'active' => 1,
                'force_pw_update' => 0,
                'name' => $this->platformOutboundFromName(),
                'password' => $password,
                'password2' => $password,
                'quota' => $this->mailboxQuotaMb(),
                'tls_enforce_in' => 1,
                'tls_enforce_out' => 1,
            ],
        ]), 'edit outbound mailbox');

        return [
            'success' => true,
            'domain' => $domain,
            'mailbox' => $mailbox,
            'smtp' => [
                'host' => $smtpHost,
                'port' => 587,
                'username' => $mailbox,
                'password' => $password,
                'scheme' => 'smtp',
                'timeout' => 60,
                'local_domain' => $domain,
            ],
            'from' => [
                'address' => $mailbox,
                'name' => $this->platformOutboundFromName(),
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function ensureManagedPlatformSenderMailbox(Gym $gym, string $domain, string $localPart): array
    {
        if (! $this->isConfigured()) {
            return [
                'status' => 'failed',
                'domain' => $domain,
                'local_part' => $localPart,
                'address' => $localPart.'@'.$domain,
                'message' => 'Mailcow provisioning is not configured.',
                'updated_at' => now()->toIso8601String(),
            ];
        }

        $mailbox = $localPart.'@'.$domain;
        $password = $this->mailboxPassword('gym-managed-sender|'.(string) ($gym->uuid ?? $gym->id), $localPart);
        $domainLimits = $this->managedPlatformDomainLimits();

        $this->assertMailcowSuccess($this->client()->post('/api/v1/add/domain', [
            'domain' => $domain,
            'description' => 'Gyms Software managed gym senders',
            'aliases' => $domainLimits['aliases'],
            'mailboxes' => $domainLimits['mailboxes'],
            'defquota' => $domainLimits['defquota'],
            'maxquota' => $domainLimits['maxquota'],
            'quota' => $domainLimits['quota'],
            'active' => 1,
            'relay_all_recipients' => 0,
            'relay_unknown_only' => 0,
        ]), 'add managed sender domain');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/edit/domain', [
            'items' => [$domain],
            'attr' => [
                'active' => 1,
                'aliases' => $domainLimits['aliases'],
                'mailboxes' => $domainLimits['mailboxes'],
                'defquota' => $domainLimits['defquota'],
                'maxquota' => $domainLimits['maxquota'],
                'quota' => $domainLimits['quota'],
                'relay_all_recipients' => 0,
                'relay_unknown_only' => 0,
            ],
        ]), 'edit managed sender domain capacity');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/add/mailbox', [
            'local_part' => $localPart,
            'domain' => $domain,
            'name' => (string) ($gym->name ?: $mailbox),
            'quota' => $this->mailboxQuotaMb(),
            'password' => $password,
            'password2' => $password,
            'active' => 1,
            'force_pw_update' => 0,
            'tls_enforce_in' => 1,
            'tls_enforce_out' => 1,
        ]), 'add managed sender mailbox');

        $this->assertMailcowSuccess($this->client()->post('/api/v1/edit/mailbox', [
            'items' => [$mailbox],
            'attr' => [
                'active' => 1,
                'force_pw_update' => 0,
                'name' => (string) ($gym->name ?: $mailbox),
                'password' => $password,
                'password2' => $password,
                'quota' => $this->mailboxQuotaMb(),
                'tls_enforce_in' => 1,
                'tls_enforce_out' => 1,
            ],
        ]), 'edit managed sender mailbox');

        return [
            'status' => 'provisioned',
            'domain' => $domain,
            'local_part' => $localPart,
            'address' => $mailbox,
            'smtp' => [
                'host' => $this->platformMxHost() ?: $this->provisioningMxHost(),
                'port' => 587,
                'username' => $mailbox,
                'scheme' => 'smtp',
                'local_domain' => $domain,
            ],
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string,mixed>  $result
     */
    private function applyPlatformOutboundMailSettings(array $result): void
    {
        $smtp = (array) ($result['smtp'] ?? []);
        $from = (array) ($result['from'] ?? []);

        $fromAddress = (string) ($from['address'] ?? '');
        $fromName = (string) ($from['name'] ?? $this->platformOutboundFromName());
        $host = (string) ($smtp['host'] ?? '');
        $port = max(1, (int) ($smtp['port'] ?? 587));
        $username = (string) ($smtp['username'] ?? '');
        $password = (string) ($smtp['password'] ?? '');
        $scheme = (string) ($smtp['scheme'] ?? 'smtp');
        $timeout = max(1, (int) ($smtp['timeout'] ?? 60));
        $localDomain = (string) ($smtp['local_domain'] ?? ($result['domain'] ?? ''));

        Setting::set('mail.platform_mailer', 'mailcow');
        Setting::set('mail_from_address', $fromAddress);
        Setting::set('mail_from_name', $fromName);
        Setting::set('mail.mailers.mailcow.host', $host);
        Setting::set('mail.mailers.mailcow.port', $port, 'integer');
        Setting::set('mail.mailers.mailcow.username', $username);
        Setting::set('mail.mailers.mailcow.password', $password, 'encrypted');
        Setting::set('mail.mailers.mailcow.scheme', $scheme !== '' ? $scheme : 'smtp');
        Setting::set('mail.mailers.mailcow.timeout', $timeout, 'integer');
        Setting::set('mail.mailers.mailcow.local_domain', $localDomain);

        config([
            'mail.from.address' => $fromAddress,
            'mail.from.name' => $fromName,
            'mail.mailers.cluster_relay.admin_mailer' => 'mailcow',
            'mail.mailers.mailcow.host' => $host,
            'mail.mailers.mailcow.port' => $port,
            'mail.mailers.mailcow.username' => $username,
            'mail.mailers.mailcow.password' => $password,
            'mail.mailers.mailcow.scheme' => $scheme !== '' ? $scheme : 'smtp',
            'mail.mailers.mailcow.timeout' => $timeout,
            'mail.mailers.mailcow.local_domain' => $localDomain,
        ]);
    }

    /**
     * @return array{aliases:int,mailboxes:int,defquota:int,maxquota:int,quota:int}
     */
    private function platformOutboundDomainLimits(): array
    {
        $mailboxQuotaMb = $this->mailboxQuotaMb();
        $mailboxes = 10;

        return [
            'aliases' => 10,
            'mailboxes' => $mailboxes,
            'defquota' => $mailboxQuotaMb,
            'maxquota' => $mailboxQuotaMb,
            'quota' => $mailboxQuotaMb * $mailboxes,
        ];
    }

    /**
     * @return array{aliases:int,mailboxes:int,defquota:int,maxquota:int,quota:int}
     */
    private function managedPlatformDomainLimits(): array
    {
        $mailboxQuotaMb = $this->mailboxQuotaMb();
        $mailboxes = max(100, Gym::withTrashed()->count() + 50);

        return [
            'aliases' => $mailboxes,
            'mailboxes' => $mailboxes,
            'defquota' => $mailboxQuotaMb,
            'maxquota' => $mailboxQuotaMb,
            'quota' => $mailboxQuotaMb * $mailboxes,
        ];
    }

    private function baseUrl(): string
    {
        return (string) ($this->currentProvisioningSettings()['base_url'] ?? '');
    }

    private function apiKey(): string
    {
        return (string) ($this->currentProvisioningSettings()['api_key'] ?? '');
    }

    private function provisioningEnabled(): bool
    {
        return (bool) ($this->currentProvisioningSettings()['enabled'] ?? false);
    }

    /**
     * @return array{enabled:bool,base_url:string,api_key:string}
     */
    private function currentProvisioningSettings(): array
    {
        $settings = $this->readProvisioningSettings();

        if ($this->shouldPullConfigFromAdmin($settings) && $this->syncConfigFromAdmin()) {
            $settings = $this->readProvisioningSettings();
        }

        return $settings;
    }

    /**
     * @return array{enabled:bool,base_url:string,api_key:string}
     */
    private function readProvisioningSettings(): array
    {
        return [
            'enabled' => filter_var(Setting::get(
                'services.mailcow.provisioning.enabled',
                config('services.mailcow.provisioning.enabled', false)
            ), FILTER_VALIDATE_BOOLEAN),
            'base_url' => rtrim(trim((string) Setting::get(
                'services.mailcow.provisioning.base_url',
                config('services.mailcow.provisioning.base_url', '')
            )), '/'),
            'api_key' => trim((string) Setting::get(
                'services.mailcow.provisioning.api_key',
                config('services.mailcow.provisioning.api_key', '')
            )),
        ];
    }

    /**
     * @param  array{enabled:bool,base_url:string,api_key:string}  $settings
     */
    private function shouldPullConfigFromAdmin(array $settings): bool
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return false;
        }

        if ($this->attemptedAdminConfigSync) {
            return false;
        }

        return trim((string) ($settings['base_url'] ?? '')) === ''
            || trim((string) ($settings['api_key'] ?? '')) === '';
    }

    private function syncConfigFromAdmin(): bool
    {
        $this->attemptedAdminConfigSync = true;

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/mailcow-provisioning');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Mailcow provisioning config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if (! $response->successful() || ! (bool) $response->json('success')) {
            Log::warning('Admin node returned non-success Mailcow provisioning config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return false;
        }

        $settingsPayload = $response->json('settings');
        if (! is_array($settingsPayload)) {
            Log::warning('Admin node Mailcow provisioning config response missing settings payload');

            return false;
        }

        $settingsUpdates = $this->normalizeProvisioningSettingsPayload($settingsPayload);

        try {
            $this->persistProvisioningSettings($settingsUpdates);
        } catch (\Throwable $e) {
            Log::warning('Failed to persist Mailcow provisioning config fetched from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeProvisioningSettingsPayload(array $payload): array
    {
        $value = fn (string $key, mixed $default = ''): mixed => array_key_exists($key, $payload)
            ? $payload[$key]
            : data_get($payload, $key, $default);

        $baseUrl = rtrim(trim(is_scalar($value('services.mailcow.provisioning.base_url'))
            ? (string) $value('services.mailcow.provisioning.base_url')
            : (string) config('services.mailcow.provisioning.base_url', '')), '/');

        $mxHost = strtolower(trim(is_scalar($value('services.mailcow.provisioning.mx_host'))
            ? (string) $value('services.mailcow.provisioning.mx_host')
            : (string) config('services.mailcow.provisioning.mx_host', ''), '.'));

        $localPartsInput = $value('services.mailcow.provisioning.local_parts', config('services.mailcow.provisioning.local_parts', ['reply']));
        $localParts = is_array($localPartsInput)
            ? $localPartsInput
            : preg_split('/[\s,]+/', (string) (is_scalar($localPartsInput) ? $localPartsInput : 'reply'), -1, PREG_SPLIT_NO_EMPTY);
        $localParts = array_values(array_unique(array_filter(array_map(
            fn (mixed $part): string => $this->normalizeLocalPart((string) $part),
            $localParts ?: []
        ))));
        if ($localParts === []) {
            $localParts = ['reply'];
        }

        $enabled = strtolower(trim(is_scalar($value('services.mailcow.provisioning.enabled', '0'))
            ? (string) $value('services.mailcow.provisioning.enabled', '0')
            : '0'));
        $catchAllEnabled = strtolower(trim(is_scalar($value('services.mailcow.provisioning.catch_all_enabled', '1'))
            ? (string) $value('services.mailcow.provisioning.catch_all_enabled', '1')
            : '1'));

        return [
            'services.mailcow.provisioning.enabled' => in_array($enabled, ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
            'services.mailcow.provisioning.base_url' => $baseUrl,
            'services.mailcow.provisioning.api_key' => trim(is_scalar($value('services.mailcow.provisioning.api_key')) ? (string) $value('services.mailcow.provisioning.api_key') : ''),
            'services.mailcow.provisioning.mx_host' => $mxHost,
            'services.mailcow.provisioning.server_ipv4' => trim(is_scalar($value('services.mailcow.provisioning.server_ipv4')) ? (string) $value('services.mailcow.provisioning.server_ipv4') : ''),
            'services.mailcow.provisioning.server_ipv6' => trim(is_scalar($value('services.mailcow.provisioning.server_ipv6')) ? (string) $value('services.mailcow.provisioning.server_ipv6') : ''),
            'services.mailcow.provisioning.smtp_tlsa_value' => preg_replace('/\s+/', ' ', strtolower(trim(is_scalar($value('services.mailcow.provisioning.smtp_tlsa_value')) ? (string) $value('services.mailcow.provisioning.smtp_tlsa_value') : ''))) ?? '',
            'services.mailcow.provisioning.reply_local_part' => $this->normalizeLocalPart(is_scalar($value('services.mailcow.provisioning.reply_local_part', 'reply')) ? (string) $value('services.mailcow.provisioning.reply_local_part', 'reply') : 'reply') ?: 'reply',
            'services.mailcow.provisioning.catch_all_enabled' => in_array($catchAllEnabled, ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
            'services.mailcow.provisioning.local_parts' => $localParts,
        ];
    }

    /**
     * @param  array<string, mixed>  $settingsUpdates
     */
    private function persistProvisioningSettings(array $settingsUpdates): void
    {
        Setting::set('services.mailcow.provisioning.enabled', ($settingsUpdates['services.mailcow.provisioning.enabled'] ?? '0') === '1', 'boolean');
        Setting::set('services.mailcow.provisioning.base_url', (string) ($settingsUpdates['services.mailcow.provisioning.base_url'] ?? ''));
        Setting::set('services.mailcow.provisioning.api_key', (string) ($settingsUpdates['services.mailcow.provisioning.api_key'] ?? ''), 'encrypted');
        Setting::set('services.mailcow.provisioning.mx_host', (string) ($settingsUpdates['services.mailcow.provisioning.mx_host'] ?? ''));
        Setting::set('services.mailcow.provisioning.server_ipv4', (string) ($settingsUpdates['services.mailcow.provisioning.server_ipv4'] ?? ''));
        Setting::set('services.mailcow.provisioning.server_ipv6', (string) ($settingsUpdates['services.mailcow.provisioning.server_ipv6'] ?? ''));
        Setting::set('services.mailcow.provisioning.smtp_tlsa_value', (string) ($settingsUpdates['services.mailcow.provisioning.smtp_tlsa_value'] ?? ''));
        Setting::set('services.mailcow.provisioning.reply_local_part', (string) ($settingsUpdates['services.mailcow.provisioning.reply_local_part'] ?? 'reply'));
        Setting::set('services.mailcow.provisioning.catch_all_enabled', ($settingsUpdates['services.mailcow.provisioning.catch_all_enabled'] ?? '1') === '1', 'boolean');
        Setting::set('services.mailcow.provisioning.local_parts', (array) ($settingsUpdates['services.mailcow.provisioning.local_parts'] ?? ['reply']), 'json');

        config($settingsUpdates);
    }

    /**
     * @return array<int,string>
     */
    private function localParts(string $replyLocalPart): array
    {
        $parts = Setting::get(
            'services.mailcow.provisioning.local_parts',
            config('services.mailcow.provisioning.local_parts', ['noreply', 'reply'])
        );
        $parts = is_array($parts)
            ? $parts
            : preg_split('/[\s,]+/', (string) $parts, -1, PREG_SPLIT_NO_EMPTY);
        $parts = $parts ?: [];
        $parts[] = $replyLocalPart;
        $normalized = [];

        foreach ($parts as $part) {
            $part = $this->normalizeLocalPart((string) $part);
            if ($part !== '') {
                $normalized[] = $part;
            }
        }

        return array_values(array_unique($normalized ?: ['noreply', 'reply']));
    }

    private function replyLocalPart(): string
    {
        $localPart = $this->normalizeLocalPart((string) Setting::get(
            'services.mailcow.provisioning.reply_local_part',
            config('services.mailcow.provisioning.reply_local_part', 'reply')
        ));

        return $localPart !== '' ? $localPart : 'reply';
    }

    private function platformOutboundLocalPart(): string
    {
        $localPart = $this->normalizeLocalPart((string) Setting::get(
            'services.mailcow.provisioning.platform_outbound_local_part',
            config('services.mailcow.provisioning.platform_outbound_local_part', 'noreply')
        ));

        return $localPart !== '' ? $localPart : 'noreply';
    }

    private function platformOutboundFromName(): string
    {
        $fromName = trim((string) Setting::get(
            'services.mailcow.provisioning.platform_outbound_from_name',
            config('services.mailcow.provisioning.platform_outbound_from_name', 'Gyms Software')
        ));

        return $fromName !== '' ? $fromName : 'Gyms Software';
    }

    private function catchAllEnabled(): bool
    {
        return filter_var(Setting::get(
            'services.mailcow.provisioning.catch_all_enabled',
            config('services.mailcow.provisioning.catch_all_enabled', true)
        ), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<string,string>
     */
    private function aliases(): array
    {
        $aliases = (array) config('services.mailcow.provisioning.aliases', ['support' => 'reply']);
        $normalized = [];

        foreach ($aliases as $alias => $target) {
            $alias = $this->normalizeLocalPart((string) $alias);
            $target = $this->normalizeLocalPart((string) $target);
            if ($alias !== '' && $target !== '') {
                $normalized[$alias] = $target;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int,string>  $missing
     */
    private function mailcowConfigurationMessage(array $missing): string
    {
        $actions = array_map(
            fn (string $item): string => match ($item) {
                'Enable Mailcow API provisioning' => 'enable Mailcow API provisioning',
                'Set Mailcow API base URL' => 'set the Mailcow API base URL',
                'Add Mailcow API key' => 'add a Mailcow API key',
                default => lcfirst($item),
            },
            $missing
        );

        if (count($actions) === 1) {
            $instruction = $actions[0];
        } else {
            $last = array_pop($actions);
            $instruction = implode(', ', $actions).' and '.$last;
        }

        return 'Mailcow API provisioning is not configured. '.ucfirst($instruction).'.';
    }

    private function mailboxQuotaMb(): int
    {
        return max(1, (int) config('services.mailcow.provisioning.mailbox_quota_mb', 1024));
    }

    /**
     * The IMAP/POP3 password of a provisioned reply mailbox, re-derived
     * exactly the way provisioning set it — so the mailbox puller can log
     * in without the password ever being stored.
     */
    public function replyMailboxPassword(string $identity, string $mailboxAddress): string
    {
        $localPart = strtolower(trim((string) strstr($mailboxAddress, '@', true)));

        return $this->mailboxPassword($identity, $localPart !== '' ? $localPart : 'reply');
    }

    /**
     * The SMTP login for sending as one of a gym's own Mailcow mailboxes: its
     * provisioned BYOD reply mailbox or its managed platform sender. Null when
     * $address is neither, so the caller keeps the platform sender.
     *
     * @return array{transport:string,host:string,port:int,username:string,password:string,scheme:string,timeout:int,local_domain:string}|null
     */
    public function gymSenderSmtp(Gym $gym, string $address): ?array
    {
        $address = strtolower(trim($address));
        $localPart = (string) strstr($address, '@', true);
        $domain = substr((string) strrchr($address, '@'), 1);
        $host = $this->platformMxHost();
        if ($localPart === '' || $domain === '' || $host === '') {
            return null;
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $password = null;

        if (
            (string) data_get($settings, 'mailcow.provisioning.status') === 'provisioned'
            && strtolower(trim((string) data_get($settings, 'mailcow.provisioning.reply_mailbox'))) === $address
        ) {
            // Same identity provisionTenantDomain() hands ensureTenantDomain().
            $identity = (string) ($gym->uuid ?? $gym->id ?? data_get($settings, 'mailcow.provisioning.domain'));
            $password = $this->mailboxPassword($identity, $localPart);
        } elseif (
            (string) data_get($settings, 'mail.managed_sender.status') === 'provisioned'
            && strtolower(trim((string) data_get($settings, 'mail.managed_sender.address'))) === $address
        ) {
            $password = $this->mailboxPassword('gym-managed-sender|'.(string) ($gym->uuid ?? $gym->id), $localPart);
        }

        if ($password === null) {
            return null;
        }

        return [
            'transport' => 'smtp',
            'host' => $host,
            'port' => 587,
            'username' => $address,
            'password' => $password,
            'scheme' => 'smtp',
            'timeout' => 30,
            'local_domain' => $domain,
        ];
    }

    private function mailboxPassword(string $identity, string $localPart): string
    {
        $configured = trim((string) config('services.mailcow.provisioning.mailbox_password', ''));
        if ($configured !== '') {
            return $configured;
        }

        return hash('sha256', implode('|', [
            (string) config('app.key', 'gym-software'),
            $identity !== '' ? $identity : (string) Str::uuid(),
            $localPart,
        ]));
    }

    private function mailboxDisplayName(string $displayName, string $localPart): string
    {
        return trim($displayName !== '' ? $displayName : 'Gym').' '.Str::headline($localPart);
    }

    /**
     * @return array{type:string,name:string,value:string,priority:int}|null
     */
    private function mxRecord(string $domain, ?string $mxHost = null): ?array
    {
        $mxHost = strtolower(trim((string) ($mxHost ?? $this->provisioningMxHost()), '.'));
        if ($mxHost === '') {
            return null;
        }

        return [
            'type' => 'MX',
            'name' => $domain,
            'value' => $mxHost,
            'priority' => 10,
        ];
    }

    /**
     * @return array<string,string>|null
     */
    private function fetchDkim(string $domain): ?array
    {
        $response = $this->client()->get('/api/v1/get/dkim/'.$domain);
        if (! $response->successful()) {
            return null;
        }

        $value = trim((string) (
            data_get($response->json(), 'dkim_txt')
            ?? data_get($response->json(), 'txt')
            ?? data_get($response->json(), 'record')
            ?? ''
        ));

        return $value !== ''
            ? ['type' => 'TXT', 'name' => 'dkim._domainkey.'.$domain, 'value' => $value]
            : null;
    }

    private function assertMailcowSuccess(Response $response, string $action): void
    {
        if (! $response->successful()) {
            $message = "Mailcow {$action} request failed with HTTP ".$response->status().'.';

            if (in_array($response->status(), [401, 403], true)) {
                $message .= ' Mailcow refused API authorization. Confirm the key is a read-write Mailcow REST API key and this Laravel/admin server public IP is listed in the Mailcow API whitelist.';
            }

            $mailcowMessage = $this->mailcowResponseMessage($response);
            if ($mailcowMessage !== '') {
                $message .= ' Mailcow response: '.$mailcowMessage;
            }

            throw new \RuntimeException($message);
        }

        $body = $response->json();
        $type = strtolower((string) data_get($body, '0.type', data_get($body, 'type', 'success')));
        if (in_array($type, ['danger', 'error'], true)) {
            $message = $this->mailcowResponseMessage($response);
            $message = $message !== '' ? $message : 'Unknown Mailcow API error.';
            $normalizedMessage = strtolower($message);
            if (str_contains($normalizedMessage, 'exist') || str_contains($normalizedMessage, 'is_alias_or_mailbox')) {
                return;
            }

            throw new \RuntimeException("Mailcow {$action} failed: ".$message);
        }
    }

    private function mailcowResponseMessage(Response $response): string
    {
        $body = $response->json();
        $message = data_get($body, '0.msg', data_get($body, 'msg'));

        if (is_array($message)) {
            $message = implode(' ', array_map(
                static fn (mixed $part): string => is_scalar($part) ? (string) $part : (json_encode($part, JSON_UNESCAPED_SLASHES) ?: ''),
                $message
            ));
        }

        if (is_scalar($message) && trim((string) $message) !== '') {
            return Str::limit(trim((string) $message), 240);
        }

        return Str::limit(trim(strip_tags($response->body())), 240);
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = explode('/', $domain, 2)[0];

        return trim($domain, ". \t\n\r\0\x0B");
    }

    private function platformMxHost(): string
    {
        return app(MailcowInboundSettingsService::class)->resolveMxHost();
    }

    private function provisioningMxHost(): string
    {
        return app(MailcowInboundSettingsService::class)->resolveMxHost();
    }

    private function normalizeLocalPart(string $localPart): string
    {
        return trim(Str::slug(strtolower($localPart), ''), '.');
    }

    /**
     * @param  array<string,mixed>  $result
     */
    private function recordManagedSenderResult(Gym $gym, array $result): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'mail.managed_sender', $result);
        $gym->forceFill(['settings' => $settings])->saveQuietly();
    }

    /**
     * @param  array<string,mixed>  $result
     */
    private function recordProvisioningResult(Gym $gym, string $domain, array $result): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'mailcow.provisioning', [
            'status' => ($result['success'] ?? false) ? 'provisioned' : (($result['skipped'] ?? false) ? 'skipped' : 'failed'),
            'domain' => $domain !== '' ? $domain : null,
            'message' => $result['message'] ?? null,
            'updated_at' => now()->toIso8601String(),
        ]);
        $gym->forceFill(['settings' => $settings])->saveQuietly();
        app(ReachConversationRouteRegistry::class)->forget();
    }
}
