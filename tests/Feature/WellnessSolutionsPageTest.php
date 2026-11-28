<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WellnessSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function wellness_has_a_localized_master_route_and_shared_navigation_link(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/en/solutions/wellness-studio-management-software'));
        $this->assertSame('solutions.wellness.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());
        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.wellness.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/wellness-studio-management-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Wellness')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Wellness')['href']);
        }
    }

    #[Test]
    public function wellness_has_one_trial_action_and_searchable_studio_copy(): void
    {
        $html = view('marketing.wellness')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach (['Start 14-day trial', 'Wellness studio software that helps you', 'run every session with ease.', 'Run your wellness studio from one dashboard.', 'Make session booking effortless.', 'Keep your clients engaged.', 'Memberships and session options that fit your studio.'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertStringContainsString('marketing-wellness-root', $html);
        $this->assertStringContainsString('/en/solutions/wellness-studio-management-software', $html);
        $this->assertSame('Wellness studio management features', $payload['copy']['featuresLabel']);
    }

    #[Test]
    public function wellness_replaces_signup_with_the_safely_encoded_maintenance_message(): void
    {
        $message = 'Studios can join on Monday </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.wellness')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringContainsString(e($message), $html);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
        $this->assertStringContainsString('class="registration-waitlist-button"', $html);
        $this->assertStringContainsString('data-registration-waitlist aria-haspopup="dialog"', $html);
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
        $this->assertSame(1, preg_match('/<script id="marketing-wellness-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
