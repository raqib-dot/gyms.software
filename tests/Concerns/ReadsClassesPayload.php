<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The classes index renders a React root plus a JSON payload, so assertions
 * about what staff can see read that payload rather than the markup.
 */
trait ReadsClassesPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function classesPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="classes-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The classes page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The classes payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function sessionRow(array $board, string $name): ?array
    {
        foreach ($board['sessions'] ?? [] as $session) {
            if (($session['name'] ?? null) === $name) {
                return $session;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function metricRow(array $board, string $id): ?array
    {
        foreach ($board['metrics'] ?? [] as $metric) {
            if (($metric['id'] ?? null) === $id) {
                return $metric;
            }
        }

        return null;
    }
}
