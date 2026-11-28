<?php

namespace App\Services;

use App\Models\Setting;

class MailcowInboundSettingsService
{
    public const PROVIDER_MAILCOW = 'mailcow';

    public const LEGACY_DEFAULT_MX_HOST = 'ms01.gym.software';

    public function __construct(
        private readonly ?DnsRecordInspector $dnsRecordInspector = null,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function adminRuntimeSettings(): array
    {
        $platformDomain = strtolower(trim((string) Setting::get('mail.mailcow.inbound.platform_domain', 'gyms.software')));
        $mxHost = $this->resolveMxHost();
        $platformProvisioning = $this->platformProvisioning($platformDomain, $mxHost);
        $expectedRecords = $this->buildExpectedDnsRecordsForDomain(
            $platformDomain,
            $mxHost,
            is_array($platformProvisioning['dkim'] ?? null) ? $platformProvisioning['dkim'] : null
        );

        return [
            'provider' => $this->activeProvider(),
            'provider_choices' => [self::PROVIDER_MAILCOW],
            'platform_domain' => $platformDomain,
            'mx_host' => $mxHost,
            'storage_path' => trim((string) Setting::get('mail.mailcow.inbound.storage_path', 'mailcow-inbound')),
            'webhook_secret_set' => $this->webhookSecret() !== '',
            'platform_provisioning' => $platformProvisioning,
            'dns_status' => $platformDomain !== '' && $expectedRecords !== []
                ? $this->dnsRecordInspector()->inspect($platformDomain, $expectedRecords)
                : null,
        ];
    }

    /**
     * @param  array<string,mixed>  $input
     */
    public function saveAdminRuntimeSettings(array $input): void
    {
        Setting::set('mail.inbound_provider', self::PROVIDER_MAILCOW);
        Setting::set('mail.mailcow.inbound.platform_domain', strtolower(trim((string) ($input['platform_domain'] ?? ''))));
        Setting::set('mail.mailcow.inbound.mx_host', strtolower(trim((string) ($input['mx_host'] ?? ''))));
        Setting::set('mail.mailcow.inbound.storage_path', trim((string) ($input['storage_path'] ?? 'mailcow-inbound')) ?: 'mailcow-inbound');

        $secret = trim((string) ($input['webhook_secret'] ?? ''));
        if ($secret !== '') {
            Setting::set('mail.mailcow.inbound.webhook_secret', $secret, 'encrypted');
        }

        app(ReachConversationRouteRegistry::class)->forget();
    }

    public function activeProvider(): string
    {
        return self::PROVIDER_MAILCOW;
    }

    public function mailcowActive(): bool
    {
        return $this->activeProvider() === self::PROVIDER_MAILCOW;
    }

    public function adminRuntimeReady(): bool
    {
        return $this->mailcowActive()
            && trim((string) Setting::get('mail.mailcow.inbound.platform_domain', 'gyms.software')) !== ''
            && $this->resolveMxHost() !== ''
            && $this->webhookSecret() !== '';
    }

    public function webhookSecret(): string
    {
        return trim((string) Setting::get('mail.mailcow.inbound.webhook_secret', ''));
    }

    /**
     * The MX host used for expected DNS records. An explicitly customized
     * setting wins; a blank value or the legacy ms01.gyms.software default
     * (persisted by older installs) follows the Mailcow API base URL host.
     */
    public function resolveMxHost(): string
    {
        $stored = strtolower(trim((string) Setting::get(
            'mail.mailcow.inbound.mx_host',
            Setting::get('services.mailcow.provisioning.mx_host', config('services.mailcow.provisioning.mx_host', ''))
        ), '.'));

        if ($stored !== '' && $stored !== self::LEGACY_DEFAULT_MX_HOST) {
            return $stored;
        }

        $apiHost = $this->mxHostFromApiBaseUrl();

        return $apiHost !== '' ? $apiHost : $stored;
    }

    private function mxHostFromApiBaseUrl(): string
    {
        $baseUrl = trim((string) Setting::get(
            'services.mailcow.provisioning.base_url',
            config('services.mailcow.provisioning.base_url', '')
        ));

        if ($baseUrl === '') {
            return '';
        }

        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            $host = parse_url('https://'.ltrim($baseUrl, '/'), PHP_URL_HOST);
        }

        return is_string($host) ? strtolower(trim($host, '.')) : '';
    }

    /**
     * @return array<int,array{type:string,name:string,value:string,priority:int}>
     */
    public function buildInboundMxRecordsForDomain(string $domain, ?string $mxHost = null): array
    {
        $domain = strtolower(trim($domain, '.'));
        $mxHost = strtolower(trim((string) ($mxHost ?? $this->resolveMxHost()), '.'));

        if ($domain === '' || $mxHost === '') {
            return [];
        }

        return [[
            'type' => 'MX',
            'name' => $domain,
            'value' => $mxHost,
            'priority' => 10,
        ]];
    }

    /**
     * @param  array<string,mixed>|null  $dkim
     * @return array<int,array<string,mixed>>
     */
    public function buildExpectedDnsRecordsForDomain(
        string $domain,
        ?string $mxHost = null,
        ?array $dkim = null,
        ?string $serverIpv4 = null,
        ?string $serverIpv6 = null
    ): array {
        $domain = strtolower(trim($domain, '.'));
        $mxHost = strtolower(trim((string) ($mxHost ?? $this->resolveMxHost()), '.'));
        $serverIpv4 = trim((string) ($serverIpv4 ?? Setting::get(
            'services.mailcow.provisioning.server_ipv4',
            config('services.mailcow.provisioning.server_ipv4', '')
        )));
        $serverIpv6 = trim((string) ($serverIpv6 ?? Setting::get(
            'services.mailcow.provisioning.server_ipv6',
            config('services.mailcow.provisioning.server_ipv6', '')
        )));

        if ($domain === '' || $mxHost === '') {
            return [];
        }

        // Only the records platform email actually depends on: the exact MX
        // for inbound replies, plus SPF/DKIM/DMARC for outbound
        // deliverability. The SPF and DMARC values are suggestions — any
        // published record of that kind satisfies the check ('match'), since
        // domain owners legitimately extend them (extra includes, rua, ...).
        $records = [
            [
                'type' => 'MX',
                'name' => $domain,
                'value' => $mxHost,
                'priority' => 10,
            ],
            [
                'type' => 'TXT',
                'name' => $domain,
                'value' => $this->buildSpfValue($serverIpv4, $serverIpv6),
                'match' => 'v=spf1',
            ],
            [
                'type' => 'TXT',
                'name' => '_dmarc.'.$domain,
                'value' => 'v=DMARC1; p=reject; rua=mailto:mailauth-reports@'.$domain,
                'match' => 'v=dmarc1',
            ],
        ];

        if (is_array($dkim) && trim((string) ($dkim['value'] ?? '')) !== '') {
            $records[] = [
                'type' => 'TXT',
                'name' => trim((string) ($dkim['name'] ?? 'dkim._domainkey.'.$domain), '.'),
                'value' => trim((string) $dkim['value']),
            ];
        }

        return $records;
    }

    private function buildSpfValue(string $serverIpv4, string $serverIpv6): string
    {
        $mechanisms = [];

        if (filter_var($serverIpv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $mechanisms[] = 'ip4:'.$serverIpv4;
        }

        if (filter_var($serverIpv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $mechanisms[] = 'ip6:'.$serverIpv6;
        }

        if ($mechanisms === []) {
            $mechanisms = ['mx', 'a'];
        }

        return 'v=spf1 '.implode(' ', $mechanisms).' -all';
    }

    /**
     * @return array<string,mixed>
     */
    private function platformProvisioning(string $platformDomain, string $mxHost): array
    {
        $platformDomain = strtolower(trim($platformDomain, '.'));
        $mxHost = strtolower(trim($mxHost, '.'));
        $stored = Setting::get('mail.mailcow.inbound.platform_provisioning', []);
        $stored = is_array($stored) ? $stored : [];

        $domain = strtolower(trim((string) data_get($stored, 'domain', $platformDomain), '.'));
        if ($domain === '') {
            $domain = $platformDomain;
        }

        $replyMailbox = trim((string) data_get($stored, 'reply_mailbox', $domain !== '' ? 'reply@'.$domain : ''));
        $catchAllAddress = trim((string) data_get($stored, 'catch_all_alias.address', $domain !== '' ? '@'.$domain : ''));
        $catchAllGoto = trim((string) data_get($stored, 'catch_all_alias.goto', $replyMailbox));

        $mx = data_get($stored, 'mx');
        if (! is_array($mx) && $domain !== '' && $mxHost !== '') {
            $mx = [
                'type' => 'MX',
                'name' => $domain,
                'value' => $mxHost,
                'priority' => 10,
            ];
        }

        return [
            'status' => trim((string) data_get($stored, 'status', 'not_provisioned')) ?: 'not_provisioned',
            'domain' => $domain,
            'reply_mailbox' => $replyMailbox,
            'catch_all_alias' => [
                'address' => $catchAllAddress,
                'goto' => $catchAllGoto,
            ],
            'mx' => $mx,
            'dkim' => is_array(data_get($stored, 'dkim')) ? data_get($stored, 'dkim') : null,
            'dns_records' => is_array(data_get($stored, 'dns_records')) ? data_get($stored, 'dns_records') : [],
            'updated_at' => data_get($stored, 'updated_at'),
            'message' => data_get($stored, 'message'),
        ];
    }

    private function dnsRecordInspector(): DnsRecordInspector
    {
        if ($this->dnsRecordInspector instanceof DnsRecordInspector) {
            return $this->dnsRecordInspector;
        }

        return app(DnsRecordInspector::class);
    }
}
