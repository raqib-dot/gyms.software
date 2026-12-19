<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\CustomDomainHostnames;
use App\Services\TenantMigrationService;
use App\Services\TenantProvisioningService;
use Illuminate\Console\Command;

class ClusterRepairCloudflareOrigins extends Command
{
    protected $signature = 'cluster:repair-cloudflare-origins
        {--include-gyms : Also reconcile gym subdomain hostnames}
        {--gym= : Reconcile one gym only, by id or subdomain (implies --include-gyms and skips the node pass)}
        {--nodes : With --gym, run the node pass as well}
        {--recreate : Force delete/recreate custom hostname records}
        {--ensure-node-direct-dns : Ensure each node hostname has a DNS-only A record to its launch IPv4}
        {--node-custom-hostnames : Use Cloudflare custom hostnames for node hostnames (legacy mode)}
        {--dry-run : Preview actions without writing changes}
        {--limit=0 : Max records to process (0 = no limit)}';

    protected $description = 'Repair Cloudflare custom hostname origin mappings and missing managed origin DNS records.';

    public function handle(CloudflareSaasService $cloudflare, TenantProvisioningService $provisioning): int
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            $this->error('This command must run on the admin node.');
            return self::FAILURE;
        }

        if (!$cloudflare->isEnabled()) {
            $this->error('Cloudflare SaaS is not enabled/configured.');
            return self::FAILURE;
        }

        $gymOption = trim((string) ($this->option('gym') ?? ''));
        $onlyGym = null;
        if ($gymOption !== '') {
            $onlyGym = $this->findGym($gymOption);
            if ($onlyGym === null) {
                $this->error("No gym has the id or subdomain '{$gymOption}'.");
                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $includeGyms = (bool) $this->option('include-gyms') || $onlyGym !== null;
        $includeNodes = $onlyGym === null || (bool) $this->option('nodes');
        $recreate = (bool) $this->option('recreate');
        $legacyNodeCustomHostnames = (bool) $this->option('node-custom-hostnames');
        $ensureNodeDirectDns = !$legacyNodeCustomHostnames;
        if ((bool) $this->option('ensure-node-direct-dns')) {
            $ensureNodeDirectDns = true;
        }
        $limit = max(0, (int) $this->option('limit'));
        $baseDomain = strtolower(trim($cloudflare->baseDomain(), '.'));

        if ($baseDomain === '') {
            $this->error('Cloudflare base domain is empty.');
            return self::FAILURE;
        }

        $this->info('Cloudflare origin repair started.');
        $this->line('Base domain: ' . $baseDomain);
        $this->line('Dry run: ' . ($dryRun ? 'yes' : 'no'));
        $this->line('Recreate: ' . ($recreate ? 'yes' : 'no'));
        $this->line('Ensure node direct DNS: ' . ($ensureNodeDirectDns ? 'yes' : 'no'));
        if ($onlyGym !== null) {
            $this->line("Gym: {$onlyGym->id} {$onlyGym->subdomain}");
            $this->line('Nodes: ' . ($includeNodes ? 'yes' : 'skipped (add --nodes to run them too)'));
        }
        if ($legacyNodeCustomHostnames && !$ensureNodeDirectDns) {
            $this->warn('Legacy mode enabled: node hostnames will be managed via Cloudflare custom hostnames.');
        }

        $emptyStats = [
            'processed' => 0,
            'updated' => 0,
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];
        $nodeStats = $emptyStats;
        $gymStats = $emptyStats;

        if ($includeNodes) {
            $nodeStats = $this->repairNodeHostnames($cloudflare, $baseDomain, $dryRun, $limit, $recreate, $ensureNodeDirectDns);
        }

        if ($includeGyms) {
            $this->newLine();
            $gymStats = $this->repairGymHostnames($cloudflare, $provisioning, $dryRun, $limit, $recreate, $onlyGym?->id);
        }

        $this->newLine();
        $this->info('Repair summary');
        if ($includeNodes) {
            $this->line(sprintf(
                'Nodes -> processed=%d updated=%d created=%d skipped=%d failed=%d',
                $nodeStats['processed'],
                $nodeStats['updated'],
                $nodeStats['created'],
                $nodeStats['skipped'],
                $nodeStats['failed'],
            ));
        }
        if ($includeGyms) {
            $this->line(sprintf(
                'Gyms  -> processed=%d updated=%d created=%d skipped=%d failed=%d',
                $gymStats['processed'],
                $gymStats['updated'],
                $gymStats['created'],
                $gymStats['skipped'],
                $gymStats['failed'],
            ));
        }

        $failed = (int) $nodeStats['failed'] + (int) $gymStats['failed'];
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{processed:int,updated:int,created:int,skipped:int,failed:int}
     */
    private function repairNodeHostnames(
        CloudflareSaasService $cloudflare,
        string $baseDomain,
        bool $dryRun,
        int $limit,
        bool $recreate,
        bool $ensureNodeDirectDns
    ): array {
        $stats = [
            'processed' => 0,
            'updated' => 0,
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $nodes = ServerNode::query()
            ->where('is_admin_node', false)
            ->orderBy('id')
            ->get(['id', 'uuid', 'name', 'url']);

        foreach ($nodes as $node) {
            if ($limit > 0 && $stats['processed'] >= $limit) {
                break;
            }
            $stats['processed']++;

            $host = $this->extractHost((string) $node->url);
            $subdomain = $this->extractSubdomainForBaseDomain($host, $baseDomain);

            if ($subdomain === null || str_starts_with($subdomain, 'origin-')) {
                $stats['skipped']++;
                $this->warn("NODE {$node->id} {$node->name}: skipped (host not in base domain or invalid subdomain).");
                continue;
            }

            /** @var ServerNodeLaunch|null $launch */
            $launch = ServerNodeLaunch::query()
                ->where('server_node_id', $node->id)
                ->latest('id')
                ->first(['id', 'cloudflare_hostname_id', 'vultr_instance_ip']);

            if (!$launch) {
                $stats['failed']++;
                $this->error("NODE {$node->id} {$node->name}: no launch record found.");
                continue;
            }

            $originIp = trim((string) $launch->vultr_instance_ip);
            if (!filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $stats['failed']++;
                $this->error("NODE {$node->id} {$node->name}: launch has invalid IPv4 origin.");
                continue;
            }

            $hostnameId = trim((string) $launch->cloudflare_hostname_id);
            $label = "NODE {$node->id} {$node->name}";

            if ($ensureNodeDirectDns) {
                $nodeHost = "{$subdomain}.{$baseDomain}";
                if ($dryRun) {
                    $this->line("{$label}: would upsert direct DNS-only A '{$nodeHost}' -> {$originIp}.");
                } else {
                    $directDns = $cloudflare->upsertPublicDnsARecord($nodeHost, $originIp, false);
                    if (!(bool) ($directDns['success'] ?? false)) {
                        $stats['failed']++;
                        $message = (string) ($directDns['message'] ?? 'Cloudflare direct DNS upsert failed.');
                        $this->error("{$label}: direct DNS upsert failed - {$message}");
                        continue;
                    }

                    $this->info("{$label}: ensured direct DNS-only A routing.");
                }

                // Node hostnames are first-party DNS and do not require Custom Hostnames.
                // Removing stale node custom hostname records avoids Cloudflare pending/verification traps.
                if ($hostnameId !== '') {
                    if ($dryRun) {
                        $this->line("{$label}: would delete stale node custom hostname id {$hostnameId} and keep direct DNS routing only.");
                    } else {
                        $delete = $cloudflare->deleteCustomHostname($hostnameId);
                        if (!(bool) ($delete['success'] ?? false)) {
                            $deleteMessage = (string) ($delete['message'] ?? 'Cloudflare delete failed.');
                            if (!$this->isHostnameNotFoundError($deleteMessage)) {
                                $stats['failed']++;
                                $this->error("{$label}: stale node hostname delete failed - {$deleteMessage}");
                                continue;
                            }
                        }

                        $launch->cloudflare_hostname_id = null;
                        $launch->save();
                        $this->info("{$label}: removed stale node custom hostname; direct DNS routing retained.");
                    }
                } elseif ($dryRun) {
                    $this->line("{$label}: would delete any stale node custom hostname by subdomain '{$subdomain}'.");
                } else {
                    $deleteBySubdomain = $cloudflare->deleteCustomHostnameBySubdomain($subdomain);
                    if (!(bool) ($deleteBySubdomain['success'] ?? false)) {
                        $stats['failed']++;
                        $message = (string) ($deleteBySubdomain['message'] ?? 'Cloudflare stale node hostname cleanup failed.');
                        $this->error("{$label}: stale node hostname cleanup by subdomain failed - {$message}");
                        continue;
                    }
                }

                // In direct DNS mode, skip node custom hostname update/create completely.
                $stats['skipped']++;
                continue;
            }

            if ($dryRun) {
                $verb = $recreate ? ($hostnameId !== '' ? 'delete+create' : 'create') : ($hostnameId !== '' ? 'update' : 'create');
                $this->line("{$label}: would {$verb} custom hostname '{$subdomain}.{$baseDomain}' with origin IP {$originIp}.");
                if ($recreate || $hostnameId === '') {
                    $stats['created']++;
                } elseif ($hostnameId !== '') {
                    $stats['updated']++;
                } else {
                    $stats['created']++;
                }
                continue;
            }

            if ($recreate) {
                if ($hostnameId !== '') {
                    $delete = $cloudflare->deleteCustomHostname($hostnameId);
                    if (!(bool) ($delete['success'] ?? false)) {
                        $deleteMessage = (string) ($delete['message'] ?? 'Cloudflare delete failed.');
                        if (!$this->isHostnameNotFoundError($deleteMessage)) {
                            $stats['failed']++;
                            $this->error("{$label}: delete failed - {$deleteMessage}");
                            continue;
                        }
                    }

                    $launch->cloudflare_hostname_id = null;
                    $launch->save();
                }

                $create = $cloudflare->createCustomHostname($subdomain, $originIp);
                if (!(bool) ($create['success'] ?? false)) {
                    $stats['failed']++;
                    $message = (string) ($create['message'] ?? 'Cloudflare creation failed.');
                    $this->error("{$label}: recreate failed - {$message}");
                    continue;
                }

                $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
                if ($newHostnameId !== '') {
                    $launch->cloudflare_hostname_id = $newHostnameId;
                    $launch->save();
                }

                $stats['created']++;
                $this->info("{$label}: recreated custom hostname.");
                continue;
            }

            if ($hostnameId !== '') {
                $update = $cloudflare->updateCustomHostname($hostnameId, $subdomain, $originIp);
                if ((bool) ($update['success'] ?? false)) {
                    $stats['updated']++;
                    $this->info("{$label}: updated custom hostname origin.");
                    continue;
                }

                $updateMessage = (string) ($update['message'] ?? 'Cloudflare update failed.');
                $notFound = $this->isHostnameNotFoundError($updateMessage);
                if (!$notFound) {
                    $stats['failed']++;
                    $this->error("{$label}: update failed - {$updateMessage}");
                    continue;
                }

                $launch->cloudflare_hostname_id = null;
                $launch->save();
                $hostnameId = '';
            }

            $create = $cloudflare->createCustomHostname($subdomain, $originIp);
            if (!(bool) ($create['success'] ?? false)) {
                $stats['failed']++;
                $message = (string) ($create['message'] ?? 'Cloudflare creation failed.');
                $this->error("{$label}: create failed - {$message}");
                continue;
            }

            $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
            if ($newHostnameId !== '') {
                $launch->cloudflare_hostname_id = $newHostnameId;
                $launch->save();
            }
            $stats['created']++;
            $this->info("{$label}: created/reconciled custom hostname.");
        }

        return $stats;
    }

    /**
     * @return array{processed:int,updated:int,created:int,skipped:int,failed:int}
     */
    private function repairGymHostnames(
        CloudflareSaasService $cloudflare,
        TenantProvisioningService $provisioning,
        bool $dryRun,
        int $limit,
        bool $recreate,
        ?int $gymId = null
    ): array {
        $stats = [
            'processed' => 0,
            'updated' => 0,
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        // A gym the admin node serves is put on Cloudflare's Default origin
        // server, the zone's fallback origin (a null origin here), as in
        // TenantMigrationService and TenantProvisioningService. The admin
        // node's URL host is the platform site behind Cloudflare, not an origin.

        // One named gym is looked at even with a blank subdomain, so the
        // loop below says why it was skipped instead of finding nothing.
        $gyms = Gym::query()
            ->with(['serverNode:id,url,is_admin_node'])
            ->when(
                $gymId !== null,
                fn ($query) => $query->whereKey($gymId),
                fn ($query) => $query->whereNotNull('subdomain')->where('subdomain', '!=', ''),
            )
            ->orderBy('id')
            ->get();

        $hostnames = new CustomDomainHostnames($cloudflare);

        foreach ($gyms as $gym) {
            if ($limit > 0 && $stats['processed'] >= $limit) {
                break;
            }
            $stats['processed']++;

            $subdomain = strtolower(trim((string) $gym->subdomain, '.'));
            if ($subdomain === '' || str_starts_with($subdomain, 'origin-')) {
                $stats['skipped']++;
                $this->warn("GYM {$gym->id}: skipped (invalid subdomain).");
                continue;
            }

            $adminHosted = TenantMigrationService::gymHostedOnAdminNode($gym);
            $origin = $adminHosted ? null : $this->resolveGymOriginHost($gym);
            if (!$adminHosted && $origin === null) {
                $stats['failed']++;
                $this->error("GYM {$gym->id}: unable to resolve origin host.");
                continue;
            }

            $hostnameId = trim((string) ($gym->cloudflare_hostname_id ?? ''));
            $label = "GYM {$gym->id} {$subdomain}";

            if ($dryRun) {
                $verb = $recreate ? ($hostnameId !== '' ? 'delete+create' : 'create') : ($hostnameId !== '' ? 'update' : 'create');
                if ($origin === null) {
                    $shown = "the Default origin server (the zone's fallback origin)";
                } else {
                    // The real pass hands $origin to CloudflareSaasService, which
                    // swaps a client node's DNS-only host for its proxied
                    // origin-<node> twin. Name both so the preview matches.
                    $sentAs = $cloudflare->customOriginServerFor($subdomain, $origin);
                    $shown = 'origin ' . ($sentAs !== null && strcasecmp($sentAs, $origin) !== 0
                        ? "'{$origin}' (sent as '{$sentAs}')"
                        : "'{$origin}'");
                }
                // The real pass syncs the name's DNS record and the gym's own
                // domain with the hostname, so the preview names them too.
                $customDomain = trim((string) ($gym->custom_domain ?? ''));
                $extras = ', plus its DNS record';
                if ($customDomain !== '') {
                    $extras .= " and custom domain {$customDomain} ("
                        . (trim((string) ($gym->custom_domain_hostname_id ?? '')) !== '' ? 'update' : 'create') . ')';
                    $twin = $hostnames->twinOf($customDomain);
                    $extras .= $twin !== null ? " with {$twin}" : '';
                }
                $this->line("{$label}: would {$verb} hostname using {$shown}{$extras}.");
                if ($recreate || $hostnameId === '') {
                    $stats['created']++;
                } elseif ($hostnameId !== '') {
                    $stats['updated']++;
                } else {
                    $stats['created']++;
                }
                continue;
            }

            // --recreate starts the platform hostname over; the sync below
            // makes it again. The gym's own domain is updated in place, never
            // deleted: a new custom hostname for it would have to pass
            // Cloudflare's validation again, and the domain would be down
            // until it did.
            if ($recreate && $hostnameId !== '') {
                $delete = $cloudflare->deleteCustomHostname($hostnameId);
                if (!(bool) ($delete['success'] ?? false)) {
                    $deleteMessage = (string) ($delete['message'] ?? 'Cloudflare delete failed.');
                    if (!$this->isHostnameNotFoundError($deleteMessage)) {
                        $stats['failed']++;
                        $this->error("{$label}: delete failed - {$deleteMessage}");
                        continue;
                    }
                }

                $gym->forceFill(['cloudflare_hostname_id' => null])->save();
            }

            // The sync a move or onboarding runs: the platform hostname, that
            // name's DNS record and the gym's own domain, all to the gym's
            // origin. Before 2026-10-17 this pass did the hostname alone and
            // left flexfitnessgym.uk on its old origin.
            $sync = $provisioning->syncCloudflareRouting($gym);
            if (!(bool) ($sync['success'] ?? false)) {
                $stats['failed']++;
                $this->error("{$label}: " . (string) ($sync['message'] ?? 'Cloudflare routing sync failed.'));
                continue;
            }

            $gym->refresh();
            $kept = !$recreate && $hostnameId !== ''
                && $hostnameId === trim((string) ($gym->cloudflare_hostname_id ?? ''));
            $customDomain = trim((string) ($gym->custom_domain ?? ''));
            $done = $kept ? 'updated custom hostname origin' : ($recreate ? 'recreated custom hostname' : 'created custom hostname');
            $synced = $customDomain !== '' ? "DNS record and custom domain {$customDomain} synced" : 'DNS record synced';
            $stats[$kept ? 'updated' : 'created']++;
            $this->info("{$label}: {$done}; {$synced}.");

            if (isset($sync['warning'])) {
                $this->warn("{$label}: {$sync['warning']}");
            } elseif ($customDomain !== '' && ($twin = $hostnames->twinOf($customDomain)) !== null) {
                $this->info("{$label}: {$twin} covered too.");
            }
        }

        return $stats;
    }

    /**
     * A gym by id or subdomain. A number is tried as an id first, so a gym
     * whose subdomain is all digits is still found by its subdomain.
     */
    private function findGym(string $value): ?Gym
    {
        if (ctype_digit($value)) {
            $gym = Gym::query()->find((int) $value);
            if ($gym instanceof Gym) {
                return $gym;
            }
        }

        return Gym::query()->where('subdomain', strtolower(trim($value, '.')))->first();
    }

    private function resolveGymOriginHost(Gym $gym): ?string
    {
        if (!$gym->serverNode instanceof ServerNode) {
            return null;
        }

        return $this->extractHost((string) ($gym->serverNode->url ?? ''));
    }

    private function extractHost(string $value): ?string
    {
        $candidate = trim($value);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            if (is_string($host) && trim($host) !== '') {
                return strtolower(trim($host, '.'));
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        $parsed = parse_url('http://' . $candidate, PHP_URL_HOST);
        if (is_string($parsed) && trim($parsed) !== '') {
            return strtolower(trim($parsed, '.'));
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

    private function isHostnameNotFoundError(string $message): bool
    {
        $lower = mb_strtolower(trim($message));
        return str_contains($lower, 'not found') || str_contains($lower, 'invalid hostname id');
    }
}
