<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MultiLocationFeaturePageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    }

    #[Test]
    public function localized_page_preserves_routes_and_supplies_local_preview_assets(): void
    {
        foreach (['', '/en', '/fr'] as $prefix) {
            $route = app('router')->getRoutes()->match(Request::create($prefix.'/features/multi-location'));
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }
        app()->setLocale('fr');
        $html = view('marketing.features.multi-location')->render();
        $payload = $this->payload($html);
        $this->assertCount(6, $payload['copy']['features']);
        $this->assertCount(5, $payload['copy']['sections']);
        $this->assertStringEndsWith('/fr/contact', $payload['contactUrl']);
        $this->assertArrayHasKey('locations', $payload['images']);
        $this->assertStringEndsWith('/images/features/multi-location/locations.jpg', $payload['images']['locations']);
        $this->assertStringContainsString('id="marketing-multi-location-fallback"', $html);
        $this->assertStringContainsString('id="guardrails"', $html);
        $this->assertSame(__('multi-location-feature'), $payload['copy']);
        $this->assertStringContainsString(e(__('multi-location-feature.sections.3.body')), $html);
    }

    #[Test]
    public function closed_registration_keeps_the_waitlist_and_escapes_payload_text(): void
    {
        $message = 'Notify me </script><script>alert("test")</script>';
        app()->instance(SignupAvailabilityService::class, new class($message) extends SignupAvailabilityService
        {
            public function __construct(private string $message) {}

            public function isOpen(): bool
            {
                return false;
            }

            public function closedMessage(): string
            {
                return $this->message;
            }
        });
        $html = view('marketing.features.multi-location')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
        $this->assertStringContainsString('data-registration-waitlist', $html);
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-multi-location-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
