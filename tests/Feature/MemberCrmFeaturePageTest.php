<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberCrmFeaturePageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    }

    #[Test]
    public function member_crm_keeps_public_routes_and_localized_links_in_its_payload(): void
    {
        foreach (['', '/en', '/fr'] as $prefix) {
            $route = app('router')->getRoutes()->match(Request::create($prefix.'/features/member-crm'));
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }
        app()->setLocale('fr');
        $html = view('marketing.features.member-crm')->render();
        $payload = $this->payload($html);
        $this->assertStringEndsWith('/fr/features/branded-mobile-app', $payload['relatedUrls']['mobile']);
        $this->assertStringEndsWith('/fr/features/cloud-access-control', $payload['relatedUrls']['access']);
        $this->assertSame(__('member-crm-feature'), $payload['copy']);
        $this->assertStringContainsString(e(__('member-crm-feature.hero.highlight')), $html);
        $this->assertStringContainsString(e(__('member-crm-feature.sections.0.title')), $html);
        $this->assertCount(6, $payload['copy']['features']);
        $this->assertCount(5, $payload['copy']['sections']);
        $this->assertStringContainsString('href="'.route('contact.localized', ['locale' => 'fr']).'">'.e(__('member-crm-feature.sections.3.link')), $html);
        $this->assertStringContainsString('href="'.$payload['relatedUrls']['mobile'].'">'.e(__('member-crm-feature.sections.4.link')), $html);
    }

    #[Test]
    public function closed_registration_retains_waitlist_and_safe_json(): void
    {
        $message = 'Reopening soon </script><script>alert("test")</script>';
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
        $html = view('marketing.features.member-crm')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringContainsString('data-registration-waitlist', $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-member-crm-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
