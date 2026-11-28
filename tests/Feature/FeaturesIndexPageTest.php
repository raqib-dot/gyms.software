<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FeaturesIndexPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function overview_keeps_localized_routes_and_feature_destinations(): void
    {
        foreach (['/features', '/en/features', '/fr/features'] as $uri) {
            $route = app('router')->getRoutes()->match(Request::create($uri));
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }

        app()->setLocale('fr');
        $html = view('marketing.features')->render();
        $payload = $this->payload($html);
        $this->assertCount(11, $payload['categories']);
        $categories = array_column($payload['categories'], null, 'slug');
        $this->assertStringEndsWith('/fr/features/cloud-access-control', $categories['access']['href']);
        $this->assertStringEndsWith('/fr/features/membership-management-software', $categories['memberships']['href']);
        $this->assertStringEndsWith('/fr/features/billing-and-payments', $categories['billing']['href']);
        $this->assertStringEndsWith('/fr/contact', $categories['marketing']['href']);
        $this->assertStringEndsWith('/fr/contact', $categories['pos']['href']);
        $this->assertStringEndsWith('/fr/pricing', $payload['pricingUrl']);
        $this->assertStringContainsString('id="marketing-features-index-fallback"', $html);
        $this->assertStringContainsString('id="feat-multi-location"', $html);
        $this->assertStringContainsString('"@type":"ItemList"', $html);
    }

    #[Test]
    public function trial_price_and_registration_state_reach_the_page_and_fallback(): void
    {
        $html = view('marketing.features')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        // The trial is priced per currency, the same way checkout charges it.
        $this->assertSame(OnboardingCommitmentFee::label(null), $payload['trialPrice']);
        $this->assertStringContainsString(e($payload['trialPrice']).' for 14 days', $html);
        $this->assertStringNotContainsString('No credit card required', $html);
        $this->assertStringNotContainsString('per month', $html);
    }

    #[Test]
    public function closed_registration_preserves_waitlist_actions_and_escapes_json(): void
    {
        $message = 'Notify me </script><script>alert("test")</script>';
        $this->signupState(false, $message);
        $html = view('marketing.features')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'data-registration-waitlist'));
    }

    private function signupState(bool $open, string $message = 'Notify me when registration opens'): void
    {
        app()->instance(SignupAvailabilityService::class, new class($open, $message) extends SignupAvailabilityService {
            public function __construct(private bool $open, private string $message) {}
            public function isOpen(): bool { return $this->open; }
            public function closedMessage(): string { return $this->message; }
        });
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-features-index-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
