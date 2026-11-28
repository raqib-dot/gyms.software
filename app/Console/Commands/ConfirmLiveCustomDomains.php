<?php

namespace App\Console\Commands;

use App\Models\Gym;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * A gym's platform subdomain is only sent to its custom domain once that
 * domain has served the gym over HTTPS (CanonicalHostRedirect records it on
 * the node that served the page). Each node keeps its own record, so a node
 * that has just been migrated, or a gym that has just moved node, knows of no
 * live domain yet. The subdomain then serves on its own until a visitor
 * happens to open the custom domain, and flips to it in the middle of the day.
 *
 * This opens each such domain once, through Cloudflare like any visitor, so the
 * node that serves it records it straight away. Run after deploying, and on a
 * schedule so a domain that has just gone live is picked up too. It changes
 * nothing itself: the recording only happens if the page really came back
 * over HTTPS.
 */
class ConfirmLiveCustomDomains extends Command
{
    protected $signature = 'custom-domains:confirm-live
        {--timeout=10 : Seconds to wait for each domain}';

    protected $description = 'Open each custom domain not yet known to be live, so this node records the ones that are';

    public function handle(): int
    {
        if (! Schema::hasTable('gyms')
            || ! Schema::hasColumn('gyms', 'custom_domain')
            || ! Schema::hasColumn('gyms', 'custom_domain_live_host')) {
            $this->line('Custom domains cannot be checked on this node yet: run the migrations first.');

            return self::SUCCESS;
        }

        $timeout = max(2, (int) $this->option('timeout'));

        $gyms = Gym::query()
            ->hostedOnThisNode()
            ->where('is_active', true)
            ->whereNotNull('custom_domain')
            ->where('custom_domain', '!=', '')
            ->orderBy('id')
            ->get();

        $checked = 0;
        foreach ($gyms as $gym) {
            $domain = $this->normalize((string) $gym->custom_domain);
            if ($domain === '' || ! $this->looksLikeHost($domain)) {
                continue;
            }

            if ($this->normalize((string) $gym->custom_domain_live_host) === $domain) {
                continue;
            }

            $checked++;
            $this->openDomain($domain, $timeout);

            $liveHost = $this->normalize((string) Gym::query()->whereKey($gym->getKey())->value('custom_domain_live_host'));
            $this->line($liveHost === $domain
                ? "{$domain}: live, the subdomain now sends visitors there."
                : "{$domain}: not live on this node yet, the subdomain keeps working.");
        }

        if ($checked === 0) {
            $this->line('No custom domains waiting to be confirmed on this node.');
        }

        return self::SUCCESS;
    }

    private function openDomain(string $domain, int $timeout): void
    {
        try {
            // One plain page request. The redirect to the language prefix is
            // not followed: the first response already went through
            // CanonicalHostRedirect.
            Http::timeout($timeout)
                ->connectTimeout(min($timeout, 5))
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'gym-software custom domain check'])
                ->get('https://'.$domain.'/');
        } catch (\Throwable) {
            // DNS not pointed here yet, certificate not issued, or a timeout.
            // All mean "not live", which is what the database already says.
        }
    }

    private function normalize(string $domain): string
    {
        return strtolower(trim($domain, " \t\n\r\0\x0B."));
    }

    private function looksLikeHost(string $domain): bool
    {
        return preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain) === 1;
    }
}
