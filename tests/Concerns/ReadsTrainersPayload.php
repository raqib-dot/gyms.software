<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The trainers page renders a React root plus a JSON payload, so assertions
 * about what staff can see read that payload rather than the markup.
 */
trait ReadsTrainersPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function trainersPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="trainers-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The trainers page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The trainers payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function trainerRow(array $board, string $name): ?array
    {
        foreach ($board['trainers'] ?? [] as $trainer) {
            if (($trainer['name'] ?? null) === $name) {
                return $trainer;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>|null
     */
    protected function trainerMetric(array $board, string $id): ?array
    {
        foreach ($board['metrics'] ?? [] as $metric) {
            if (($metric['id'] ?? null) === $id) {
                return $metric;
            }
        }

        return null;
    }
}
