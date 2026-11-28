<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class DnsRecordInspector
{
    /** @var list<array{code:string,record_type:string,name:string,status?:int}> */
    private array $diagnostics = [];

    /**
     * @param  array<int,array<string,mixed>>  $expectedRecords
     * @return array<string,mixed>
     */
    public function inspect(string $domain, array $expectedRecords): array
    {
        $this->diagnostics = [];

        $normalizedDomain = $this->normalizeHost($domain);
        $expected = $this->normalizeRecords($expectedRecords, $normalizedDomain);

        if ($normalizedDomain === '') {
            return $this->result(null, false, 'DNS check could not run because the domain is blank.', $expected, [], $expected, []);
        }

        if ($expected === []) {
            return $this->result($normalizedDomain, false, 'DNS check could not run because no expected records were provided.', [], [], [], []);
        }

        try {
            $actual = $this->lookupActualRecords($expected);
        } catch (\Throwable $e) {
            return $this->result($normalizedDomain, false, 'DNS lookup failed: '.$e->getMessage(), $expected, [], $expected, []);
        }

        $missing = array_values(array_filter(
            $expected,
            fn (array $record): bool => ! $this->containsRecord($actual, $record)
        ));

        $unexpected = array_values(array_filter(
            $actual,
            fn (array $record): bool => ! $this->containsRecord($expected, $record)
        ));
        $ready = $missing === [] && ! $this->unexpectedRecordsBlockReadiness($unexpected);

        return $this->result(
            $normalizedDomain,
            $ready,
            $this->buildMessage($normalizedDomain, $expected, $missing, $unexpected),
            $expected,
            $actual,
            $missing,
            $unexpected
        );
    }

    /**
     * @return array<int,string>
     */
    public function nameserversFor(string $domain): array
    {
        $normalizedDomain = $this->normalizeHost($domain);
        if ($normalizedDomain === '') {
            return [];
        }

        $records = $this->lookupRecords($normalizedDomain, 'NS');
        $nameservers = [];

        foreach ($records as $record) {
            $target = $record['target'] ?? $record['value'] ?? '';
            $target = $this->normalizeHost((string) $target);

            if ($target !== '') {
                $nameservers[] = $target;
            }
        }

        $nameservers = array_values(array_unique($nameservers));
        sort($nameservers, SORT_NATURAL);

        return $nameservers;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    protected function lookupRecords(string $name, string $type): array
    {
        if (! function_exists('dns_get_record')) {
            throw new \RuntimeException('The PHP DNS extension is not available.');
        }

        if (strtoupper($type) === 'TLSA' && ! defined('DNS_TLSA')) {
            return $this->lookupTlsaRecordsWithDnsOverHttps($name);
        }

        $records = dns_get_record($name, $this->dnsTypeConstant($type));
        if ($records === false || $records === []) {
            return [];
        }

        return $this->normalizeLookupRecords($name, $type, $records);
    }

    /**
     * @param  array<int,array<string,mixed>>  $expected
     * @return array<int,array<string,mixed>>
     */
    private function lookupActualRecords(array $expected): array
    {
        $actual = [];
        $lookedUp = [];

        foreach ($expected as $record) {
            $name = (string) ($record['name'] ?? '');
            $type = (string) ($record['type'] ?? '');
            $key = $name.'|'.$type;
            if ($name === '' || $type === '' || isset($lookedUp[$key])) {
                continue;
            }

            $lookedUp[$key] = true;
            array_push($actual, ...$this->lookupRecords($name, $type));
        }

        return $this->sortRecords($actual);
    }

    private function dnsTypeConstant(string $type): int
    {
        return match (strtoupper($type)) {
            'A' => DNS_A,
            'AAAA' => DNS_AAAA,
            'CNAME' => DNS_CNAME,
            'MX' => DNS_MX,
            'NS' => DNS_NS,
            'SRV' => DNS_SRV,
            'TLSA' => defined('DNS_TLSA') ? constant('DNS_TLSA') : throw new \InvalidArgumentException('TLSA DNS lookups require DNS over HTTPS fallback.'),
            'TXT' => DNS_TXT,
            default => throw new \InvalidArgumentException("Unsupported DNS record type {$type}."),
        };
    }

    /**
     * @param  array<int,array<string,mixed>>  $records
     * @return array<int,array<string,mixed>>
     */
    private function normalizeLookupRecords(string $name, string $type, array $records): array
    {
        $normalized = [];
        $type = strtoupper($type);

        foreach ($records as $record) {
            $value = match ($type) {
                'A' => (string) ($record['ip'] ?? ''),
                'AAAA' => (string) ($record['ipv6'] ?? ''),
                'CNAME', 'MX', 'NS', 'SRV' => (string) ($record['target'] ?? ''),
                'TLSA' => $this->tlsaRecordValue($record),
                'TXT' => is_array($record['entries'] ?? null)
                    ? implode('', $record['entries'])
                    : (string) ($record['txt'] ?? ''),
                default => '',
            };

            $candidate = $this->normalizeRecord([
                'type' => $type,
                'name' => $name,
                'value' => $value,
                'priority' => $record['pri'] ?? null,
                'weight' => $record['weight'] ?? null,
                'port' => $record['port'] ?? null,
            ], $name);

            if ($candidate !== null) {
                $normalized[] = $candidate;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int,array<string,mixed>>  $records
     * @return array<int,array<string,mixed>>
     */
    private function normalizeRecords(array $records, string $fallbackDomain): array
    {
        $normalized = [];

        foreach ($records as $record) {
            $candidate = $this->normalizeRecord($record, $fallbackDomain);
            if ($candidate !== null) {
                $normalized[] = $candidate;
            }
        }

        return $this->sortRecords($normalized);
    }

    /**
     * @param  array<string,mixed>  $record
     * @return array<string,mixed>|null
     */
    private function normalizeRecord(array $record, string $fallbackDomain): ?array
    {
        $type = strtoupper(trim((string) ($record['type'] ?? '')));
        if (! in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'SRV', 'TLSA', 'TXT'], true)) {
            return null;
        }

        $name = $this->normalizeHost((string) ($record['name'] ?? $fallbackDomain));
        $value = $this->normalizeValue($type, (string) ($record['value'] ?? ''));
        if ($name === '' || $value === '') {
            return null;
        }

        $normalized = [
            'type' => $type,
            'name' => $name,
            'value' => $value,
        ];

        $match = strtolower(trim((string) ($record['match'] ?? '')));
        if ($match !== '') {
            $normalized['match'] = $match;
        }

        if (in_array($type, ['MX', 'SRV'], true)) {
            $normalized['priority'] = (int) ($record['priority'] ?? 0);
        }

        if ($type === 'SRV') {
            $normalized['weight'] = (int) ($record['weight'] ?? 0);
            $normalized['port'] = (int) ($record['port'] ?? 0);
        }

        return $normalized;
    }

    private function normalizeValue(string $type, string $value): string
    {
        $value = trim($value, " \t\n\r\0\x0B\"'");

        if (in_array($type, ['CNAME', 'MX', 'NS', 'SRV'], true)) {
            return $this->normalizeHost($value);
        }

        if ($type === 'TLSA') {
            return $this->normalizeTlsaValue($value);
        }

        return preg_replace('/\s+/', ' ', $value) ?? $value;
    }

    private function normalizeTlsaValue(string $value): string
    {
        $value = strtolower(preg_replace('/\s+/', ' ', trim($value)) ?? trim($value));

        if (! str_starts_with($value, '\\# ')) {
            $parts = preg_split('/\s+/', $value) ?: [];
            if (count($parts) > 4
                && ctype_digit($parts[0])
                && ctype_digit($parts[1])
                && ctype_digit($parts[2])
            ) {
                $associationData = implode('', array_slice($parts, 3));
                if (ctype_xdigit($associationData)) {
                    return "{$parts[0]} {$parts[1]} {$parts[2]} {$associationData}";
                }
            }

            return $value;
        }

        $parts = preg_split('/\s+/', $value) ?: [];
        if (count($parts) < 6 || $parts[0] !== '\\#') {
            return $value;
        }

        $hexBytes = array_slice($parts, 2);
        $hex = implode('', $hexBytes);
        if (! ctype_xdigit($hex) || strlen($hex) < 8) {
            return $value;
        }

        $usage = hexdec(substr($hex, 0, 2));
        $selector = hexdec(substr($hex, 2, 2));
        $matchingType = hexdec(substr($hex, 4, 2));
        $associationData = substr($hex, 6);

        if ($associationData === '') {
            return $value;
        }

        return "{$usage} {$selector} {$matchingType} {$associationData}";
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function lookupTlsaRecordsWithDnsOverHttps(string $name): array
    {
        $response = $this->requestTlsaDnsOverHttps($name);
        if ($response === null) {
            return [];
        }

        if (! $response->successful()) {
            $this->diagnostics[] = [
                'code' => 'doh_http_error',
                'record_type' => 'TLSA',
                'name' => $name,
                'status' => $response->status(),
            ];

            return [];
        }

        $answers = $response->json('Answer');
        if (! is_array($answers)) {
            $this->diagnostics[] = [
                'code' => 'doh_invalid_answer',
                'record_type' => 'TLSA',
                'name' => $name,
            ];

            return [];
        }

        $records = [];
        foreach ($answers as $answer) {
            if (! is_array($answer) || (int) ($answer['type'] ?? 0) !== 52) {
                continue;
            }

            $candidate = $this->normalizeRecord([
                'type' => 'TLSA',
                'name' => $name,
                'value' => (string) ($answer['data'] ?? ''),
            ], $name);

            if ($candidate !== null) {
                $records[] = $candidate;
            }
        }

        return $records;
    }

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

    /**
     * @param  array<string,mixed>  $record
     */
    private function tlsaRecordValue(array $record): string
    {
        if (isset($record['data'])) {
            return (string) $record['data'];
        }

        $usage = $record['cert_usage'] ?? $record['usage'] ?? null;
        $selector = $record['selector'] ?? null;
        $matchingType = $record['matching_type'] ?? $record['mtype'] ?? null;
        $certData = $record['cert_assoc_data'] ?? $record['certificate'] ?? null;

        if ($usage !== null && $selector !== null && $matchingType !== null && $certData !== null) {
            return "{$usage} {$selector} {$matchingType} {$certData}";
        }

        return '';
    }

    private function normalizeHost(string $value): string
    {
        return strtolower(trim($value, " \t\n\r\0\x0B."));
    }

    /**
     * @param  array<int,array<string,mixed>>  $records
     * @return array<int,array<string,mixed>>
     */
    private function sortRecords(array $records): array
    {
        usort($records, fn (array $left, array $right): int => [
            $left['type'] ?? '',
            $left['name'] ?? '',
            $left['priority'] ?? -1,
            $left['weight'] ?? -1,
            $left['port'] ?? -1,
            $left['value'] ?? '',
        ] <=> [
            $right['type'] ?? '',
            $right['name'] ?? '',
            $right['priority'] ?? -1,
            $right['weight'] ?? -1,
            $right['port'] ?? -1,
            $right['value'] ?? '',
        ]);

        return array_values($records);
    }

    /**
     * @param  array<int,array<string,mixed>>  $records
     * @param  array<string,mixed>  $candidate
     */
    private function containsRecord(array $records, array $candidate): bool
    {
        foreach ($records as $record) {
            if ($this->recordMatches($record, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int,array<string,mixed>>  $unexpected
     */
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

    /**
     * @param  array<string,mixed>  $record
     * @param  array<string,mixed>  $candidate
     */
    private function recordMatches(array $record, array $candidate): bool
    {
        // A record with a 'match' prefix is an existence check: any record of
        // the same type and name whose value starts with the prefix satisfies
        // it, regardless of the suggested value. The prefix applies to the
        // OTHER side's value — the carrier's own value is just a suggestion.
        $recordPrefix = (string) ($record['match'] ?? '');
        $candidatePrefix = (string) ($candidate['match'] ?? '');
        if ($recordPrefix !== '' || $candidatePrefix !== '') {
            if (($record['type'] ?? null) !== ($candidate['type'] ?? null)
                || ($record['name'] ?? null) !== ($candidate['name'] ?? null)) {
                return false;
            }

            return ($recordPrefix === '' || str_starts_with(strtolower((string) ($candidate['value'] ?? '')), $recordPrefix))
                && ($candidatePrefix === '' || str_starts_with(strtolower((string) ($record['value'] ?? '')), $candidatePrefix));
        }

        foreach (['type', 'name', 'value', 'priority', 'weight', 'port'] as $key) {
            if (($record[$key] ?? null) !== ($candidate[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int,array<string,mixed>>  $expected
     * @param  array<int,array<string,mixed>>  $actual
     * @param  array<int,array<string,mixed>>  $missing
     * @param  array<int,array<string,mixed>>  $unexpected
     * @return array<string,mixed>
     */
    private function result(
        ?string $domain,
        bool $ready,
        string $message,
        array $expected,
        array $actual,
        array $missing,
        array $unexpected
    ): array {
        return [
            'domain' => $domain,
            'ready' => $ready,
            'message' => $message,
            'checked_at' => now()->toIso8601String(),
            'expected_records' => $expected,
            'actual_records' => $actual,
            'missing_records' => $missing,
            'unexpected_records' => $unexpected,
            'diagnostics' => $this->diagnostics,
            'statuses' => array_map(
                fn (array $record): string => $this->containsRecord($actual, $record) ? 'verified' : 'pending',
                $expected
            ),
        ];
    }

    /**
     * @param  array<int,array<string,mixed>>  $expected
     * @param  array<int,array<string,mixed>>  $missing
     * @param  array<int,array<string,mixed>>  $unexpected
     */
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
}
