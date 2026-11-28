<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BoxingSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function boxing_has_localized_routes_and_shared_navigation(): void
    {
        $routes = app('router')->getRoutes();
        $route = $routes->match(Request::create('/en/solutions/boxing-gym-management-software'));
        $this->assertSame('solutions.boxing.localized', $route->getName());
        $this->assertContains('route.surface:master', $route->gatherMiddleware());
        $legacy = $routes->match(Request::create('/solutions/boxing-gym-management-software'));
        $this->assertSame('solutions.boxing', $legacy->getName());
        $this->assertSame(route('solutions.boxing.localized', ['locale' => 'en']), $legacy->run()->getTargetUrl());
        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.boxing.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/boxing-gym-management-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Boxing Studio')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Boxing Studio')['href']);
        }
    }

    #[Test]
    public function page_has_searchable_content_canonical_and_one_signup_action(): void
    {
        $html = view('marketing.boxing')->render();
        $payload = $this->payload($html);
        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach (['Boxing studio software that helps you', 'run every session with confidence.', 'Run your boxing studio from one dashboard.', 'Make class booking effortless.', 'Keep your members engaged.'] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertCount(7, $payload['copy']['features']);
        $this->assertStringContainsString('>Book demo</a>', $html);
        $this->assertSame(route('contact.localized', ['locale' => 'en']), $payload['contactUrl']);
        $this->assertStringContainsString('marketing-boxing-root', $html);
        $this->assertStringContainsString('/en/solutions/boxing-gym-management-software', $html);
    }

    #[Test]
    public function closed_signup_is_escaped_and_does_not_link_to_registration(): void
    {
        $message = 'Back soon </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.boxing')->render();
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
        $this->assertSame(1, preg_match('/<script id="marketing-boxing-props"[^>]*>(.*?)<\/script>/s', $html, $matches));
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}

