<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PersonalTrainerSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function personal_training_has_a_localized_master_route_and_shared_navigation_link(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/en/solutions/personal-trainer-software'));
        $this->assertSame('solutions.personal-training.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());
        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.personal-training.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/personal-trainer-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'PT Studio')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'PT Studio')['href']);
        }
    }

    #[Test]
    public function personal_training_has_one_trial_action_and_searchable_studio_copy(): void
    {
        $html = view('marketing.personal-training')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach (['Start 14-day trial', 'Personal training studio software that helps you manage', 'clients with ease.', 'Run your PT studio from one dashboard.', 'Make session booking effortless.', 'Keep your clients engaged.', 'Training options that fit your clients.'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertStringContainsString('marketing-personal-training-root', $html);
        $this->assertStringContainsString('/en/solutions/personal-trainer-software', $html);
        $this->assertSame('Personal training studio features', $payload['copy']['featuresLabel']);
    }

    #[Test]
    public function personal_training_replaces_signup_with_the_safely_encoded_maintenance_message(): void
    {
        $message = 'Studios can join on Monday </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.personal-training')->render();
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
        $this->assertSame(1, preg_match('/<script id="marketing-personal-training-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
