<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\User;
use App\Support\Billing\EmailPackageAllowance;
use App\Support\Billing\PlatformCurrency;
use App\Support\PlatformSubdomains;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * TenantProvisioningService
 *
 * Handles the provisioning of new tenants on the appropriate server node.
 *
 * Flow:
 * 1. Find the best server node (by region, load, or admin preference).
 * 2. If the target is a remote client node, replicate the gym + owner user
 *    to the client node's database via the internal API.
 * 3. If the target is the admin node (local), no replication needed.
 */
class TenantProvisioningService
{
    public function __construct(
        private ServerConnector $connector,
        private CloudflareSaasService $cloudflare,
    ) {}

    /**
     * Provision a gym tenant on its assigned server node.
     *
     * Replicates the gym and its owner user to the target client node's
     * database via the internal API. If the gym is hosted locally (admin
     * node), no remote call is needed.
     *
     * @param  Gym  $gym  The gym record (already created in the admin DB).
     * @param  ServerNode|null  $targetNode  Target server node. Null = admin local.
     * @return array{success: bool, message?: string}
     */
    public function provision(Gym $gym, ?ServerNode $targetNode = null): array
    {
        // Admin-local hosting must always be represented as null.
        // Treat any explicit admin-node record as local to avoid remote replication paths.
        if ($targetNode && (bool) $targetNode->is_admin_node) {
            $targetNode = null;
        }

        // Auto-select a node if none specified.
        if ($targetNode === null && ! config('cluster.admin_hosts_tenants')) {
            $targetNode = ServerNode::findBestForTenant($gym->country ?? null);
            if (! $targetNode) {
                return ['success' => false, 'message' => 'No available server nodes to host this tenant.'];
            }
        }

        $currentNodeId = $gym->server_node_id;
        $targetNodeId = $targetNode?->id;
        $userCount = User::query()->where('gym_id', $gym->id)->count();

        // Guardrails: provisioning is for NEW tenants.
        // It only replicates gym + owner, and does NOT migrate the tenant dataset.
        if ($currentNodeId !== $targetNodeId) {
            // Provisioning is NOT a migration.
            // - When moving between client nodes, always require the migration flow.
            // - When moving admin(local) -> client node, only allow if the gym has no existing users/data.

            // Gym is currently marked as hosted on a server node.
            if ($currentNodeId !== null) {
                // Recovery exception: if the gym is *marked* as remote-hosted but the admin DB still has
                // multiple users for it, it's very likely we previously reassigned hosting without
                // migrating data. Allow switching back to admin(local) so a proper migration can run.
                if ($targetNodeId === null && $userCount > 1) {
                    // allowed
                } else {
                    return [
                        'success' => false,
                        'message' => 'This gym is already hosted on a server node. Use "Migrate Tenant Data" to transfer the full dataset between servers.',
                    ];
                }
            }

            // Gym is currently hosted on admin (local). If it already has users beyond the owner,
            // treat it as an existing tenant and require a full migration.
            if ($currentNodeId === null && $targetNodeId !== null && $userCount > 1) {
                return [
                    'success' => false,
                    'message' => "This gym already has {$userCount} users on the admin node. Use \"Migrate Tenant Data\" to transfer members and tenant data to another server.",
                ];
            }
        }

        // If no remote node, the gym lives on the admin node — nothing to replicate.
        if ($targetNode === null) {
            if ($gym->server_node_id !== null || $gym->pending_server_node_id !== null) {
                $gym->update([
                    'server_node_id' => null,
                    'pending_server_node_id' => null,
                ]);
            }

            $dnsResult = $this->syncGymCloudflareRouting($gym, null);
            if (! ($dnsResult['success'] ?? false)) {
                return $dnsResult;
            }

            return $this->withRoutingWarning(['success' => true, 'message' => 'Gym hosted on admin node (local).'], $dnsResult);
        }

        // Replicate gym + owner to the remote client node first, then mark the assignment.
        $replication = $this->replicateToNode($gym, $targetNode);
        if (! $replication['success']) {
            return $replication;
        }

        if ($gym->server_node_id !== $targetNode->id || $gym->pending_server_node_id !== null) {
            $gym->update([
                'server_node_id' => $targetNode->id,
                'pending_server_node_id' => null,
            ]);
        }

        $dnsResult = $this->syncGymCloudflareRouting($gym, $targetNode);
        if (! ($dnsResult['success'] ?? false)) {
            return $dnsResult;
        }

        return $this->withRoutingWarning($replication, $dnsResult);
    }

    /**
     * Point the gym's hostnames at the admin node without touching its hosting
     * assignment. A new gym chooses its subdomain during onboarding while it
     * is still served by the admin node, and the regional handoff queued at
     * signup (pending_server_node_id) must survive that — provision() would
     * clear it.
     *
     * @return array{success: bool, message?: string}
     */
    public function syncAdminHostedRouting(Gym $gym): array
    {
        if ($gym->server_node_id !== null) {
            return $this->provision($gym, $gym->serverNode);
        }

        $dnsResult = $this->syncGymCloudflareRouting($gym, null);
        if (! ($dnsResult['success'] ?? false)) {
            return $dnsResult;
        }

        return $this->withRoutingWarning(['success' => true, 'message' => 'Gym hosted on admin node (local).'], $dnsResult);
    }

    /**
     * Bring one gym's Cloudflare routing in line with where it is hosted now:
     * its platform hostname, that name's DNS record and its own domain. These
     * are the same three steps a move or onboarding runs. Nothing is sent to
     * the node and the hosting assignment is left as it is.
     * cluster:repair-cloudflare-origins uses this.
     *
     * @return array{success: bool, message?: string, warning?: string}
     */
    public function syncCloudflareRouting(Gym $gym): array
    {
        $node = null;
        if ($gym->server_node_id !== null) {
            $node = $gym->relationLoaded('serverNode') ? $gym->serverNode : $gym->serverNode()->first();
            if (! $node instanceof ServerNode) {
                return [
                    'success' => false,
                    'message' => "Cloudflare routing update failed: the gym's server node #{$gym->server_node_id} no longer exists.",
                ];
            }
        }

        return $this->syncGymCloudflareRouting($gym, $node);
    }

    /**
     * Push gym metadata/settings to an already-hosting client node.
     *
     * This keeps child-node gym settings in sync after edits made on the admin node.
     *
     * $clearedGymFields names the gym fields the admin's edit emptied. The
     * node only empties its own copy of a contact or trial field when it is
     * named here, because the rest of the payload is the admin's whole gym
     * row, where a blank does not say the admin meant to clear it.
     *
     * @param  array<int, string>  $clearedGymFields
     * @return array{success: bool, message?: string}
     */
    public function syncGymToNode(Gym $gym, ServerNode $targetNode, bool $forceBiometricClear = false, array $clearedGymFields = []): array
    {
        if ($targetNode->is_admin_node) {
            return ['success' => true, 'message' => 'Target node is admin/local.'];
        }

        // Admin-side gym edits should not overwrite tenant-managed integration/kiosk settings.
        $syncResult = $this->pushGymPayloadToNode($gym, $targetNode, null, false, $forceBiometricClear, $clearedGymFields);
        if (! ($syncResult['success'] ?? false)) {
            return $syncResult;
        }

        $dnsResult = $this->syncGymCloudflareRouting($gym, $targetNode);
        if (! ($dnsResult['success'] ?? false)) {
            return $dnsResult;
        }

        return $this->withRoutingWarning($syncResult, $dnsResult);
    }

    /**
     * Remove Cloudflare routing for a deleted gym.
     *
     * @return array{success: bool, message?: string, skipped?: bool}
     */
    public function deleteGymCloudflareRouting(Gym $gym): array
    {
        if (! $this->cloudflare->isEnabled()) {
            return ['success' => true, 'skipped' => true];
        }

        $results = [
            $this->deletePlatformSubdomainHostname($gym),
            $this->deleteCustomDomainHostname($gym),
            $this->deleteCustomDomainTwin($gym),
        ];

        $messages = array_values(array_filter(array_map(
            static fn (array $result): string => (string) ($result['message'] ?? ''),
            array_filter($results, static fn (array $result): bool => ! ($result['success'] ?? false))
        )));

        if ($messages !== []) {
            return [
                'success' => false,
                'message' => implode(' ', $messages),
            ];
        }

        return ['success' => true];
    }

    /**
     * Replicate a gym and its owner user to a remote client node.
     */
    private function replicateToNode(Gym $gym, ServerNode $targetNode): array
    {
        $owner = $gym->users()->where('role', 'gym_owner')->first();

        return $this->pushGymPayloadToNode($gym, $targetNode, $owner, true);
    }

    /**
     * @param  array<int, string>  $clearedGymFields
     * @return array{success: bool, message?: string}
     */
    private function pushGymPayloadToNode(
        Gym $gym,
        ServerNode $targetNode,
        ?User $owner,
        bool $includeTenantManagedSettings,
        bool $forceBiometricClear = false,
        array $clearedGymFields = []
    ): array {
        $payload = [
            'gym' => $this->serializeGymForNode($gym, $includeTenantManagedSettings, $forceBiometricClear),
        ];

        // Kept outside the gym row: a node that predates this key would try to
        // store it as a gym column.
        $clearedGymFields = array_values(array_unique(array_filter($clearedGymFields, 'is_string')));
        if ($clearedGymFields !== []) {
            $payload['cleared_gym_fields'] = $clearedGymFields;
        }

        if ($owner) {
            $payload['owner'] = [
                'uuid' => $owner->uuid,
                'name' => $owner->name,
                'first_name' => $owner->first_name,
                'last_name' => $owner->last_name,
                'email' => $owner->email,
                'password_hash' => $owner->getAttributes()['password'],
                'role' => $owner->role,
                'phone' => $owner->phone,
                'is_active' => $owner->is_active,
                'email_verified_at' => $owner->email_verified_at?->toIso8601String(),
                'approved_at' => $owner->approved_at?->toIso8601String(),
                'approved_by' => $owner->approved_by,
            ];
        }

        try {
            $response = $this->connector->postToNode($targetNode, '/api/internal/tenants/provision', $payload);

            if ($response->successful() && $response->json('success')) {
                return ['success' => true, 'message' => 'Gym replicated to '.$targetNode->name.'.'];
            }

            return [
                'success' => false,
                'message' => 'Remote provisioning failed: '.($response->json('message') ?? 'unknown'),
            ];
        } catch (\Throwable $e) {
            Log::error('TenantProvisioning: failed to replicate gym to node', [
                'gym_uuid' => $gym->uuid,
                'node' => $targetNode->name,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Could not connect to server node: '.mb_substr($e->getMessage(), 0, 300),
            ];
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeGymForNode(Gym $gym, bool $includeTenantManagedSettings, bool $forceBiometricClear = false): array
    {
        $networkPackageId = $gym->gymNetwork?->gym_package_id;
        $resolvedNetworkPackageId = is_numeric($networkPackageId) ? (int) $networkPackageId : null;
        $resolvedGymPackageId = is_numeric($gym->gym_package_id) ? (int) $gym->gym_package_id : null;
        $effectivePackageId = $resolvedNetworkPackageId ?? $resolvedGymPackageId;

        $payload = [
            'uuid' => $gym->uuid,
            'name' => $gym->name,
            'slug' => $gym->slug,
            'subdomain' => $gym->subdomain,
            'mailcast_workspace_id' => $gym->mailcast_workspace_id,
            'mailcast_workspace_slug' => $gym->mailcast_workspace_slug,
            'mailcast_workspace_api_token' => $gym->mailcastWorkspaceApiToken(),
            'cloudflare_hostname_id' => $gym->cloudflare_hostname_id,
            'custom_domain' => $gym->custom_domain,
            'custom_domain_hostname_id' => $gym->custom_domain_hostname_id,
            'tenant_database' => $gym->tenant_database,
            'description' => $gym->description,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'locale' => $gym->locale,
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toIso8601String(),
            'subscription_ends_at' => $gym->subscription_ends_at?->toIso8601String(),
            'gym_package_id' => $gym->gym_package_id,
            'is_active' => (bool) $gym->is_active,
        ];

        $packageSnapshots = $this->packageSnapshotsForNode($gym, $resolvedGymPackageId, $resolvedNetworkPackageId);
        if ($packageSnapshots !== []) {
            $payload['package_snapshots'] = $packageSnapshots;
        }

        $packageAssignmentSettings = [
            'package_assignment' => [
                'gym_package_id' => $resolvedGymPackageId,
                'gym_network_package_id' => $resolvedNetworkPackageId,
                'effective_package_id' => $effectivePackageId,
            ],
        ];

        // Email-package assignments are stored only here on the admin node, but
        // the gym's own node enforces its email limit, so the allowance travels
        // with the gym (see EmailPackageAllowance).
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            $emailPackage = EmailPackageAllowance::snapshotForGym($gym);
            if ($emailPackage !== null) {
                $packageAssignmentSettings[EmailPackageAllowance::SETTINGS_KEY] = $emailPackage;
            }
        }

        if ($includeTenantManagedSettings) {
            $settings = is_array($gym->settings) ? $gym->settings : [];
            $payload['settings'] = array_replace_recursive($settings, $packageAssignmentSettings);
            $payload['kiosk_settings'] = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : null;
            $payload['notification_settings'] = is_array($gym->notification_settings) ? $gym->notification_settings : null;

            return $payload;
        }

        // Child-node settings pages own integrations/kiosk/notifications. Sync only
        // admin-owned feature flags to avoid overwriting tenant-managed settings.
        $featureSettings = [];
        $reachEnabled = data_get($gym->settings, 'features.reach_enabled');
        if ($reachEnabled !== null) {
            data_set($featureSettings, 'features.reach_enabled', (bool) $reachEnabled);
        }

        $memberImportEnabled = data_get($gym->settings, 'features.member_import_enabled');
        if ($memberImportEnabled !== null) {
            data_set($featureSettings, 'features.member_import_enabled', (bool) $memberImportEnabled);
        }

        // Skipping billing is an admin decision the gym's own node has to know
        // about, so nothing there starts a subscription while it is on. Ending
        // a skip matters as much as starting one, so the key is always sent.
        $billingSkipped = data_get($gym->settings, 'billing.skipped');
        data_set($featureSettings, 'billing.skipped', is_array($billingSkipped) ? $billingSkipped : []);

        // Mailcow provisioning only runs here on the admin node, so the gym's
        // node learns its reply mailbox from this record.
        $mailcowProvisioning = data_get($gym->settings, 'mailcow.provisioning');
        if (is_array($mailcowProvisioning) && $mailcowProvisioning !== []) {
            data_set($featureSettings, 'mailcow.provisioning', array_merge($mailcowProvisioning, ['managed_by' => 'admin']));
        }

        if ($forceBiometricClear) {
            // Explicitly clear biometric settings on child nodes (used when a tunnel is deleted).
            data_set($featureSettings, 'biometric', []);
        } else {
            $biometricTunnel = data_get($gym->settings, 'biometric.tunnel');
            if (is_array($biometricTunnel) && $biometricTunnel !== []) {
                data_set($featureSettings, 'biometric.tunnel', $biometricTunnel);
            }

            if ((bool) data_get($biometricTunnel, 'auto_managed', false)) {
                $biometricUrl = trim((string) data_get($gym->settings, 'biometric.url', ''));
                if ($biometricUrl !== '') {
                    data_set($featureSettings, 'biometric.url', $biometricUrl);
                }

                $biometricApiKey = trim((string) data_get($gym->settings, 'biometric.api_key', ''));
                if ($biometricApiKey !== '') {
                    data_set($featureSettings, 'biometric.api_key', $biometricApiKey);
                }
            }
        }

        $payload['settings'] = array_replace_recursive($featureSettings, $packageAssignmentSettings);

        return $payload;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function packageSnapshotsForNode(Gym $gym, ?int $gymPackageId, ?int $networkPackageId): array
    {
        $snapshots = [];

        $this->addPackageSnapshot($snapshots, 'gym_package', $this->resolvePackageSnapshot($gymPackageId));
        $this->addPackageSnapshot($snapshots, 'gym_network_package', $this->resolvePackageSnapshot($networkPackageId));

        return $snapshots;
    }

    /**
     * @param array<string, array<string, mixed>> $snapshots
     */
    private function addPackageSnapshot(array &$snapshots, string $key, ?GymPackage $package): void
    {
        if (! $package instanceof GymPackage) {
            return;
        }

        $snapshots[$key] = $this->serializeGymPackageForNode($package);
    }

    private function resolvePackageSnapshot(?int $packageId): ?GymPackage
    {
        if ($packageId === null) {
            return null;
        }

        return GymPackage::query()->find($packageId);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeGymPackageForNode(GymPackage $package): array
    {
        return [
            'id' => (int) $package->id,
            'code' => (string) $package->code,
            'name' => (string) $package->name,
            'description' => (string) ($package->description ?? ''),
            'display_order' => (int) ($package->display_order ?? 0),
            'is_active' => (bool) $package->is_active,
            'is_public' => (bool) $package->is_public,
            'currency' => (string) ($package->currency ?? PlatformCurrency::DEFAULT),
            'price' => (float) $package->price,
            'billing_period' => (string) ($package->billing_period ?? 'monthly'),
            'stripe_price_id' => (string) ($package->stripe_price_id ?? ''),
            'annual_price' => $package->annual_price !== null ? (float) $package->annual_price : null,
            'annual_stripe_price_id' => (string) ($package->annual_stripe_price_id ?? '') ?: null,
            'prices' => $package->additionalPrices(),
            'features' => is_array($package->features) ? $package->features : [],
            'limits' => is_array($package->limits) ? $package->limits : [],
        ];
    }

    private function normalizePositiveInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }

    /**
     * Ensure Cloudflare SaaS routing is aligned with the gym's subdomain + hosting node.
     *
     * @return array{success: bool, message?: string}
     */
    private function syncGymCloudflareRouting(Gym $gym, ?ServerNode $targetNode): array
    {
        if (! $this->cloudflare->isEnabled()) {
            return ['success' => true];
        }

        try {
            $origin = $this->resolveCloudflareOrigin($targetNode);
        } catch (RuntimeException $e) {
            return [
                'success' => false,
                'message' => $e->getMessage(),
            ];
        }

        $platformResult = $this->syncPlatformSubdomainHostname($gym, $origin);
        if (! ($platformResult['success'] ?? false)) {
            return $platformResult;
        }

        $customDomainResult = $this->syncCustomDomainHostname($gym, $origin);
        if (! ($customDomainResult['success'] ?? false)) {
            return $customDomainResult;
        }

        $twinWarning = $this->syncCustomDomainTwin($gym, $origin);

        return $twinWarning !== null
            ? ['success' => true, 'warning' => $twinWarning]
            : ['success' => true];
    }

    /**
     * Keep the domain's other address, with or without www, on the same origin.
     */
    private function syncCustomDomainTwin(Gym $gym, ?string $origin): ?string
    {
        $customDomain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));

        return $customDomain !== null
            ? $this->customDomainHostnames()->syncTwin($gym, $customDomain, $origin)
            : null;
    }

    private function customDomainHostnames(): CustomDomainHostnames
    {
        return new CustomDomainHostnames($this->cloudflare);
    }

    /**
     * Pass a routing warning on with a result that is otherwise a success.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $routing
     * @return array<string, mixed>
     */
    private function withRoutingWarning(array $result, array $routing): array
    {
        return isset($routing['warning']) ? $result + ['warning' => $routing['warning']] : $result;
    }

    /**
     * The origin for the gym's hostnames: the client node's host, or null when
     * the admin node serves the gym (no target node, or the admin node's own
     * row). Null is Cloudflare's Default origin server, which sends the
     * hostnames to the zone's fallback origin. The admin node's URL host is
     * the platform site behind Cloudflare, not an origin. The same rule is in
     * TenantMigrationService and cluster:repair-cloudflare-origins.
     */
    private function resolveCloudflareOrigin(?ServerNode $targetNode): ?string
    {
        if ($targetNode === null || (bool) $targetNode->is_admin_node) {
            return null;
        }

        $candidate = trim((string) ($targetNode->url ?? ''));
        if ($candidate === '') {
            throw new RuntimeException('Cloudflare routing update failed: target node URL is missing in server_nodes.');
        }

        if (str_contains($candidate, '://')) {
            $host = parse_url($candidate, PHP_URL_HOST);
            $port = parse_url($candidate, PHP_URL_PORT);

            if (is_string($host) && $host !== '') {
                return is_int($port) && $port > 0
                    ? $host.':'.$port
                    : $host;
            }
        }

        $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
        $candidate = rtrim($candidate, '/');
        if (str_contains($candidate, '/')) {
            $candidate = explode('/', $candidate, 2)[0];
        }

        if ($candidate !== '') {
            return $candidate;
        }

        throw new RuntimeException('Cloudflare routing update failed: target node URL is invalid in server_nodes.');
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function syncPlatformSubdomainHostname(Gym $gym, ?string $origin): array
    {
        $subdomain = trim((string) ($gym->subdomain ?? ''));
        $hostnameId = trim((string) ($gym->cloudflare_hostname_id ?? ''));

        if ($subdomain === '') {
            if ($hostnameId === '') {
                return ['success' => true];
            }

            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (! ($delete['success'] ?? false)) {
                $message = (string) ($delete['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'cloudflare_hostname_id' => null,
                    ])->save();

                    return ['success' => true];
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare hostname deletion failed: '.$message,
                ];
            }

            $gym->forceFill([
                'cloudflare_hostname_id' => null,
            ])->save();

            return ['success' => true];
        }

        // Routing writes the gym's DNS record over whatever holds the name.
        // A gym that ended up with a server node's name would take that
        // node, and every gym on it, off the internet.
        if (PlatformSubdomains::isPlatformHost($subdomain)) {
            Log::warning('Refused to route a gym subdomain that belongs to a platform server', [
                'gym_id' => $gym->id,
                'subdomain' => $subdomain,
            ]);

            return [
                'success' => false,
                'message' => sprintf(
                    '%s is used by one of our servers, so it cannot be used for this gym. Choose another web address.',
                    $this->cloudflare->hostnameForSubdomain($subdomain)
                ),
            ];
        }

        if ($hostnameId !== '') {
            $update = $this->cloudflare->updateCustomHostname($hostnameId, $subdomain, $origin);
            if (! ($update['success'] ?? false)) {
                $message = (string) ($update['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'cloudflare_hostname_id' => null,
                    ])->save();

                    return $this->syncPlatformSubdomainHostname($gym->fresh(), $origin);
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare hostname update failed: '.$message,
                ];
            }

            return $this->syncPlatformSubdomainDnsRecord($subdomain, $origin);
        }

        $create = $this->cloudflare->createCustomHostname($subdomain, $origin);
        if (! ($create['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare hostname creation failed: '.(string) ($create['message'] ?? 'unknown error'),
            ];
        }

        $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
        if ($newHostnameId !== '') {
            $gym->forceFill([
                'cloudflare_hostname_id' => $newHostnameId,
            ])->save();
        }

        return $this->syncPlatformSubdomainDnsRecord($subdomain, $origin);
    }

    /**
     * The custom hostname alone leaves the tenant name unresolvable, so it never
     * passes Cloudflare's HTTP DV check and never serves traffic.
     *
     * @return array{success: bool, message?: string}
     */
    private function syncPlatformSubdomainDnsRecord(string $subdomain, ?string $origin): array
    {
        $hostname = $this->cloudflare->hostnameForSubdomain($subdomain);
        $dns = $this->cloudflare->ensureTenantHostnameDnsRecord($hostname, $origin);
        if (! ($dns['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare tenant DNS routing failed: '.(string) ($dns['message'] ?? 'unknown error'),
            ];
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deletePlatformSubdomainHostname(Gym $gym): array
    {
        $subdomain = trim((string) ($gym->subdomain ?? ''));
        $hostnameId = trim((string) ($gym->cloudflare_hostname_id ?? ''));

        if ($hostnameId !== '') {
            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (! ($delete['success'] ?? false)) {
                $message = (string) ($delete['message'] ?? 'unknown error');
                if (! $this->isStaleCloudflareHostnameIdError($message)) {
                    return [
                        'success' => false,
                        'message' => 'Cloudflare hostname deletion failed: '.$message,
                    ];
                }
            }

            $gym->forceFill([
                'cloudflare_hostname_id' => null,
            ])->saveQuietly();

            return $this->deletePlatformSubdomainDnsRecords($subdomain);
        }

        if ($subdomain === '') {
            return ['success' => true];
        }

        // Nothing under a server's name was ever the gym's to remove.
        if (PlatformSubdomains::isPlatformHost($subdomain)) {
            return ['success' => true];
        }

        $delete = $this->cloudflare->deleteCustomHostnameBySubdomain($subdomain);
        if (! ($delete['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare hostname deletion failed: '.(string) ($delete['message'] ?? 'unknown error'),
            ];
        }

        return $this->deletePlatformSubdomainDnsRecords($subdomain);
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deletePlatformSubdomainDnsRecords(string $subdomain): array
    {
        $subdomain = trim($subdomain);
        if ($subdomain === '') {
            return ['success' => true];
        }

        // This deletes every record on the name. Under a server's name that
        // would be the server's own address record.
        if (PlatformSubdomains::isPlatformHost($subdomain)) {
            Log::warning('Kept the DNS records of a platform server while removing a gym', [
                'subdomain' => $subdomain,
            ]);

            return ['success' => true];
        }

        $delete = $this->cloudflare->deleteDnsRecordsBySubdomain($subdomain);
        if (! ($delete['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare DNS record deletion failed: '.(string) ($delete['message'] ?? 'unknown error'),
            ];
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function syncCustomDomainHostname(Gym $gym, ?string $origin): array
    {
        $rawCustomDomain = trim((string) ($gym->custom_domain ?? ''));
        $hostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));

        if ($rawCustomDomain === '') {
            if ($hostnameId === '') {
                return ['success' => true];
            }

            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (! ($delete['success'] ?? false)) {
                $message = (string) ($delete['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'custom_domain_hostname_id' => null,
                    ])->save();

                    return ['success' => true];
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare custom-domain deletion failed: '.$message,
                ];
            }

            $gym->forceFill([
                'custom_domain_hostname_id' => null,
            ])->save();

            return ['success' => true];
        }

        $customDomain = $this->normalizeCustomDomain($rawCustomDomain);
        if ($customDomain === null) {
            return [
                'success' => false,
                'message' => 'Cloudflare custom-domain sync failed: invalid domain format.',
            ];
        }

        if ($customDomain !== $rawCustomDomain) {
            $gym->forceFill(['custom_domain' => $customDomain])->save();
        }

        if ($hostnameId !== '') {
            $update = $this->cloudflare->updateCustomHostnameByHostname($hostnameId, $customDomain, $origin);
            if (! ($update['success'] ?? false)) {
                $message = (string) ($update['message'] ?? 'unknown error');
                if ($this->isStaleCloudflareHostnameIdError($message)) {
                    $gym->forceFill([
                        'custom_domain_hostname_id' => null,
                    ])->save();

                    return $this->syncCustomDomainHostname($gym->fresh(), $origin);
                }

                return [
                    'success' => false,
                    'message' => 'Cloudflare custom-domain update failed: '.$message,
                ];
            }

            // Cloudflare does not rename a custom hostname: after a domain
            // change the saved id still answers with the old name. Let that one
            // go and give the new domain a hostname of its own.
            $kept = (string) ($update['hostname'] ?? '');
            if ($kept !== '' && $kept !== $customDomain) {
                $this->customDomainHostnames()->releaseReplaced($gym, $hostnameId, $kept, $customDomain);
                $gym->forceFill([
                    'custom_domain_hostname_id' => null,
                ])->save();

                return $this->syncCustomDomainHostname($gym->fresh(), $origin);
            }

            return ['success' => true];
        }

        $create = $this->cloudflare->createCustomHostnameForDomain($customDomain, $origin);
        if (! ($create['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare custom-domain creation failed: '.(string) ($create['message'] ?? 'unknown error'),
            ];
        }

        $newHostnameId = trim((string) ($create['hostname_id'] ?? ''));
        if ($newHostnameId !== '') {
            $gym->forceFill([
                'custom_domain_hostname_id' => $newHostnameId,
            ])->save();
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deleteCustomDomainHostname(Gym $gym): array
    {
        $rawCustomDomain = trim((string) ($gym->custom_domain ?? ''));
        $hostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));

        if ($hostnameId !== '') {
            $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
            if (! ($delete['success'] ?? false)) {
                $message = (string) ($delete['message'] ?? 'unknown error');
                if (! $this->isStaleCloudflareHostnameIdError($message)) {
                    return [
                        'success' => false,
                        'message' => 'Cloudflare custom-domain deletion failed: '.$message,
                    ];
                }
            }

            $gym->forceFill([
                'custom_domain_hostname_id' => null,
            ])->saveQuietly();

            return ['success' => true];
        }

        if ($rawCustomDomain === '') {
            return ['success' => true];
        }

        $customDomain = $this->normalizeCustomDomain($rawCustomDomain);
        if ($customDomain === null) {
            return ['success' => true];
        }

        $delete = $this->cloudflare->deleteCustomHostnameByHostname($customDomain);
        if (! ($delete['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare custom-domain deletion failed: '.(string) ($delete['message'] ?? 'unknown error'),
            ];
        }

        return ['success' => true];
    }

    /**
     * @return array{success: bool, message?: string}
     */
    private function deleteCustomDomainTwin(Gym $gym): array
    {
        $customDomain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        if ($customDomain === null) {
            return ['success' => true];
        }

        $delete = $this->customDomainHostnames()->removeTwin($gym, $customDomain);
        if (! ($delete['success'] ?? false)) {
            return [
                'success' => false,
                'message' => 'Cloudflare deletion failed for the other address of the custom domain: '.(string) ($delete['message'] ?? 'unknown error'),
            ];
        }

        return ['success' => true];
    }

    private function normalizeCustomDomain(string $domain): ?string
    {
        $candidate = trim($domain);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $parts = parse_url($candidate);
            if (! is_array($parts)) {
                return null;
            }

            $candidate = (string) ($parts['host'] ?? '');
            if ($candidate === '') {
                return null;
            }
        } else {
            $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
            $candidate = explode('/', $candidate, 2)[0];
            $candidate = explode('?', $candidate, 2)[0];
            $candidate = explode('#', $candidate, 2)[0];
        }

        $candidate = strtolower(trim($candidate, '.'));
        if ($candidate === '' || strlen($candidate) > 253) {
            return null;
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return null;
        }

        $labels = explode('.', $candidate);
        if (count($labels) < 2) {
            return null;
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }

            if (! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return null;
            }
        }

        return $candidate;
    }

    private function isStaleCloudflareHostnameIdError(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));

        return str_contains($normalized, 'not found')
            || str_contains($normalized, 'invalid hostname id');
    }
}
