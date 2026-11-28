<?php

namespace App\Services;

/**
 * Asks a launched node which of the hostnames it terminates TLS for are
 * actually present in the certificate its vhost serves.
 *
 * NodePanel's /ssl-certificates records return a null domainName, so the panel
 * API cannot say what a certificate covers. The node can: it serves the thing.
 */
class NodeTlsCoverageService
{
    public function __construct(private readonly NodeBootstrapSshService $ssh)
    {
    }

    /**
     * @param array<int, string> $hosts
     * @return array<int, string> the hosts the served certificate does not cover
     */
    public function uncoveredHosts(
        array $hosts,
        string $sshHost,
        string $sshUsername,
        string $sshPrivateKey,
        int $timeoutSeconds = 300,
    ): array {
        $normalized = [];
        foreach ($hosts as $host) {
            $candidate = strtolower(trim((string) $host, ". \t\n\r"));
            if ($candidate !== '') {
                $normalized[$candidate] = $candidate;
            }
        }

        if ($normalized === []) {
            return [];
        }

        $output = '';
        $this->ssh->runScript(
            host: $sshHost,
            username: $sshUsername,
            privateKey: $sshPrivateKey,
            script: $this->buildProbeScript(array_values($normalized)),
            timeoutSeconds: $timeoutSeconds,
            onOutput: function (string $type, string $buffer) use (&$output): void {
                $output .= $buffer;
            },
        );

        $verdicts = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            foreach (['TLS_COVERED ' => true, 'TLS_UNCOVERED ' => false] as $marker => $covered) {
                if (!str_starts_with($line, $marker)) {
                    continue;
                }

                $host = strtolower(trim(substr($line, strlen($marker)), ". \t"));
                if (isset($normalized[$host])) {
                    $verdicts[$host] = $covered;
                }
            }
        }

        $missingVerdicts = array_values(array_diff(array_keys($normalized), array_keys($verdicts)));
        if ($missingVerdicts !== []) {
            throw new \RuntimeException(
                'TLS coverage probe returned no verdict for: ' . implode(', ', $missingVerdicts) . '.'
            );
        }

        $uncovered = [];
        foreach ($verdicts as $host => $covered) {
            if (!$covered) {
                $uncovered[] = $host;
            }
        }

        return $uncovered;
    }

    /**
     * @param array<int, string> $hosts
     */
    private function buildProbeScript(array $hosts): string
    {
        $hostList = implode(' ', array_map(
            static fn (string $host): string => escapeshellarg($host),
            $hosts
        ));

        return implode("\n", [
            // Deliberately no `set -e`: a host with no matching SAN makes the
            // openssl pipeline exit non-zero, and that is a verdict, not a
            // failure. An unreachable :443 is also a verdict — nothing is
            // served, so nothing is covered.
            'set -uo pipefail',
            'for ATTEMPT in $(seq 1 12); do',
            '  if ss -lnt 2>/dev/null | grep -q ":443"; then break; fi',
            '  sleep 5',
            'done',
            'for HOST in ' . $hostList . '; do',
            '  if ! ss -lnt 2>/dev/null | grep -q ":443"; then',
            '    echo "TLS_UNCOVERED $HOST"',
            '    continue',
            '  fi',
            '  if echo | openssl s_client -connect 127.0.0.1:443 -servername "$HOST" 2>/dev/null'
                . ' | openssl x509 -noout -checkhost "$HOST" 2>/dev/null | grep -q "does match"; then',
            '    echo "TLS_COVERED $HOST"',
            '  else',
            '    echo "TLS_UNCOVERED $HOST"',
            '  fi',
            'done',
        ]);
    }
}
