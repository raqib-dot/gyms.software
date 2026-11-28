# DNS Verification Correctness Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make DNS readiness reject competing exclusive records and ensure DNS-over-HTTPS never disables TLS certificate verification.

**Architecture:** Keep `DnsRecordInspector` as the normalization and lookup boundary. Add an explicit per-type exclusivity decision when computing readiness, reduce the TLSA DoH request to one certificate-verified attempt, and return non-sensitive diagnostic reason codes for unavailable lookups.

**Tech Stack:** PHP DNS functions, Laravel HTTP client, PHPUnit

## Global Constraints

- MX, CNAME, A, and AAAA record sets are exclusive.
- TXT, NS, SRV, and TLSA record sets remain additive in this pass.
- All expected records remain required.
- Unexpected additive records remain visible in output but do not block readiness.
- DoH must never call `withoutVerifying()`.
- Preserve record normalization, ordering, and detailed result arrays.
- Report TLS certificate, timeout, HTTP-status, and invalid-answer failures with stable diagnostic codes and no raw exception message.

---

## File Structure

- Modify `app/Services/DnsRecordInspector.php`: exclusivity-aware readiness and verified-only DoH.
- Modify `tests/Unit/DnsMxInspectorTest.php`: use the current `lookupRecords()` test seam.
- Modify `tests/Feature/DnsRecordInspectorTest.php`: TLS failure and additive/exclusive cases.

### Task 1: Correct stale MX tests and specify exclusivity

**Files:**
- Modify: `tests/Unit/DnsMxInspectorTest.php`
- Modify: `tests/Feature/DnsRecordInspectorTest.php`

**Interfaces:**
- Consumes: protected `DnsRecordInspector::lookupRecords(string $name, string $type): array`.
- Produces: tests proving an extra MX/A/CNAME/AAAA record blocks readiness while extra TXT does not.

- [ ] **Step 1: Update both MX test doubles to the current lookup seam**

Replace each removed `lookupMxRecords()` anonymous class with a constructor accepting the records and return them when `$type === 'MX'`:

```php
$inspector = new class($records) extends DnsMxInspector {
    public function __construct(private readonly array $records) {}

    protected function lookupRecords(string $name, string $type): array
    {
        return $type === 'MX' ? $this->records : [];
    }
};
```

- [ ] **Step 2: Add explicit additive TXT and exclusive A cases**

```php
public function test_unrelated_txt_records_are_reported_without_blocking_readiness(): void
{
    $inspector = new class extends DnsRecordInspector {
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
): void
{
    $inspector = new class($type, $expectedValue, $unexpectedValue) extends DnsRecordInspector {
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
```

- [ ] **Step 3: Run DNS tests and verify the intended failures**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/DnsMxInspectorTest.php tests/Feature/DnsRecordInspectorTest.php --no-coverage
```

Expected: the only-record MX case passes after fixing its test seam; competing MX, A, AAAA, and CNAME readiness cases fail; additive TXT passes under current behavior.

### Task 2: Make readiness aware of exclusive record types

**Files:**
- Modify: `app/Services/DnsRecordInspector.php:32-50`

**Interfaces:**
- Produces: `unexpectedRecordsBlockReadiness(array $unexpected): bool`.

- [ ] **Step 1: Add the exclusivity helper**

```php
/** @param array<int,array<string,mixed>> $unexpected */
private function unexpectedRecordsBlockReadiness(array $unexpected): bool
{
    $exclusiveTypes = ['A', 'AAAA', 'CNAME', 'MX'];

    foreach ($unexpected as $record) {
        if (in_array(strtoupper((string) ($record['type'] ?? '')), $exclusiveTypes, true)) {
            return true;
        }
    }

    return false;
}
```

- [ ] **Step 2: Use the helper in the result**

Replace `$missing === []` with:

```php
$ready = $missing === [] && ! $this->unexpectedRecordsBlockReadiness($unexpected);
```

Pass `$ready` to `result()` and call `buildMessage($normalizedDomain, $expected, $missing, $unexpected)`. Replace the message helper with:

```php
private function buildMessage(
    string $domain,
    array $expected,
    array $missing,
    array $unexpected,
): string {
    if ($missing !== []) {
        return count($missing).' of '.count($expected)
            .' expected Mailcow DNS records are not published yet for '.$domain.'.';
    }

    if ($this->unexpectedRecordsBlockReadiness($unexpected)) {
        return 'All expected Mailcow DNS records are published, but competing exclusive DNS records must be removed for '
            .$domain.'.';
    }

    return 'All expected Mailcow DNS records are published for '.$domain.'.';
}
```

- [ ] **Step 3: Run the MX/additive tests**

Run the command from Task 1 Step 3.

Expected: all MX, A, AAAA, CNAME, and TXT readiness assertions pass.

- [ ] **Step 4: Commit record-set correctness**

```powershell
git add app/Services/DnsRecordInspector.php tests/Unit/DnsMxInspectorTest.php tests/Feature/DnsRecordInspectorTest.php
git commit -m "fix: reject competing DNS records"
```

### Task 3: Remove the insecure DoH retry

**Files:**
- Modify: `app/Services/DnsRecordInspector.php:329-349`
- Modify: `tests/Feature/DnsRecordInspectorTest.php`

**Interfaces:**
- Produces: one certificate-verified Cloudflare DoH request with a five-second timeout.

- [ ] **Step 1: Replace the insecure-retry test**

Replace `test_it_retries_tlsa_doh_lookup_without_certificate_verification_when_ca_chain_fails` with:

```php
public function test_tlsa_doh_failure_never_retries_without_certificate_verification(): void
{
    Http::fake([
        'https://cloudflare-dns.com/dns-query*' => Http::failedConnection(
            'cURL error 60: SSL certificate problem'
        ),
    ]);

    $result = (new DnsRecordInspector)->inspect('gyms.software', [[
        'type' => 'TLSA',
        'name' => '_25._tcp.ms01.gym.software',
        'value' => '3 1 1 f76d9dbf45ac53a00b97b3bd64bec7dcb595626f40bab1c928dbfea56ab405ec',
    ]]);

    $this->assertFalse($result['ready']);
    $this->assertSame('doh_tls_certificate_error', $result['diagnostics'][0]['code']);
    Http::assertSentCount(1);
}
```

- [ ] **Step 2: Run the test and verify two requests are currently sent**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/DnsRecordInspectorTest.php --filter=tlsa_doh_failure --no-coverage
```

Expected: FAIL because the current loop sends a second request using `withoutVerifying()`.

- [ ] **Step 3: Replace `requestTlsaDnsOverHttps()` with verified-only transport**

Add a property and reset it at the start of `inspect()`:

```php
/** @var list<array{code:string,record_type:string,name:string,status?:int}> */
private array $diagnostics = [];

// First line inside inspect():
$this->diagnostics = [];
```

When a non-successful DoH response is received, append `doh_http_error` with `record_type`, `name`, and integer `status`. When `Answer` is not an array, append `doh_invalid_answer`. Add `'diagnostics' => $this->diagnostics` to `result()`.

```php
private function requestTlsaDnsOverHttps(string $name): ?\Illuminate\Http\Client\Response
{
    try {
        return Http::accept('application/dns-json')
            ->timeout(5)
            ->get('https://cloudflare-dns.com/dns-query', [
                'name' => $name,
                'type' => 'TLSA',
            ]);
    } catch (\Throwable $exception) {
        $message = strtolower($exception->getMessage());
        $code = str_contains($message, 'certificate')
            || str_contains($message, 'ssl')
            || str_contains($message, 'curl error 60')
                ? 'doh_tls_certificate_error'
                : (str_contains($message, 'timed out') || str_contains($message, 'timeout')
                    ? 'doh_timeout'
                    : 'doh_transport_error');
        $this->diagnostics[] = [
            'code' => $code,
            'record_type' => 'TLSA',
            'name' => $name,
        ];
        return null;
    }
}
```

Only the stable code and queried record name enter the result; do not expose `$exception->getMessage()`.

- [ ] **Step 4: Run all DNS and unit tests**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/DnsMxInspectorTest.php tests/Feature/DnsRecordInspectorTest.php --no-coverage
php -d memory_limit=512M vendor/bin/phpunit --testsuite=Unit --no-coverage
```

Expected: DNS tests pass and the full unit suite has `203` passing tests, no errors, failures, warnings, or deprecations.

- [ ] **Step 5: Commit verified-only DNS transport**

```powershell
git add app/Services/DnsRecordInspector.php tests/Feature/DnsRecordInspectorTest.php
git commit -m "fix: keep DNS over HTTPS certificate verification"
```
