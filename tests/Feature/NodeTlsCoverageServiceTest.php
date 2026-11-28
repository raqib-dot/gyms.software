<?php

namespace Tests\Feature;

use App\Services\NodeBootstrapSshService;
use App\Services\NodeTlsCoverageService;
use Tests\TestCase;

/**
 * Reads the node's own answer about which ingress hostnames its served
 * certificate covers. NodePanel's certificate records return a null domainName,
 * so this probe is the only source of truth for coverage.
 */
class NodeTlsCoverageServiceTest extends TestCase
{
    public function test_it_reports_the_hosts_the_served_certificate_does_not_cover(): void
    {
        $service = $this->serviceReturning(
            "TLS_UNCOVERED uk-london-1.example.test\nTLS_COVERED origin-uk-london-1.example.test\n"
        );

        $uncovered = $service->uncoveredHosts(
            hosts: ['uk-london-1.example.test', 'origin-uk-london-1.example.test'],
            sshHost: '203.0.113.10',
            sshUsername: 'root',
            sshPrivateKey: 'key',
        );

        $this->assertSame(['uk-london-1.example.test'], $uncovered);
    }

    public function test_it_returns_no_uncovered_hosts_when_every_host_matches(): void
    {
        $service = $this->serviceReturning(
            "TLS_COVERED uk-london-1.example.test\nTLS_COVERED origin-uk-london-1.example.test\n"
        );

        $this->assertSame([], $service->uncoveredHosts(
            hosts: ['UK-London-1.example.test.', 'origin-uk-london-1.example.test'],
            sshHost: '203.0.113.10',
            sshUsername: 'root',
            sshPrivateKey: 'key',
        ));
    }

    public function test_a_missing_verdict_throws_rather_than_reading_as_covered(): void
    {
        $service = $this->serviceReturning("TLS_COVERED origin-uk-london-1.example.test\nbash: ss: not found\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no verdict for: uk-london-1.example.test');

        $service->uncoveredHosts(
            hosts: ['uk-london-1.example.test', 'origin-uk-london-1.example.test'],
            sshHost: '203.0.113.10',
            sshUsername: 'root',
            sshPrivateKey: 'key',
        );
    }

    public function test_it_asks_the_node_about_each_requested_host(): void
    {
        $scripts = [];
        $service = $this->serviceReturning(
            "TLS_COVERED uk-london-1.example.test\nTLS_COVERED origin-uk-london-1.example.test\n",
            $scripts
        );

        $service->uncoveredHosts(
            hosts: ['uk-london-1.example.test', 'origin-uk-london-1.example.test'],
            sshHost: '203.0.113.10',
            sshUsername: 'root',
            sshPrivateKey: 'key',
        );

        $this->assertCount(1, $scripts);
        // escapeshellarg quotes differently per platform, so match the shell
        // word rather than the quoting around it.
        $this->assertMatchesRegularExpression(
            '/for HOST in \S*uk-london-1\.example\.test\S* \S*origin-uk-london-1\.example\.test\S*; do/',
            $scripts[0]
        );
        $this->assertStringContainsString('-checkhost', $scripts[0]);
    }

    /**
     * @param array<int, string> $scripts captures each script handed to SSH
     */
    private function serviceReturning(string $output, array &$scripts = []): NodeTlsCoverageService
    {
        $recordScript = function (string $script) use (&$scripts): void {
            $scripts[] = $script;
        };

        $ssh = new class ($output, $recordScript) extends NodeBootstrapSshService {
            public function __construct(
                private readonly string $output,
                private readonly \Closure $recordScript
            ) {
            }

            public function runScript(
                string $host,
                string $username,
                string $privateKey,
                string $script,
                int $timeoutSeconds = 900,
                ?callable $onOutput = null
            ): void {
                ($this->recordScript)($script);

                if ($onOutput !== null) {
                    $onOutput('out', $this->output);
                }
            }
        };

        return new NodeTlsCoverageService($ssh);
    }
}
