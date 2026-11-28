<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GymSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function gym_solution_has_a_localized_master_route_and_navigation_destination(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/en/solutions/gyms'));
        $this->assertSame('solutions.gyms.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());

        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.gyms.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/gyms', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Gym')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Gym')['href']);
        }
    }

    #[Test]
    public function page_has_one_trial_action_and_searchable_owner_copy_before_react_loads(): void
    {
        $html = view('marketing.gyms')->render();
        $payload = $this->payload($html);

        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        $this->assertStringContainsString('Start 14-day trial', $html);
        $this->assertStringContainsString('Run your whole gym from one dashboard.', $html);
        $this->assertStringContainsString('Make check-ins simple.', $html);
        $this->assertStringContainsString('Keep members engaged.', $html);
        $this->assertStringContainsString('Take payments with confidence.', $html);
        $this->assertStringContainsString('marketing-gyms-root', $html);
        $this->assertStringContainsString('/en/solutions/gyms', $html);
    }

    #[Test]
    public function closed_signup_uses_the_maintenance_message_and_escapes_it_in_html_and_json(): void
    {
        $message = 'Back on Monday </script><script>alert("test")</script> & ready to help.';
        $this->signupState(false, $message);
        $html = view('marketing.gyms')->render();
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
        $this->assertSame(1, preg_match('/<script id="marketing-gyms-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
