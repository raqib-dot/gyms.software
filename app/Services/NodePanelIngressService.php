<?php

namespace App\Services;

/**
 * Ensures a NodePanel site carries the cluster ingress hostnames and TLS
 * certificates a launched node needs: the node hostname, the managed origin
 * hostname, and (when NodePanel accepts it) the wildcard tenant alias.
 *
 * Shared by the launch job, the cluster:repair-nodepanel-ingress command and
 * the admin node-verification repair path so the three stay in lockstep.
 */
class NodePanelIngressService
{
    public function __construct(private readonly NodePanelApiClient $nodePanel)
    {
    }

    /**
     * @param callable(string $message, string $level, array<string, mixed> $context): void|null $diagnostic
     * @param callable(array<int, string> $hosts): array<int, string>|null $tlsCoverageProbe
     *        returns the subset of $hosts the node's served certificate does not cover
     * @return array{
     *   attached_domains: array<int, string>,
     *   wildcard_attached: bool,
     *   wildcard_error: string|null,
     *   ssl_hosts: array<int, string>,
     *   ssl_action: string
     * }
     */
    public function ensureIngress(
        string $baseUrl,
        string $apiToken,
        string $siteId,
        string $nodeHostname,
        string $originHostname,
        ?string $wildcardHostname,
        string $idempotencyKeyPrefix,
        ?callable $diagnostic = null,
        ?callable $tlsCoverageProbe = null,
    ): array {
        $note = $diagnostic ?? static function (string $message, string $level = 'info', array $context = []): void {
        };

        $site = $this->nodePanel->getSite($baseUrl, $apiToken, $siteId);
        $primaryDomain = strtolower(trim((string) ($site['primaryDomain'] ?? ''), '.'));

        $domainsByName = [];
        foreach ($this->nodePanel->listDomains($baseUrl, $apiToken, $siteId) as $domain) {
            $name = strtolower(trim((string) ($domain['domain'] ?? ''), '.'));
            if ($name !== '') {
                $domainsByName[$name] = $domain;
            }
        }

        $attached = [];
        foreach ([$nodeHostname, $originHostname] as $requiredHost) {
            $host = strtolower(trim($requiredHost, '.'));
            if ($host === '' || $host === $primaryDomain || isset($domainsByName[$host])) {
                continue;
            }

            $operation = $this->nodePanel->attachDomain(
                $baseUrl,
                $apiToken,
                $siteId,
                $host,
                $idempotencyKeyPrefix . '-domain-' . md5($host),
            );
            $domainId = $this->nodePanel->operationResourceId($operation, 'domain');
            $this->nodePanel->waitForOperation($baseUrl, $apiToken, $operation, 600);
            $domainsByName[$host] = ['id' => $domainId, 'domain' => $host];
            $attached[] = $host;
            $note("Attached NodePanel domain '{$host}'.", 'info', ['domain_id' => $domainId]);
        }

        $wildcardAttached = false;
        $wildcardError = null;
        $wildcard = strtolower(trim((string) ($wildcardHostname ?? ''), '.'));
        if ($wildcard !== '') {
            if (isset($domainsByName[$wildcard])) {
                $wildcardAttached = true;
            } else {
                try {
                    $operation = $this->nodePanel->attachDomain(
                        $baseUrl,
                        $apiToken,
                        $siteId,
                        $wildcard,
                        $idempotencyKeyPrefix . '-domain-' . md5($wildcard),
                    );
                    $this->nodePanel->waitForOperation($baseUrl, $apiToken, $operation, 600);
                    $domainsByName[$wildcard] = ['domain' => $wildcard];
                    $wildcardAttached = true;
                    $note("Attached NodePanel wildcard tenant alias '{$wildcard}'.", 'info', []);
                } catch (\Throwable $e) {
                    // NodePanel's domain validation currently rejects wildcard
                    // names; tenant subdomain ingress then depends on NodePanel
                    // growing wildcard alias support.
                    $wildcardError = $e->getMessage();
                    $note(
                        "NodePanel rejected the wildcard tenant alias '{$wildcard}'; tenant subdomains will not be served until NodePanel accepts wildcard domains.",
                        'warning',
                        ['error' => mb_substr($wildcardError, 0, 260)]
                    );
                }
            }
        }

        // A site-level certificate request (no domainId) covers the primary
        // domain plus every attached non-wildcard domain, and NodePanel points
        // the vhost at whichever certificate it issued last. Asking for a
        // per-domain certificate afterwards therefore narrows the vhost to that
        // single name: that is how uk-london-1.gyms.software lost its SAN on
        // 2026-08-06 and failed cluster ping with a cURL 60. Only ever request
        // the site-level certificate, and never more than one per call.
        $sslHosts = [];
        foreach ([$nodeHostname, $originHostname] as $tlsHost) {
            $host = strtolower(trim($tlsHost, '.'));
            if ($host !== '') {
                $sslHosts[$host] = $host;
            }
        }
        $sslHosts = array_values($sslHosts);

        $uncovered = $sslHosts;
        $probed = false;
        if ($tlsCoverageProbe !== null && $sslHosts !== []) {
            try {
                $uncovered = $this->normalizeProbeResult($tlsCoverageProbe($sslHosts), $sslHosts);
                $probed = true;
            } catch (\Throwable $e) {
                $note(
                    'Could not read the certificate the node serves; falling back to NodePanel certificate records.',
                    'warning',
                    ['error' => mb_substr($e->getMessage(), 0, 260)]
                );
            }
        }

        // Without a probe the panel tells us only whether some certificate
        // exists — its records carry a null domainName, so they say nothing
        // about which hosts are covered.
        if (!$probed) {
            $uncovered = $this->hasIssuedCertificate($baseUrl, $apiToken, $siteId) ? [] : $sslHosts;
        }

        $sslAction = 'already_covered';
        if ($sslHosts !== [] && $uncovered !== []) {
            $sslAction = $this->issueSiteCertificate(
                $baseUrl,
                $apiToken,
                $siteId,
                $idempotencyKeyPrefix,
                $uncovered,
                $note,
            );

            if ($probed) {
                /** @var callable(array<int, string>): array<int, string> $tlsCoverageProbe */
                $stillUncovered = $sslHosts;
                $reprobeError = null;

                // NodePanel reloads nginx after the issuance operation reports
                // done, so give the new certificate a few seconds to be served.
                for ($attempt = 1; $attempt <= 6; $attempt++) {
                    try {
                        $stillUncovered = $this->normalizeProbeResult($tlsCoverageProbe($sslHosts), $sslHosts);
                        $reprobeError = null;
                    } catch (\Throwable $e) {
                        $reprobeError = $e->getMessage();
                    }

                    if ($reprobeError === null && $stillUncovered === []) {
                        break;
                    }

                    if ($attempt < 6) {
                        $this->pause(10);
                    }
                }

                if ($reprobeError !== null) {
                    $note(
                        'Issued the site-level certificate but could not re-read what the node serves.',
                        'warning',
                        ['error' => mb_substr($reprobeError, 0, 260)]
                    );
                } elseif ($stillUncovered !== []) {
                    throw new \RuntimeException(
                        'The node still serves a certificate that does not cover: '
                        . implode(', ', $stillUncovered)
                        . '. NodePanel issued a site-level certificate for site ' . $siteId
                        . '; check that the vhost points at it.'
                    );
                } else {
                    $note('Verified the served certificate covers every node ingress hostname.', 'info', [
                        'hosts' => $sslHosts,
                    ]);
                }
            }
        }

        return [
            'attached_domains' => $attached,
            'wildcard_attached' => $wildcardAttached,
            'wildcard_error' => $wildcardError,
            'ssl_hosts' => $sslHosts,
            'ssl_action' => $sslAction,
        ];
    }

    /**
     * Attach hostnames to the site that already has one of $siteHosts, such
     * as a gym's custom domain on the admin node's site once the admin serves
     * the gym. The admin node was not launched through NodePanel, so no launch
     * row records its site id; the site is found by a name it already has.
     * NodePanel keeps each name on one site per team and its API cannot move
     * one, so a name another site has is reported, not attached. No
     * certificate is requested: see ensureIngress for why a site-level
     * request is the only safe one.
     *
     * @param array<int, string> $siteHosts names the wanted site has; the first one found picks the site
     * @param array<int, string> $hosts
     * @return array{
     *   site_id: string|null,
     *   attached: array<int, string>,
     *   present: array<int, string>,
     *   held_elsewhere: array<string, string>
     * } held_elsewhere maps each name to the site that has it
     */
    public function attachDomainsToSiteWith(
        string $baseUrl,
        string $apiToken,
        array $siteHosts,
        array $hosts,
        string $idempotencyKeyPrefix,
        int $timeoutSeconds = 600,
    ): array {
        $siteByDomain = [];
        foreach ($this->nodePanel->listDomains($baseUrl, $apiToken) as $domain) {
            $name = strtolower(trim((string) ($domain['domain'] ?? ''), '.'));
            if ($name !== '') {
                $siteByDomain[$name] = trim((string) ($domain['siteId'] ?? ''));
            }
        }

        $siteId = null;
        foreach ($siteHosts as $siteHost) {
            $candidate = $siteByDomain[strtolower(trim($siteHost, '.'))] ?? '';
            if ($candidate !== '') {
                $siteId = $candidate;
                break;
            }
        }

        $result = ['site_id' => $siteId, 'attached' => [], 'present' => [], 'held_elsewhere' => []];
        if ($siteId === null) {
            return $result;
        }

        foreach ($hosts as $requiredHost) {
            $host = strtolower(trim($requiredHost, '.'));
            if ($host === '') {
                continue;
            }

            if (array_key_exists($host, $siteByDomain)) {
                if ($siteByDomain[$host] === $siteId) {
                    $result['present'][] = $host;
                } else {
                    $result['held_elsewhere'][$host] = $siteByDomain[$host];
                }
                continue;
            }

            $operation = $this->nodePanel->attachDomain(
                $baseUrl,
                $apiToken,
                $siteId,
                $host,
                $idempotencyKeyPrefix . '-domain-' . md5($host),
            );
            $this->nodePanel->waitForOperation($baseUrl, $apiToken, $operation, $timeoutSeconds);
            $siteByDomain[$host] = $siteId;
            $result['attached'][] = $host;
        }

        return $result;
    }

    /**
     * @param array<int, string> $uncoveredHosts
     * @param callable(string, string, array<string, mixed>): void $note
     */
    private function issueSiteCertificate(
        string $baseUrl,
        string $apiToken,
        string $siteId,
        string $idempotencyKeyPrefix,
        array $uncoveredHosts,
        callable $note,
    ): string {
        $note('Requesting a site-level Let\'s Encrypt certificate covering all node ingress hostnames.', 'info', [
            'uncovered_hosts' => $uncoveredHosts,
        ]);

        $lastIssueError = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $operation = $this->nodePanel->createSslCertificate(
                    baseUrl: $baseUrl,
                    apiToken: $apiToken,
                    siteId: $siteId,
                    idempotencyKey: $idempotencyKeyPrefix . '-ssl-site-a' . $attempt,
                    domainId: null,
                );
                $this->nodePanel->waitForOperation($baseUrl, $apiToken, $operation, 900);

                return 'issued';
            } catch (\Throwable $e) {
                $lastIssueError = $e->getMessage();
                if ($this->isAlreadyIssuedError($lastIssueError)) {
                    return 'already_issued';
                }

                if ($attempt < 3) {
                    $note('Retrying NodePanel site-level SSL issuance.', 'warning', [
                        'attempt' => $attempt,
                        'error' => mb_substr($lastIssueError, 0, 220),
                    ]);
                    $this->pause(5);
                }
            }
        }

        throw new \RuntimeException(
            "NodePanel Let's Encrypt provisioning failed for site '{$siteId}'. "
            . ($lastIssueError !== null ? mb_substr($lastIssueError, 0, 260) : 'No error details were returned.')
        );
    }

    /**
     * Seam for tests: waiting on nginx reloads is real behaviour, but a test
     * suite should not spend a minute of wall clock on it.
     */
    protected function pause(int $seconds): void
    {
        sleep(max(0, $seconds));
    }

    private function hasIssuedCertificate(string $baseUrl, string $apiToken, string $siteId): bool
    {
        foreach ($this->nodePanel->listSslCertificates($baseUrl, $apiToken, $siteId) as $certificate) {
            $status = strtolower(trim((string) ($certificate['status'] ?? '')));
            if (in_array($status, ['issued', 'active', 'active_renewal'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $result
     * @param array<int, string> $requestedHosts
     * @return array<int, string>
     */
    private function normalizeProbeResult(mixed $result, array $requestedHosts): array
    {
        if (!is_array($result)) {
            throw new \RuntimeException('The TLS coverage probe returned an unusable result.');
        }

        $allowed = array_flip($requestedHosts);
        $uncovered = [];
        foreach ($result as $host) {
            $candidate = strtolower(trim((string) $host, '. '));
            if ($candidate !== '' && isset($allowed[$candidate])) {
                $uncovered[$candidate] = $candidate;
            }
        }

        return array_values($uncovered);
    }

    private function isAlreadyIssuedError(string $message): bool
    {
        $normalized = mb_strtolower(trim($message));
        if ($normalized === '') {
            return false;
        }

        return str_contains($normalized, 'already')
            && (str_contains($normalized, 'issued') || str_contains($normalized, 'active') || str_contains($normalized, 'certificate'));
    }
}
