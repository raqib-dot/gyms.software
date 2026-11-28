<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The membership plans page renders a React root plus a JSON payload, so
 * assertions about what staff can see read that payload rather than the markup.
 */
trait ReadsPlansPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function plansPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="plans-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The plans page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The plans payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function planRow(array $board, string $name): ?array
    {
        foreach ($board['plans'] ?? [] as $plan) {
            if (($plan['name'] ?? null) === $name) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function planMetric(array $board, string $key): ?array
    {
        foreach ($board['metrics'] ?? [] as $metric) {
            if (($metric['key'] ?? null) === $key) {
                return $metric;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, string>
     */
    protected function planTerms(array $plan): array
    {
        $terms = [];

        foreach ($plan['terms'] ?? [] as $term) {
            $terms[$term['label']] = $term['value'];
        }

        return $terms;
    }
}
