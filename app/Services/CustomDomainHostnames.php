<?php

namespace App\Services;

use App\Models\Gym;
use App\Support\LegacyPlatformDomain;
use Illuminate\Support\Facades\Log;

/**
 * Visitors type a gym's own domain with and without www, but Cloudflare only
 * serves the exact custom hostnames it has been given: the other address
 * answers error 1014. The gym row names one of the two (custom_domain and
 * custom_domain_hostname_id). This class looks after the other one, its twin:
 * www.example.com for example.com, example.com for www.example.com.
 *
 * The twin has no column of its own; it is found in Cloudflare by name.
 * CanonicalHostRedirect sends its visitors on to the domain the gym saved.
 */
class CustomDomainHostnames
{
    public function __construct(private CloudflareSaasService $cloudflare) {}

    /**
     * The other address of a custom domain, or null when there is none to add.
     * The platform's own domains never get one, so no gym can take them.
     */
    public function twinOf(string $domain): ?string
    {
        $domain = $this->normalize($domain);
        $bare = str_starts_with($domain, 'www.') ? substr($domain, 4) : $domain;
        if (! str_contains($bare, '.') || $this->isPlatformHost($bare)) {
            return null;
        }

        $twin = $bare === $domain ? 'www.'.$bare : $bare;

        return strlen($twin) <= 253 ? $twin : null;
    }

    /**
     * Give the twin of the gym's domain a custom hostname on the same origin.
     * The gym's own domain already works by now, so a problem here never fails
     * the sync: it is logged and returned as a warning for the admin.
     */
    public function syncTwin(Gym $gym, string $domain, ?string $origin): ?string
    {
        $twin = $this->twinOf($domain);
        if ($twin === null || $this->usedByAnotherGym($twin, $gym)) {
            return null;
        }

        try {
            $result = $this->cloudflare->ensureCustomHostnameForDomain($twin, $origin);
        } catch (\Throwable $exception) {
            $result = ['success' => false, 'message' => $exception->getMessage()];
        }

        if ($result['success'] ?? false) {
            return null;
        }

        $reason = rtrim((string) ($result['message'] ?? 'unknown error'), '.');
        Log::warning('Could not set up the other address of a custom domain in Cloudflare', [
            'gym_id' => $gym->getKey(),
            'domain' => $domain,
            'twin' => $twin,
            'error' => $reason,
        ]);

        return "{$domain} is set up in Cloudflare, but {$twin} is not, so visitors who type {$twin} may see an error: {$reason}.";
    }

    /**
     * Remove the twin of a domain the gym no longer uses.
     *
     * @return array{success: bool, message?: string}
     */
    public function removeTwin(Gym $gym, string $domain): array
    {
        $twin = $this->twinOf($domain);
        if ($twin === null || $this->usedByAnotherGym($twin, $gym)) {
            return ['success' => true];
        }

        return $this->cloudflare->deleteCustomHostnameByHostname($twin);
    }

    /**
     * Cloudflare cannot rename a custom hostname, so after a gym changes its
     * domain the saved id still belongs to the old one. Remove that hostname,
     * unless the gym's new pair or another gym uses it.
     */
    public function releaseReplaced(Gym $gym, string $hostnameId, string $oldHost, string $domain): void
    {
        $oldHost = $this->normalize($oldHost);
        if ($oldHost === $this->twinOf($domain) || $this->usedByAnotherGym($oldHost, $gym)) {
            return;
        }

        $delete = $this->cloudflare->deleteCustomHostname($hostnameId);
        if (! ($delete['success'] ?? false)) {
            Log::warning('Could not remove the hostname of a replaced custom domain from Cloudflare', [
                'gym_id' => $gym->getKey(),
                'old_domain' => $oldHost,
                'domain' => $domain,
                'error' => (string) ($delete['message'] ?? 'unknown error'),
            ]);
        }
    }

    private function usedByAnotherGym(string $host, Gym $gym): bool
    {
        return Gym::query()
            ->whereKeyNot($gym->getKey())
            ->whereRaw('LOWER(custom_domain) = ?', [$host])
            ->exists();
    }

    private function isPlatformHost(string $host): bool
    {
        $baseDomain = $this->normalize($this->cloudflare->baseDomain());

        return ($baseDomain !== '' && ($host === $baseDomain || str_ends_with($host, '.'.$baseDomain)))
            || LegacyPlatformDomain::domainOf($host) !== null;
    }

    private function normalize(string $host): string
    {
        return strtolower(trim($host, " \t\n\r\0\x0B."));
    }
}
