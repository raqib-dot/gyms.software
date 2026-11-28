<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FitnessSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function fitness_has_a_localized_master_route_and_shared_navigation_link(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/en/solutions/fitness-studio-management-software'));
        $this->assertSame('solutions.fitness.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());
        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.fitness.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/fitness-studio-management-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Fitness Studio')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Fitness Studio')['href']);
        }
    }

    #[Test]
    public function fitness_has_one_trial_action_and_searchable_studio_copy(): void
    {
        $html = view('marketing.fitness')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach (['Fitness studio software that helps you', 'run every workout with ease.', 'Run your fitness studio from one dashboard.', 'Make class booking effortless.', 'Keep your members engaged.', 'Sell memberships, training packages and services with confidence.'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertSame(route('contact.localized', ['locale' => 'en']), $payload['contactUrl']);
        $this->assertStringContainsString('marketing-fitness-root', $html);
        $this->assertStringContainsString('/en/solutions/fitness-studio-management-software', $html);
    }

    #[Test]
    public function fitness_respects_closed_signup_and_escapes_the_message(): void
    {
        $message = 'Back soon </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.fitness')->render();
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
        $this->assertSame(1, preg_match('/<script id="marketing-fitness-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
