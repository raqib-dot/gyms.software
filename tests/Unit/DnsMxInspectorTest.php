<?php

namespace Tests\Unit;

use App\Services\DnsMxInspector;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DnsMxInspectorTest extends TestCase
{
    #[Test]
    public function it_marks_dns_ready_when_the_expected_mx_record_is_the_only_live_record(): void
    {
        $records = [[
            'type' => 'MX',
            'name' => 'reply.example.com',
            'value' => 'inbound-smtp.eu-west-2.amazonaws.com',
            'priority' => 10,
        ]];

        $inspector = new class($records) extends DnsMxInspector
        {
            public function __construct(private readonly array $records) {}

            protected function lookupRecords(string $name, string $type): array
            {
                return $type === 'MX' ? $this->records : [];
            }
        };

        $status = $inspector->inspect('reply.example.com', [[
            'type' => 'MX',
            'name' => 'reply.example.com',
            'value' => 'inbound-smtp.eu-west-2.amazonaws.com',
            'priority' => 10,
        ]]);

        $this->assertTrue($status['ready']);
        $this->assertSame([], $status['missing_records']);
        $this->assertSame([], $status['unexpected_records']);
    }

    #[Test]
    public function it_flags_extra_competing_mx_records(): void
    {
        $records = [
            [
                'type' => 'MX',
                'name' => 'example.com',
                'value' => 'inbound-smtp.eu-west-2.amazonaws.com',
                'priority' => 10,
            ],
            [
                'type' => 'MX',
                'name' => 'example.com',
                'value' => 'mx.zoho.com',
                'priority' => 20,
            ],
        ];

        $inspector = new class($records) extends DnsMxInspector
        {
            public function __construct(private readonly array $records) {}

            protected function lookupRecords(string $name, string $type): array
            {
                return $type === 'MX' ? $this->records : [];
            }
        };

        $status = $inspector->inspect('example.com', [[
            'type' => 'MX',
            'name' => 'example.com',
            'value' => 'inbound-smtp.eu-west-2.amazonaws.com',
            'priority' => 10,
        ]]);

        $this->assertFalse($status['ready']);
        $this->assertSame([], $status['missing_records']);
        $this->assertCount(1, $status['unexpected_records']);
        $this->assertSame('mx.zoho.com', data_get($status, 'unexpected_records.0.value'));
    }
}
