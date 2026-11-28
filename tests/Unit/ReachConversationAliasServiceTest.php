<?php

namespace Tests\Unit;

use App\Services\ReachConversationAliasService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReachConversationAliasServiceTest extends TestCase
{
    #[Test]
    public function it_builds_reply_subdomains(): void
    {
        $service = new ReachConversationAliasService();

        $this->assertSame('reply.example.com', $service->replySubdomainForDomain('example.com'));
    }

    #[Test]
    public function generated_tokens_are_128_bit_base64url_strings(): void
    {
        $service = new ReachConversationAliasService();

        $token = $service->generateToken();
        $localPart = $service->generateLocalPart();

        $this->assertSame(22, strlen($token));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $token);
        $this->assertMatchesRegularExpression('/^c-[A-Za-z0-9_-]{22}$/', $localPart);
    }
}
