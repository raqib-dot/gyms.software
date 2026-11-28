<?php

namespace App\Notifications\Concerns;

use App\Models\Gym;
use App\Models\SupportTicket;

trait ResolvesSupportCaseActionUrl
{
    protected function supportCaseActionUrl(object $notifiable, SupportTicket $ticket, string $memberPath, string $gymPath): string
    {
        $baseUrl = $this->tenantBaseUrlFor($notifiable, $ticket->gym);
        $path = method_exists($notifiable, 'isMember') && $notifiable->isMember()
            ? $memberPath
            : $gymPath;

        return rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
    }

    private function tenantBaseUrlFor(object $notifiable, ?Gym $gym): string
    {
        if (method_exists($notifiable, 'regionalServerUrl')) {
            $regionalUrl = $notifiable->regionalServerUrl();
            if (is_string($regionalUrl) && trim($regionalUrl) !== '') {
                return rtrim($regionalUrl, '/');
            }
        }

        $customDomain = strtolower(trim($this->normalizeHostValue((string) ($gym?->custom_domain ?? '')), '.'));
        if ($customDomain !== '') {
            return 'https://' . $customDomain;
        }

        $subdomain = strtolower(trim((string) ($gym?->subdomain ?: $gym?->slug ?: ''), '.'));
        $baseDomain = strtolower(trim((string) config('cluster.cloudflare.base_domain', 'gyms.software'), '.'));

        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://' . $subdomain . '.' . $baseDomain;
        }

        return rtrim((string) config('app.url', 'https://gyms.software'), '/');
    }

    private function normalizeHostValue(string $host): string
    {
        $host = trim($host);

        if ($host === '') {
            return '';
        }

        if (str_contains($host, '://')) {
            $parsed = parse_url($host, PHP_URL_HOST);

            return is_string($parsed) ? $parsed : '';
        }

        return explode('/', preg_replace('#^https?://#i', '', $host) ?? $host, 2)[0];
    }
}
