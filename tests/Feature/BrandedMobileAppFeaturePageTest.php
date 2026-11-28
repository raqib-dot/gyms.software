<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BrandedMobileAppFeaturePageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    }

    #[Test]
    public function localized_page_keeps_its_routes_and_supplies_app_choices_and_related_links(): void
    {
        foreach (['', '/en', '/fr'] as $prefix) {
            $route = app('router')->getRoutes()->match(Request::create($prefix.'/features/branded-mobile-app'));
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }
        app()->setLocale('fr');
        $html = view('marketing.features.branded-mobile-app')->render();
        $payload = $this->payload($html);
        $this->assertCount(2, $payload['copy']['apps']['options']);
        $this->assertSame(__('branded-mobile-app-feature.apps.body'), $payload['copy']['apps']['body']);
        $this->assertStringContainsString('mensuel', $payload['copy']['apps']['body']);
        $this->assertStringEndsWith('/fr/features/class-scheduling', $payload['relatedUrls']['classes']);
        $this->assertStringEndsWith('/fr/features/cloud-access-control', $payload['relatedUrls']['access']);
        $this->assertStringContainsString(e(__('branded-mobile-app-feature.sections.0.title')), $html);
        $this->assertStringContainsString(e(__('branded-mobile-app-feature.apps.options.1.title')), $html);
    }

    #[Test]
    public function closed_registration_keeps_the_waitlist_and_escapes_the_payload(): void
    {
        $message = 'Back soon </script><script>alert("test")</script>';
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
        $html = view('marketing.features.branded-mobile-app')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringContainsString('data-registration-waitlist', $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-branded-mobile-app-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
