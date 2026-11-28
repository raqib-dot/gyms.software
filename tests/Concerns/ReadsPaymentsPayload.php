<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The payments ledger renders a React root plus a JSON payload, so assertions
 * about what staff can see read that payload rather than the markup.
 */
trait ReadsPaymentsPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function paymentsPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="payments-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The payments page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The payments payload was not valid JSON.');

        return $decoded;
    }

    /**
     * The payment detail screen ships its payload the same way.
     *
     * @return array<string, mixed>
     */
    protected function paymentDetailPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="payment-show-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The payment detail page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The payment detail payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function paymentRow(array $payload, string $reference): ?array
    {
        foreach ($payload['board']['payments'] ?? [] as $row) {
            if (($row['reference'] ?? null) === $reference) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function paymentMetric(array $payload, string $key): ?array
    {
        foreach ($payload['metrics'] ?? [] as $metric) {
            if (($metric['key'] ?? null) === $key) {
                return $metric;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function paymentMethod(array $payload, string $key): ?array
    {
        foreach ($payload['methods'] ?? [] as $method) {
            if (($method['key'] ?? null) === $key) {
                return $method;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function paymentProvider(array $payload, string $key): ?array
    {
        foreach ($payload['providers'] ?? [] as $provider) {
            if (($provider['key'] ?? null) === $key) {
                return $provider;
            }
        }

        return null;
    }
}
