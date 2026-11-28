<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Real DNS checks for outbound email authentication (SPF, DKIM, DMARC)
 * on the platform's from-address domain. Results are stored so the
 * Email settings page can show the last known state without doing DNS
 * lookups on every page load.
 */
class EmailAuthenticationService
{
    public const LAST_CHECK_SETTING = 'mail.auth.last_check';

    public const DKIM_SELECTOR_SETTING = 'mail.auth.dkim_selector';

    public const DEFAULT_DKIM_SELECTOR = 'dkim';

    public function fromDomain(): string
    {
        $address = trim((string) config('mail.from.address', ''));
        $atPosition = strrpos($address, '@');
        if ($atPosition === false) {
            return '';
        }

        return strtolower(trim(substr($address, $atPosition + 1), " \t\n\r\0\x0B."));
    }

    public function dkimSelector(): string
    {
        try {
            $selector = trim((string) Setting::get(self::DKIM_SELECTOR_SETTING, self::DEFAULT_DKIM_SELECTOR));
        } catch (\Throwable) {
            $selector = self::DEFAULT_DKIM_SELECTOR;
        }

        return $selector !== '' ? $selector : self::DEFAULT_DKIM_SELECTOR;
    }

    /**
     * Run the DNS lookups now and store the result.
     *
     * @return array{domain: string, checkedAt: string, records: array<string, array{status: string, value: string, detail: string}>}
     */
    public function check(): array
    {
        $domain = $this->fromDomain();
        $checkedAt = now()->toIso8601String();

        if ($domain === '') {
            $result = [
                'domain' => '',
                'checkedAt' => $checkedAt,
                'records' => [
                    'spf' => ['status' => 'unknown', 'value' => '', 'detail' => 'Set a from email address first — the checks run against its domain.'],
                    'dkim' => ['status' => 'unknown', 'value' => '', 'detail' => 'Set a from email address first.'],
                    'dmarc' => ['status' => 'unknown', 'value' => '', 'detail' => 'Set a from email address first.'],
                ],
            ];
            $this->storeResult($result);

            return $result;
        }

        $result = [
            'domain' => $domain,
            'checkedAt' => $checkedAt,
            'records' => [
                'spf' => $this->checkSpf($domain),
                'dkim' => $this->checkDkim($domain, $this->dkimSelector()),
                'dmarc' => $this->checkDmarc($domain),
            ],
        ];

        $this->storeResult($result);

        return $result;
    }

    /**
     * The stored result of the last check, or null if none has run yet.
     *
     * @return array{domain: string, checkedAt: string, records: array<string, array{status: string, value: string, detail: string}>}|null
     */
    public function lastCheck(): ?array
    {
        try {
            $stored = Setting::get(self::LAST_CHECK_SETTING);
        } catch (\Throwable) {
            return null;
        }

        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        return is_array($stored) && isset($stored['records']) ? $stored : null;
    }

    /**
     * @return array{status: string, value: string, detail: string}
     */
    private function checkSpf(string $domain): array
    {
        try {
            $records = $this->lookupTxt($domain);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'value' => '', 'detail' => 'DNS lookup failed: '.$e->getMessage()];
        }

        foreach ($records as $record) {
            if (str_starts_with(strtolower($record), 'v=spf1')) {
                return [
                    'status' => 'valid',
                    'value' => $record,
                    'detail' => 'SPF record found on '.$domain.'.',
                ];
            }
        }

        return [
            'status' => 'missing',
            'value' => '',
            'detail' => 'No TXT record starting with v=spf1 was found on '.$domain.'.',
        ];
    }

    /**
     * @return array{status: string, value: string, detail: string}
     */
    private function checkDkim(string $domain, string $selector): array
    {
        $name = $selector.'._domainkey.'.$domain;

        try {
            $records = $this->lookupTxt($name);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'value' => '', 'detail' => 'DNS lookup failed: '.$e->getMessage()];
        }

        foreach ($records as $record) {
            $lower = strtolower($record);
            if (str_contains($lower, 'v=dkim1') || str_contains($lower, 'k=rsa') || str_contains($lower, 'p=')) {
                return [
                    'status' => 'valid',
                    'value' => $record,
                    'detail' => 'DKIM key published at '.$name.'.'.$this->describeDkimKey($record),
                ];
            }
        }

        return [
            'status' => 'missing',
            'value' => '',
            'detail' => 'No DKIM key was found at '.$name.'. Check the selector if your provider uses a different one.',
        ];
    }

    /**
     * @return array{status: string, value: string, detail: string}
     */
    private function checkDmarc(string $domain): array
    {
        $name = '_dmarc.'.$domain;

        try {
            $records = $this->lookupTxt($name);
        } catch (\Throwable $e) {
            return ['status' => 'error', 'value' => '', 'detail' => 'DNS lookup failed: '.$e->getMessage()];
        }

        foreach ($records as $record) {
            if (str_starts_with(strtolower($record), 'v=dmarc1')) {
                $policy = null;
                if (preg_match('/\bp=([a-z]+)/i', $record, $matches)) {
                    $policy = strtolower($matches[1]);
                }

                return [
                    'status' => 'valid',
                    'value' => $record,
                    'detail' => $policy !== null
                        ? 'DMARC record found with policy p='.$policy.'.'
                        : 'DMARC record found.',
                ];
            }
        }

        return [
            'status' => 'missing',
            'value' => '',
            'detail' => 'No TXT record starting with v=DMARC1 was found at '.$name.'.',
        ];
    }

    private function describeDkimKey(string $record): string
    {
        if (! preg_match('/\bp=([A-Za-z0-9+\/=]+)/', $record, $matches)) {
            return '';
        }

        $decoded = base64_decode($matches[1], true);
        if ($decoded === false || $decoded === '') {
            return '';
        }

        // DER-encoded RSA public keys are roughly 38 bytes of structure
        // around the modulus, so this yields 1024/2048/4096 for real keys.
        $bits = (int) (round((strlen($decoded) - 38) / 128) * 1024);

        return $bits >= 1024 ? " {$bits}-bit key." : '';
    }

    /**
     * @return array<int, string>
     */
    protected function lookupTxt(string $name): array
    {
        if (! function_exists('dns_get_record')) {
            throw new \RuntimeException('The PHP DNS extension is not available.');
        }

        $records = @dns_get_record($name, DNS_TXT);
        if ($records === false) {
            return [];
        }

        $values = [];
        foreach ($records as $record) {
            $value = is_array($record['entries'] ?? null)
                ? implode('', $record['entries'])
                : (string) ($record['txt'] ?? '');

            $value = trim($value);
            if ($value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function storeResult(array $result): void
    {
        try {
            Setting::set(self::LAST_CHECK_SETTING, $result, 'json');
        } catch (\Throwable) {
            // Losing the cached result only means the page shows "not checked yet".
        }
    }
}
