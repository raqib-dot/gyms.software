<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The staff page renders a React root plus a JSON payload, so assertions about
 * what an owner can see read that payload rather than the markup.
 */
trait ReadsStaffPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function staffPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="staff-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The staff page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The staff payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function staffRow(array $payload, string $name): ?array
    {
        foreach ($payload['staff'] ?? [] as $person) {
            if (($person['name'] ?? null) === $name) {
                return $person;
            }
        }

        return null;
    }
}
