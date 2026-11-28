<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The class schedule page renders a React root plus a JSON payload, so
 * assertions about what staff can see read that payload rather than the markup.
 */
trait ReadsSchedulePayload
{
    /**
     * @return array<string, mixed>
     */
    protected function schedulePayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="class-schedule-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The class schedule page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The class schedule payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function scheduleSession(array $board, string $name): ?array
    {
        foreach ($board['sessions'] ?? [] as $session) {
            if (($session['name'] ?? null) === $name) {
                return $session;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function scheduleMetric(array $board, string $id): ?array
    {
        foreach ($board['metrics'] ?? [] as $metric) {
            if (($metric['id'] ?? null) === $id) {
                return $metric;
            }
        }

        return null;
    }
}
