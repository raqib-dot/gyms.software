<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;

/**
 * The members index renders a React root plus a JSON payload, so assertions
 * about what staff can see read that payload rather than the markup.
 */
trait ReadsMembersPayload
{
    /**
     * @return array<string, mixed>
     */
    protected function membersPayload(TestResponse $response): array
    {
        $matched = preg_match(
            '/<script[^>]*id="members-props"[^>]*>(.*?)<\/script>/s',
            $response->getContent(),
            $matches
        );

        Assert::assertSame(1, $matched, 'The members page did not render a payload.');

        $decoded = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
        Assert::assertIsArray($decoded, 'The members payload was not valid JSON.');

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function memberRow(TestResponse $response, string $name): ?array
    {
        foreach ($this->membersPayload($response)['members'] ?? [] as $member) {
            if (($member['name'] ?? null) === $name) {
                return $member;
            }
        }

        return null;
    }
}
