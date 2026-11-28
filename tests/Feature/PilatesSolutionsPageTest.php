<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PilatesSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function pilates_has_localized_routes_and_shared_navigation(): void
    {
        $routes = app('router')->getRoutes();
        $route = $routes->match(Request::create('/en/solutions/pilates-management-software'));
        $this->assertSame('solutions.pilates.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());
        $legacy = $routes->match(Request::create('/solutions/pilates-management-software'));
        $this->assertSame('solutions.pilates', $legacy->getName());
        $this->assertSame(route('solutions.pilates.localized', ['locale' => 'en']), $legacy->run()->getTargetUrl());
        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.pilates.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/pilates-management-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Pilates')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Pilates')['href']);
        }
    }

    #[Test]
    public function page_has_searchable_content_canonical_and_one_signup_action(): void
    {
        $html = view('marketing.pilates')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach (['Pilates studio software that helps you', 'run every class with ease.', 'Run your Pilates studio from one dashboard.', 'Make Pilates booking effortless.', 'Keep your clients engaged.'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertCount(8, $payload['copy']['features']);
        $this->assertStringContainsString('>Book demo</a>', $html);
        $this->assertSame(route('contact.localized', ['locale' => 'en']), $payload['contactUrl']);
        $this->assertStringContainsString('marketing-pilates-root', $html);
        $this->assertStringContainsString('/en/solutions/pilates-management-software', $html);
    }

    #[Test]
    public function closed_signup_is_escaped_and_does_not_link_to_registration(): void
    {
        $message = 'Back soon </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.pilates')->render();
        $payload = $this->payload($html);
        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringContainsString(e($message), $html);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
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
        $this->assertSame(1, preg_match('/<script id="marketing-pilates-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
