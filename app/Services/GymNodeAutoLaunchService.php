<?php

namespace App\Services;

use App\Jobs\LaunchServerNodeJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Launches a gym's own server once the owner has paid the signup charge and
 * chosen where the server should live.
 *
 * The launch itself is the same LaunchServerNodeJob admins use from the
 * launch form; this only synthesises the request that form would have
 * produced (a $5 vc2-1c-1gb node in the chosen Vultr location) and links the
 * resulting launch to the gym so onboarding can wait for it.
 */
class GymNodeAutoLaunchService
{
    public const RESULT_QUEUED = 'queued';
    public const RESULT_ALREADY_LAUNCHED = 'already_launched';
    public const RESULT_DISABLED = 'disabled';
    public const RESULT_UNPAID = 'unpaid';
    public const RESULT_NOT_CONFIGURED = 'not_configured';
    public const RESULT_UNKNOWN_REGION = 'unknown_region';

    public function __construct(
        private readonly ServerNodeLaunchConfigService $launchConfig,
        private readonly VultrRegionCatalogService $regions,
        private readonly CloudflareSaasService $cloudflare,
    ) {
    }

    /**
     * Queue a dedicated node for the gym in the given Vultr region.
     *
     * @return array{status: string, message: string, launch: ServerNodeLaunch|null}
     */
    public function launchForGym(Gym $gym, User $owner, string $vultrRegionId, ?string $timezone = null): array
    {
        $existing = $gym->latestNodeLaunch();
        if ($existing !== null && $existing->status !== ServerNodeLaunch::STATUS_FAILED) {
            return [
                'status' => self::RESULT_ALREADY_LAUNCHED,
                'message' => 'A server has already been set up for this gym.',
                'launch' => $existing,
            ];
        }

        if (! $this->launchConfig->autoLaunchEnabled()) {
            return ['status' => self::RESULT_DISABLED, 'message' => 'Automatic server launches are switched off.', 'launch' => null];
        }

        if ($owner->onboarding_checkout_completed_at === null) {
            return ['status' => self::RESULT_UNPAID, 'message' => 'The signup payment has not completed.', 'launch' => null];
        }

        $region = $this->regions->find($vultrRegionId);
        if ($region === null) {
            return ['status' => self::RESULT_UNKNOWN_REGION, 'message' => 'That server location is not available.', 'launch' => null];
        }

        $missing = $this->missingConfiguration();
        if ($missing !== null) {
            Log::warning('Gym node auto-launch skipped: launch automation is not fully configured.', [
                'gym_id' => $gym->id,
                'reason' => $missing,
            ]);

            return ['status' => self::RESULT_NOT_CONFIGURED, 'message' => $missing, 'launch' => null];
        }

        $account = $this->launchConfig->autoLaunchVultrAccount();
        $repo = $this->launchConfig->githubDefaultRepo();

        $payload = [
            'name' => $this->uniqueNodeName($gym, $region['id']),
            'region' => (string) $region['cluster_region'],
            'node_subdomain' => $this->uniqueNodeSubdomain($gym, $region['id']),
            'vultr_account_id' => (string) $account['id'],
            'vultr_region' => (string) $region['id'],
            'vultr_plan' => $this->launchConfig->autoLaunchPlan(),
            'vultr_os_id' => $this->launchConfig->autoLaunchOsId($account),
            'is_default_assignment' => false,
            // The node exists for this gym alone.
            'max_tenants' => 1,
            'repo_owner' => (string) $repo['owner'],
            'repo_name' => (string) $repo['name'],
            'repo_branch' => (string) $repo['branch'],
            'hardware_required' => false,
            'hardware_requirements' => '',
            'gym_id' => (int) $gym->id,
            'gym_uuid' => (string) $gym->uuid,
            'timezone' => $this->validTimezone($timezone) ?? (string) ($gym->timezone ?: 'UTC'),
            'source' => 'gym_auto_launch',
        ];

        $launch = ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => (int) $gym->id,
            'requested_by_user_id' => (int) $owner->id,
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'progress_percent' => 0,
            'request_payload' => $payload,
            'message' => 'Launch queued.',
        ]);

        LaunchServerNodeJob::dispatch((int) $launch->id)->onQueue('launches');

        Log::info('Gym node auto-launch queued.', [
            'gym_id' => $gym->id,
            'launch_id' => $launch->id,
            'vultr_region' => $region['id'],
            'vultr_plan' => $payload['vultr_plan'],
        ]);

        return [
            'status' => self::RESULT_QUEUED,
            'message' => 'Your server is being set up in '.$region['city'].'.',
            'launch' => $launch,
        ];
    }

    /**
     * Whether everything the launch job will assert is present. Returns the
     * first missing piece, or null when a launch can be attempted.
     */
    public function missingConfiguration(): ?string
    {
        $account = $this->launchConfig->autoLaunchVultrAccount();
        if ($account === null || trim((string) ($account['token'] ?? '')) === '') {
            return 'No Vultr account is configured for launches.';
        }
        if (trim((string) ($account['ssh_key_id'] ?? '')) === '') {
            return 'The Vultr account has no SSH key id for bootstrap access.';
        }
        if ($this->launchConfig->nodePanelBaseUrl() === '' || $this->launchConfig->nodePanelApiToken() === '') {
            return 'NodePanel is not configured.';
        }
        if ($this->launchConfig->githubApiToken() === '') {
            return 'The GitHub API token is not configured.';
        }
        $repo = $this->launchConfig->githubDefaultRepo();
        if ($repo['owner'] === '' || $repo['name'] === '') {
            return 'The GitHub default repository is not configured.';
        }
        if ($this->launchConfig->bootstrapSshPrivateKey() === '') {
            return 'The bootstrap SSH private key is not configured.';
        }
        if (! $this->cloudflare->isEnabled()) {
            return 'Cloudflare SaaS is not configured.';
        }

        return null;
    }

    /**
     * Node name: letters, digits and spaces, at most 24 characters, unique
     * across nodes and in-flight launches. "Iron Paradise lhr", then
     * "Iron Paradise lhr 2", …
     */
    public function uniqueNodeName(Gym $gym, string $regionId): string
    {
        $suffix = ' '.strtolower(preg_replace('/[^a-z0-9]/i', '', $regionId) ?: 'node');
        $baseLength = 24 - mb_strlen($suffix) - 3; // room for " NN"

        $gymPart = trim(preg_replace('/\s+/', ' ', preg_replace('/[^A-Za-z0-9 ]/', '', (string) $gym->name) ?? '') ?? '');
        $gymPart = mb_substr($gymPart, 0, $baseLength);
        $gymPart = trim($gymPart);
        if ($gymPart === '') {
            $gymPart = 'Gym '.$gym->id;
        }

        $candidate = $gymPart.$suffix;
        $counter = 2;
        while ($this->nodeNameTaken($candidate)) {
            $candidate = $gymPart.$suffix.' '.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Node hostname label: "<region>-<gym-slug>", suffixed until free.
     */
    public function uniqueNodeSubdomain(Gym $gym, string $regionId): string
    {
        $region = strtolower(preg_replace('/[^a-z0-9]/i', '', $regionId) ?: 'node');
        $slugSource = trim((string) ($gym->subdomain ?: $gym->slug ?: $gym->name));
        $slug = trim(Str::slug($slugSource), '-');
        if ($slug === '') {
            $slug = 'gym-'.$gym->id;
        }
        $slug = trim(mb_substr($slug, 0, 40), '-');

        $base = $region.'-'.$slug;
        $candidate = $base;
        $counter = 2;
        while ($this->nodeSubdomainTaken($candidate)) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    private function nodeNameTaken(string $name): bool
    {
        $normalized = mb_strtolower(trim($name));

        if (ServerNode::query()->whereRaw('LOWER(TRIM(name)) = ?', [$normalized])->exists()) {
            return true;
        }

        return ServerNodeLaunch::query()
            ->whereIn('status', [ServerNodeLaunch::STATUS_PENDING, ServerNodeLaunch::STATUS_RUNNING])
            ->where('request_payload->name', $name)
            ->exists();
    }

    private function nodeSubdomainTaken(string $subdomain): bool
    {
        $hostname = $this->cloudflare->hostnameForSubdomain($subdomain);
        $normalizedUrl = rtrim(mb_strtolower('https://'.$hostname), '/');

        $nodeExists = ServerNode::query()
            ->where(function ($query) use ($normalizedUrl): void {
                $query
                    ->whereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl])
                    ->orWhereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl.'/']);
            })
            ->exists();
        if ($nodeExists) {
            return true;
        }

        // The launch writes plain address records for this name and its
        // origin- host, which would replace a gym already routed there.
        $gymHoldsName = Gym::query()
            ->whereRaw('LOWER(subdomain) IN (?, ?)', [mb_strtolower($subdomain), 'origin-'.mb_strtolower($subdomain)])
            ->exists();
        if ($gymHoldsName) {
            return true;
        }

        return ServerNodeLaunch::query()
            ->whereIn('status', [ServerNodeLaunch::STATUS_PENDING, ServerNodeLaunch::STATUS_RUNNING])
            ->where('request_payload->node_subdomain', $subdomain)
            ->exists();
    }

    private function validTimezone(?string $timezone): ?string
    {
        $timezone = trim((string) $timezone);
        if ($timezone === '') {
            return null;
        }

        return in_array($timezone, \DateTimeZone::listIdentifiers(), true) ? $timezone : null;
    }
}
