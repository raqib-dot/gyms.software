<?php

namespace Tests\Feature;

use App\Services\DnsRecordInspector;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DnsRecordInspectorTest extends TestCase
{
    public function test_unrelated_txt_records_are_reported_without_blocking_readiness(): void
    {
        $inspector = new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return [
                    ['type' => 'TXT', 'name' => $name, 'value' => 'expected-token'],
                    ['type' => 'TXT', 'name' => $name, 'value' => 'unrelated-verification'],
                ];
            }
        };

        $result = $inspector->inspect('example.com', [
            ['type' => 'TXT', 'name' => 'example.com', 'value' => 'expected-token'],
        ]);

        $this->assertTrue($result['ready']);
        $this->assertCount(1, $result['unexpected_records']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exclusiveRecordSets')]
    public function test_unexpected_exclusive_record_blocks_readiness(
        string $type,
        string $expectedValue,
        string $unexpectedValue,
    ): void {
        $inspector = new class($type, $expectedValue, $unexpectedValue) extends DnsRecordInspector
        {
            public function __construct(
                private readonly string $recordType,
                private readonly string $expectedValue,
                private readonly string $unexpectedValue,
            ) {}

            protected function lookupRecords(string $name, string $type): array
            {
                return [
                    ['type' => $this->recordType, 'name' => $name, 'value' => $this->expectedValue],
                    ['type' => $this->recordType, 'name' => $name, 'value' => $this->unexpectedValue],
                ];
            }
        };

        $result = $inspector->inspect('example.com', [
            ['type' => $type, 'name' => 'example.com', 'value' => $expectedValue],
        ]);

        $this->assertFalse($result['ready']);
        $this->assertCount(1, $result['unexpected_records']);
    }

    public static function exclusiveRecordSets(): array
    {
        return [
            'A' => ['A', '203.0.113.10', '203.0.113.11'],
            'AAAA' => ['AAAA', '2001:db8::10', '2001:db8::11'],
            'CNAME' => ['CNAME', 'mail.example.com', 'other.example.com'],
        ];
    }

    public function test_match_prefix_verifies_any_record_of_that_kind(): void
    {
        $inspector = new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return match ($name) {
                    'example.com' => [
                        ['type' => 'TXT', 'name' => $name, 'value' => 'v=spf1 include:_spf.theirprovider.net ~all'],
                        ['type' => 'TXT', 'name' => $name, 'value' => 'google-site-verification=abc123'],
                    ],
                    '_dmarc.example.com' => [
                        ['type' => 'TXT', 'name' => $name, 'value' => 'v=DMARC1; p=none'],
                    ],
                    default => [],
                };
            }
        };

        $result = $inspector->inspect('example.com', [
            ['type' => 'TXT', 'name' => 'example.com', 'value' => 'v=spf1 mx a -all', 'match' => 'v=spf1'],
            ['type' => 'TXT', 'name' => '_dmarc.example.com', 'value' => 'v=DMARC1; p=reject; rua=mailto:reports@example.com', 'match' => 'v=dmarc1'],
        ]);

        $this->assertTrue($result['ready']);
        $this->assertSame(['verified', 'verified'], $result['statuses']);
        $this->assertSame([], $result['missing_records']);
    }

    public function test_match_prefix_does_not_verify_unrelated_txt_records(): void
    {
        $inspector = new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return $name === 'example.com'
                    ? [['type' => 'TXT', 'name' => $name, 'value' => 'google-site-verification=abc123']]
                    : [];
            }
        };

        $result = $inspector->inspect('example.com', [
            ['type' => 'TXT', 'name' => 'example.com', 'value' => 'v=spf1 mx a -all', 'match' => 'v=spf1'],
        ]);

        $this->assertFalse($result['ready']);
        $this->assertSame(['pending'], $result['statuses']);
        $this->assertCount(1, $result['missing_records']);
    }

    public function test_it_resolves_public_nameservers_for_a_domain(): void
    {
        $inspector = new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return match ([$name, $type]) {
                    ['theirgym.com', 'NS'] => [
                        [
                            'target' => 'Ns2.Registrar.Test.',
                        ],
                        [
                            'value' => 'ns1.registrar.test.',
                        ],
                        [
                            'target' => 'ns1.registrar.test.',
                        ],
                    ],
                    default => [],
                };
            }
        };

        $this->assertSame(
            ['ns1.registrar.test', 'ns2.registrar.test'],
            $inspector->nameserversFor('TheirGym.COM.')
        );
    }

    public function test_it_verifies_mailcow_dns_record_types(): void
    {
        $inspector = new class extends DnsRecordInspector
        {
            protected function lookupRecords(string $name, string $type): array
            {
                return match ([$name, $type]) {
                    ['gyms.software', 'MX'] => [[
                        'type' => 'MX',
                        'name' => 'gyms.software',
                        'value' => 'ms01.gyms.software',
                        'priority' => 10,
                    ]],
                    ['gyms.software', 'TXT'] => [[
                        'type' => 'TXT',
                        'name' => 'gyms.software',
                        'value' => 'v=spf1 mx a -all',
                    ]],
                    ['autodiscover.gyms.software', 'CNAME'] => [[
                        'type' => 'CNAME',
                        'name' => 'autodiscover.gyms.software',
                        'value' => 'ms01.gyms.software',
                    ]],
                    ['_submission._tcp.gyms.software', 'SRV'] => [[
                        'type' => 'SRV',
                        'name' => '_submission._tcp.gyms.software',
                        'value' => 'ms01.gyms.software',
                        'priority' => 0,
                        'weight' => 1,
                        'port' => 587,
                    ]],
                    ['_25._tcp.ms01.gyms.software', 'TLSA'] => [[
                        'type' => 'TLSA',
                        'name' => '_25._tcp.ms01.gyms.software',
                        'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
                    ]],
                    default => [],
                };
            }
        };

        $result = $inspector->inspect('gyms.software', [
            [
                'type' => 'MX',
                'name' => 'gyms.software',
                'value' => 'ms01.gyms.software',
                'priority' => 10,
            ],
            [
                'type' => 'TXT',
                'name' => 'gyms.software',
                'value' => 'v=spf1 mx a -all',
            ],
            [
                'type' => 'CNAME',
                'name' => 'autodiscover.gyms.software',
                'value' => 'ms01.gyms.software',
            ],
            [
                'type' => 'SRV',
                'name' => '_submission._tcp.gyms.software',
                'value' => 'ms01.gyms.software',
                'priority' => 0,
                'weight' => 1,
                'port' => 587,
            ],
            [
                'type' => 'TLSA',
                'name' => '_25._tcp.ms01.gyms.software',
                'value' => '3 1 1 F76D9DBF45AC53A00B97B3BD64BEC7DCB595626F40BAB1C928DBFEA56AB405EC',
            ],
        ]);

        $this->assertTrue($result['ready']);
        $this->assertSame(['verified', 'verified', 'verified', 'verified', 'verified'], $result['statuses']);
        $this->assertSame([], $result['missing_records']);
    }

    public function test_it_normalizes_cloudflare_doh_tlsa_records(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::response([
                'Status' => 0,
                'Question' => [
                    [
                        'name' => '_25._tcp.ms01.gyms.software',
                        'type' => 52,
                    ],
                ],
                'Answer' => [
                    [
                        'name' => '_25._tcp.ms01.gyms.software',
                        'type' => 52,
                        'TTL' => 300,
                        'data' => '\\# 35 03 01 01 f7 6d 9d bf 45 ac 53 a0 0b 97 b3 bd 64 be c7 dc b5 95 62 6f 40 ba b1 c9 28 db fe a5 6a b4 05 ec',
                    ],
                ],
            ], 200),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [
            [
                'type' => 'TLSA',
                'name' => '_25._tcp.ms01.gyms.software',
                'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
            ],
        ]);

        $this->assertTrue($result['ready']);
        $this->assertSame(['verified'], $result['statuses']);
        $this->assertSame([], $result['missing_records']);
    }

    public function test_tlsa_doh_failure_never_retries_without_certificate_verification(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::failedConnection(
                'cURL error 60: SSL certificate problem'
            ),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [
            [
                'type' => 'TLSA',
                'name' => '_25._tcp.ms01.gyms.software',
                'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
            ],
        ]);

        $this->assertFalse($result['ready']);
        $this->assertSame('doh_tls_certificate_error', $result['diagnostics'][0]['code']);
        Http::assertSentCount(1);
    }

    public function test_tlsa_doh_timeout_returns_a_stable_diagnostic(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::failedConnection(
                'Operation timed out after 5000 milliseconds'
            ),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [[
            'type' => 'TLSA',
            'name' => '_25._tcp.ms01.gyms.software',
            'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
        ]]);

        $this->assertFalse($result['ready']);
        $this->assertSame('doh_timeout', $result['diagnostics'][0]['code']);
        Http::assertSentCount(1);
    }

    public function test_tlsa_doh_http_failure_returns_status_without_response_body(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::response([
                'error' => 'sensitive upstream response',
            ], 503),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [[
            'type' => 'TLSA',
            'name' => '_25._tcp.ms01.gyms.software',
            'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
        ]]);

        $this->assertSame([
            'code' => 'doh_http_error',
            'record_type' => 'TLSA',
            'name' => '_25._tcp.ms01.gyms.software',
            'status' => 503,
        ], $result['diagnostics'][0]);
    }

    public function test_tlsa_doh_invalid_answer_returns_a_stable_diagnostic(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::response([
                'Status' => 0,
                'Answer' => 'invalid',
            ]),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [[
            'type' => 'TLSA',
            'name' => '_25._tcp.ms01.gyms.software',
            'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
        ]]);

        $this->assertFalse($result['ready']);
        $this->assertSame('doh_invalid_answer', $result['diagnostics'][0]['code']);
    }

    public function test_it_normalizes_split_tlsa_certificate_hash_chunks(): void
    {
        Http::fake([
            'https://cloudflare-dns.com/dns-query*' => Http::response([
                'Status' => 0,
                'Answer' => [
                    [
                        'name' => '_25._tcp.ms01.gyms.software',
                        'type' => 52,
                        'TTL' => 300,
                        'data' => '3 1 1 F76D9DBF45AC53A00B97B3BD64BEC7DCB595626F40BAB1C928DBFEA5 6AB405EC',
                    ],
                ],
            ], 200),
        ]);

        $result = (new DnsRecordInspector)->inspect('gyms.software', [
            [
                'type' => 'TLSA',
                'name' => '_25._tcp.ms01.gyms.software',
                'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
            ],
        ]);

        $this->assertTrue($result['ready']);
        $this->assertSame(['verified'], $result['statuses']);
    }
}
