<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CloudAccessControlFeaturePageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function cloud_access_urls_are_named_public_master_routes(): void
    {
        foreach (['' => 'features.access-control', '/en' => 'features.access-control.localized', '/fr' => 'features.access-control.localized'] as $prefix => $name) {
            $route = app('router')->getRoutes()->match(Request::create($prefix.'/features/cloud-access-control'));
            $this->assertSame($name, $route->getName());
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }
        $this->assertStringEndsWith('/en/features/cloud-access-control', route('features.access-control.localized', ['locale' => 'en']));
    }

    #[Test]
    public function page_has_readable_fallback_canonical_url_and_react_payload(): void
    {
        $html = view('marketing.features.cloud-access-control')->render();
        $payload = $this->payload($html);
        $this->assertStringContainsString('Cloud access control', $html);
        $this->assertStringContainsString('/features/cloud-access-control', $html);
        $this->assertStringContainsString('marketing-access-control-root', $html);
        $this->assertCount(8, $payload['copy']['features']);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        // The trial is priced per currency, the same way checkout charges it.
        $this->assertSame(OnboardingCommitmentFee::label(null), $payload['trialPrice']);
        $this->assertNotEmpty($payload['solutionsUrl']);
    }

    #[Test]
    public function closed_signups_use_the_waitlist_and_escape_payload_text(): void
    {
        $message = 'Back soon </script><script>alert("test")</script>';
        $this->signupState(false, $message);
        $html = view('marketing.features.cloud-access-control')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
        $this->assertStringContainsString('data-registration-waitlist', $html);
    }

    private function signupState(bool $open, string $message = 'Registration will reopen soon'): void
    {
        app()->instance(SignupAvailabilityService::class, new class($open, $message) extends SignupAvailabilityService {
            public function __construct(private bool $open, private string $message) {}
            public function isOpen(): bool { return $this->open; }
            public function closedMessage(): string { return $this->message; }
        });
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-access-control-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
