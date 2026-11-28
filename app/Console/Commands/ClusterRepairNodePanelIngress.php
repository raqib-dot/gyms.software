<?php

namespace App\Console\Commands;

use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\NodeBootstrapSshService;
use App\Services\NodePanelIngressService;
use App\Services\NodeTlsCoverageService;
use App\Services\ServerNodeLaunchConfigService;
use Illuminate\Console\Command;

class ClusterRepairNodePanelIngress extends Command
{
    protected $signature = 'cluster:repair-nodepanel-ingress
        {--dry-run : Preview actions without writing changes}
        {--verify-ssh : Verify :443 listener and host bindings on each node over SSH}
        {--limit=0 : Max records to process (0 = no limit)}';

    protected $description = 'Repair NodePanel ingress hostnames and SSL for existing client nodes.';

    public function handle(
        CloudflareSaasService $cloudflare,
        NodePanelIngressService $ingress,
        ServerNodeLaunchConfigService $configService,
        NodeBootstrapSshService $ssh,
        NodeTlsCoverageService $tlsCoverage
    ): int {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('This command must run on the admin node.');
            return self::FAILURE;
        }

        if (!$cloudflare->isEnabled()) {
            $this->error('Cloudflare SaaS is not enabled/configured.');
            return self::FAILURE;
        }

        $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));
        if ($baseDomain === '') {
            $this->error('Cloudflare base domain is empty.');
            return self::FAILURE;
        }

        $nodePanelBaseUrl = $configService->nodePanelBaseUrl();
        $nodePanelToken = $configService->nodePanelApiToken();
        if ($nodePanelBaseUrl === '' || $nodePanelToken === '') {
            $this->error('NodePanel base URL/API token is missing.');
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $verifySsh = (bool) $this->option('verify-ssh');
        $limit = max(0, (int) $this->option('limit'));

        $this->info('NodePanel ingress repair started.');
        $this->line('Base domain: ' . $baseDomain);
        $this->line('Dry run: ' . ($dryRun ? 'yes' : 'no'));
        $this->line('SSH verify: ' . ($verifySsh ? 'yes' : 'no'));

        $stats = [
            'processed' => 0,
            'repaired' => 0,
            'failed' => 0,
            'skipped' => 0,
        ];

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->orderBy('id')
            ->get(['id', 'name', 'url', 'uuid']);

        foreach ($nodes as $node) {
            if ($limit > 0 && $stats['processed'] >= $limit) {
                break;
            }
            $stats['processed']++;

            $host = $this->extractHost((string) $node->url);
            $subdomain = $this->extractSubdomainForBaseDomain($host, $baseDomain);
            if ($subdomain === null || str_starts_with($subdomain, 'origin-')) {
                $stats['skipped']++;
                $this->warn("NODE {$node->id} {$node->name}: skipped (invalid host/subdomain).");
                continue;
            }

            /** @var ServerNodeLaunch|null $launch */
            $launch = ServerNodeLaunch::query()
                ->where('server_node_id', $node->id)
                ->latest('id')
                ->first([
                    'id',
                    'uuid',
                    'nodepanel_site_id',
                    'vultr_instance_ip',
                ]);

            if (!$launch) {
                $stats['failed']++;
                $this->error("NODE {$node->id} {$node->name}: no launch record found.");
                continue;
            }

            $siteId = trim((string) ($launch->nodepanel_site_id ?? ''));
            $originIp = trim((string) ($launch->vultr_instance_ip ?? ''));
            if ($siteId === '') {
                $stats['skipped']++;
                $this->warn("NODE {$node->id} {$node->name}: skipped (no NodePanel site id; likely a legacy RunCloud node).");
                continue;
            }
            if (!filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $stats['failed']++;
                $this->error("NODE {$node->id} {$node->name}: launch has invalid IPv4 origin.");
                continue;
            }

            $nodeHostname = strtolower(trim($cloudflare->hostnameForSubdomain($subdomain), '.'));
            $originHostname = strtolower(trim($cloudflare->hostnameForSubdomain('origin-' . $subdomain), '.'));
            $wildcardHostname = '*.' . $baseDomain;

            if ($dryRun) {
                $this->line(
                    "NODE {$node->id} {$node->name}: would ensure DNS(node/origin), NodePanel domains ({$nodeHostname}, {$originHostname}, {$wildcardHostname}), and LE certs."
                );
                $stats['repaired']++;
                continue;
            }

            $nodeDns = $cloudflare->upsertPublicDnsARecord($nodeHostname, $originIp, false);
            if (!(bool) ($nodeDns['success'] ?? false)) {
                $stats['failed']++;
                $message = (string) ($nodeDns['message'] ?? 'Cloudflare node DNS update failed.');
                $this->error("NODE {$node->id} {$node->name}: {$message}");
                continue;
            }

            $originDns = $cloudflare->upsertPublicDnsARecord($originHostname, $originIp, true);
            if (!(bool) ($originDns['success'] ?? false)) {
                $stats['failed']++;
                $message = (string) ($originDns['message'] ?? 'Cloudflare managed origin DNS update failed.');
                $this->error("NODE {$node->id} {$node->name}: {$message}");
                continue;
            }

            try {
                $result = $ingress->ensureIngress(
                    baseUrl: $nodePanelBaseUrl,
                    apiToken: $nodePanelToken,
                    siteId: $siteId,
                    nodeHostname: $nodeHostname,
                    originHostname: $originHostname,
                    wildcardHostname: $wildcardHostname,
                    idempotencyKeyPrefix: 'gsl-' . $launch->uuid . '-repair-' . now()->format('YmdHis'),
                    diagnostic: function (string $message, string $level, array $context) use ($node): void {
                        if ($level === 'warning') {
                            $this->warn("NODE {$node->id} {$node->name}: {$message}");
                        } else {
                            $this->line("NODE {$node->id} {$node->name}: {$message}");
                        }
                    },
                    tlsCoverageProbe: fn (array $hosts): array => $tlsCoverage->uncoveredHosts(
                        hosts: $hosts,
                        sshHost: $originIp,
                        sshUsername: $configService->bootstrapSshUsername(),
                        sshPrivateKey: $configService->bootstrapSshPrivateKey(),
                    ),
                );
            } catch (\Throwable $e) {
                $stats['failed']++;
                $this->error("NODE {$node->id} {$node->name}: " . mb_substr($e->getMessage(), 0, 260));
                continue;
            }

            if ($verifySsh) {
                try {
                    $verifyHosts = [$nodeHostname, $originHostname];
                    if ($result['wildcard_attached']) {
                        $verifyHosts[] = 'ingress-probe-' . $subdomain . '.' . $baseDomain;
                    }

                    $verifyLines = $this->buildHostBindingCheckLines($verifyHosts);

                    $ssh->runScript(
                        host: $originIp,
                        username: $configService->bootstrapSshUsername(),
                        privateKey: $configService->bootstrapSshPrivateKey(),
                        script: implode("\n", $verifyLines),
                        timeoutSeconds: 1200,
                    );
                } catch (\Throwable $e) {
                    $stats['failed']++;
                    $this->error("NODE {$node->id} {$node->name}: SSH verification failed - " . mb_substr($e->getMessage(), 0, 260));
                    continue;
                }
            }

            $stats['repaired']++;
            $this->info("NODE {$node->id} {$node->name}: repaired.");
        }

        $this->newLine();
        $this->info('NodePanel ingress repair summary');
        $this->line(sprintf(
            'processed=%d repaired=%d skipped=%d failed=%d',
            $stats['processed'],
            $stats['repaired'],
            $stats['skipped'],
            $stats['failed']
        ));

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Probes /up over https per host: port 80 only 301s, so an http probe
     * proves nothing, and the app answers 404 on any host that is neither the
     * admin host nor an active tenant — every node hostname included.
     *
     * @param array<int, string> $hosts
     * @return array<int, string>
     */
    private function buildHostBindingCheckLines(array $hosts): array
    {
        $lines = [
            'set -euo pipefail',
            'for ATTEMPT in $(seq 1 60); do',
            '  if ss -lnt 2>/dev/null | grep -q ":443"; then',
            '    break',
            '  fi',
            '  sleep 10',
            'done',
            'if ! ss -lnt 2>/dev/null | grep -q ":443"; then',
            '  echo "Port 443 is not listening on node." >&2',
            '  exit 1',
            'fi',
        ];

        foreach ($hosts as $host) {
            $normalized = strtolower(trim($host, '. '));
            if ($normalized === '') {
                continue;
            }

            // -k on purpose: SAN coverage is asserted by the TLS coverage probe,
            // and the wildcard tenant host is never in a SAN.
            $lines = array_merge($lines, [
                'STATUS="$(curl -sSk -o /dev/null -w "%{http_code}" '
                    . escapeshellarg('https://' . $normalized . '/up')
                    . ' --resolve ' . escapeshellarg($normalized . ':443:127.0.0.1') . ' || true)"',
                'if [ "$STATUS" != "200" ]; then',
                '  echo ' . escapeshellarg('Ingress host ' . $normalized . ' does not reach the web app over https (status=')
                    . '"${STATUS})." >&2',
                '  exit 1',
                'fi',
            ]);
        }

        return $lines;
    }

    private function extractHost(string $value): ?string
    {
        $candidate = trim($value);
        if ($candidate === '') {
            return null;
        }

        $parsedHost = parse_url($candidate, PHP_URL_HOST);
        if (is_string($parsedHost) && trim($parsedHost) !== '') {
            return strtolower(trim($parsedHost, '.'));
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        $host = parse_url('http://' . $candidate, PHP_URL_HOST);
        if (is_string($host) && trim($host) !== '') {
            return strtolower(trim($host, '.'));
        }

        return null;
    }

    private function extractSubdomainForBaseDomain(?string $host, string $baseDomain): ?string
    {
        if (!is_string($host) || trim($host) === '') {
            return null;
        }

        $normalizedHost = strtolower(trim($host, '.'));
        $normalizedBase = strtolower(trim($baseDomain, '.'));
        $suffix = '.' . $normalizedBase;

        if (!str_ends_with($normalizedHost, $suffix)) {
            return null;
        }

        $subdomain = trim(substr($normalizedHost, 0, -strlen($suffix)), '.');
        return $subdomain !== '' ? $subdomain : null;
    }
}
