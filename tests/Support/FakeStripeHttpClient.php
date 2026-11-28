<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for cURL inside the Stripe PHP SDK so tests can drive Stripe
 * responses without reaching the network.
 *
 * tests/TestCase.php calls Http::preventStrayRequests(), which only guards
 * Laravel's HTTP client. The Stripe SDK talks to \Stripe\HttpClient\CurlClient
 * directly, so a forgotten stub there would still dial out. Installing this
 * client closes that gap: an unmatched request fails the test instead.
 *
 * Usage:
 *
 *     $stripe = FakeStripeHttpClient::install();
 *     $stripe->stub('POST', '/v2/core/accounts', ['id' => 'acct_123']);
 *     ...
 *     $stripe->assertCalled('POST', '/v2/core/accounts');
 *
 * Call FakeStripeHttpClient::uninstall() in tearDown — the SDK holds the
 * client in a static, so it would otherwise leak into the next test.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /**
     * Canned responses keyed by "METHOD /path". A path ending in "*" matches
     * any request whose path starts with the part before it, which is how
     * requests carrying a resource id (/v1/subscriptions/sub_123) are stubbed.
     *
     * @var array<string, array{body: string, status: int}>
     */
    protected array $stubs = [];

    /**
     * Every request made, in order.
     *
     * @var array<int, array{method: string, path: string, url: string, params: array<string, mixed>, headers: array<int, string>}>
     */
    public array $requests = [];

    /**
     * Responses handed out one at a time, ahead of any stub for the same
     * request, for a call that should fail once and then succeed.
     *
     * @var array<string, array<int, array{body: string, status: int}>>
     */
    protected array $sequences = [];

    public static function install(): self
    {
        $client = new self();
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    public static function uninstall(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /**
     * @param  array<string, mixed>  $body  decoded response body; encoded on the way out
     */
    public function stub(string $method, string $path, array $body, int $status = 200): self
    {
        $this->stubs[$this->key($method, $path)] = [
            'body' => json_encode($body, JSON_THROW_ON_ERROR),
            'status' => $status,
        ];

        return $this;
    }

    /**
     * Answer the next requests to METHOD path with these, in order. Once they
     * run out, the ordinary stub answers.
     *
     * @param  array<int, array{0: array<string, mixed>, 1?: int}>  $responses  body and status pairs
     */
    public function stubSequence(string $method, string $path, array $responses): self
    {
        foreach ($responses as $response) {
            $this->sequences[$this->key($method, $path)][] = [
                'body' => json_encode($response[0], JSON_THROW_ON_ERROR),
                'status' => (int) ($response[1] ?? 200),
            ];
        }

        return $this;
    }

    /**
     * Stripe error responses are shaped differently between v1 and v2, and the
     * SDK reads the shape to pick an exception class.
     *
     * @param  array<string, mixed>  $error
     */
    public function stubError(string $method, string $path, array $error, int $status = 400): self
    {
        return $this->stub($method, $path, ['error' => $error], $status);
    }

    /**
     * {@inheritDoc}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $path = (string) (parse_url((string) $absUrl, PHP_URL_PATH) ?: '');
        $method = strtoupper((string) $method);

        $this->requests[] = [
            'method' => $method,
            'path' => $path,
            'url' => (string) $absUrl,
            'params' => is_array($params) ? $this->readStreams($params) : [],
            'headers' => is_array($headers) ? array_values($headers) : [],
        ];

        $stub = ! empty($this->sequences[$this->key($method, $path)])
            ? array_shift($this->sequences[$this->key($method, $path)])
            : ($this->stubs[$this->key($method, $path)] ?? $this->wildcardStub($method, $path));

        if ($stub === null) {
            Assert::fail(sprintf(
                'No Stripe stub for %s %s. Stub it with $stripe->stub(%s, %s, [...]).',
                $method,
                $path,
                var_export($method, true),
                var_export($path, true)
            ));
        }

        return [$stub['body'], $stub['status'], []];
    }

    /**
     * A file upload reaches here as whatever the SDK wrapped it in — a CURLFile
     * pointing at a path, or the open stream it was handed. Both are read now,
     * while the caller still has the file open: a moment later it has closed
     * the handle and deleted anything temporary, and a test could only tell
     * that some file was sent, never which one.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function readStreams(array $params): array
    {
        foreach ($params as $key => $value) {
            if ($value instanceof \CURLFile) {
                $params[$key] = (string) @file_get_contents($value->getFilename());
            } elseif (is_resource($value) && get_resource_type($value) === 'stream') {
                $params[$key] = (string) stream_get_contents($value, -1, 0);
                rewind($value);
            }
        }

        return $params;
    }

    /**
     * @return array<int, array{method: string, path: string, url: string, params: array<string, mixed>, headers: array<int, string>}>
     */
    public function requestsFor(string $method, string $path): array
    {
        $method = strtoupper($method);

        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => $request['method'] === $method && $request['path'] === $path
        ));
    }

    /**
     * @return array{method: string, path: string, url: string, params: array<string, mixed>, headers: array<int, string>}|null
     */
    public function lastRequestFor(string $method, string $path): ?array
    {
        $matches = $this->requestsFor($method, $path);

        return $matches === [] ? null : $matches[count($matches) - 1];
    }

    public function assertCalled(string $method, string $path): array
    {
        $request = $this->lastRequestFor($method, $path);

        Assert::assertNotNull($request, sprintf(
            'Expected a %s %s request to Stripe. Requests made: %s',
            strtoupper($method),
            $path,
            $this->requests === []
                ? 'none'
                : implode(', ', array_map(static fn (array $r): string => $r['method'].' '.$r['path'], $this->requests))
        ));

        return $request;
    }

    public function assertNotCalled(string $method, string $path): void
    {
        Assert::assertSame([], $this->requestsFor($method, $path), sprintf(
            'Did not expect a %s %s request to Stripe.',
            strtoupper($method),
            $path
        ));
    }

    /**
     * The Stripe-Account header the SDK sent, which is how a request is aimed
     * at a connected account.
     */
    public function accountHeaderFor(string $method, string $path): ?string
    {
        $request = $this->lastRequestFor($method, $path);
        if ($request === null) {
            return null;
        }

        foreach ($request['headers'] as $header) {
            if (stripos($header, 'Stripe-Account:') === 0) {
                return trim(substr($header, strlen('Stripe-Account:')));
            }
        }

        return null;
    }

    /**
     * @return array{body: string, status: int}|null
     */
    protected function wildcardStub(string $method, string $path): ?array
    {
        foreach ($this->stubs as $key => $stub) {
            if (!str_ends_with($key, '*')) {
                continue;
            }

            if (str_starts_with($this->key($method, $path), rtrim($key, '*'))) {
                return $stub;
            }
        }

        return null;
    }

    protected function key(string $method, string $path): string
    {
        return strtoupper($method).' '.$path;
    }
}
