<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MembershipManagementFeaturePageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function requested_membership_urls_are_public_master_routes(): void
    {
        foreach (['' => 'features.membership-management', '/en' => 'features.membership-management.localized', '/fr' => 'features.membership-management.localized'] as $prefix => $name) {
            $route = app('router')->getRoutes()->match(Request::create($prefix.'/features/membership-management-software'));
            $this->assertSame($name, $route->getName());
            $this->assertContains('route.surface:master', $route->gatherMiddleware());
        }
        $this->assertStringEndsWith('/en/features/membership-management-software', route('features.membership-management.localized', ['locale' => 'en']));
    }

    #[Test]
    public function page_has_searchable_copy_canonical_url_and_react_payload(): void
    {
        $html = view('marketing.features.membership-management-software')->render();
        $payload = $this->payload($html);
        $this->assertStringContainsString('Memberships &amp; plans', $html);
        $this->assertStringContainsString('Create and manage', $html);
        $this->assertStringContainsString('membership-management-software', $html);
        $this->assertStringContainsString('marketing-membership-management-root', $html);
        $this->assertCount(8, $payload['copy']['features']);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        // The trial is priced per currency, the same way checkout charges it.
        $this->assertSame(OnboardingCommitmentFee::label(null), $payload['trialPrice']);
    }

    #[Test]
    public function closed_signups_preserve_the_waitlist_and_escape_the_message(): void
    {
        $message = 'Back soon </script><script>alert("test")</script>';
        $this->signupState(false, $message);
        $html = view('marketing.features.membership-management-software')->render();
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
        $this->assertSame(1, preg_match('/<script id="marketing-membership-management-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
