<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenantHost;
use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use App\Support\Marketing\HeaderNavigation;
use App\Support\TenantHostContext;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MartialArtsSolutionsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag);
        $this->signupState(true);
    }

    #[Test]
    public function martial_arts_has_localized_routes_navigation_and_sitemap_entries(): void
    {
        $routes = app('router')->getRoutes();
        $localized = $routes->match(Request::create('/en/solutions/mixed-martial-arts-mma-gym-software'));
        $this->assertSame('solutions.martial-arts.localized', $localized->getName());
        $this->assertContains('route.surface:master', $localized->gatherMiddleware());

        $legacy = $routes->match(Request::create('/solutions/mixed-martial-arts-mma-gym-software'));
        $this->assertSame('solutions.martial-arts', $legacy->getName());
        $this->assertSame(route('solutions.martial-arts.localized', ['locale' => 'en']), $legacy->run()->getTargetUrl());

        foreach (['en', 'fr'] as $locale) {
            $url = route('solutions.martial-arts.localized', ['locale' => $locale]);
            $this->assertStringEndsWith('/'.$locale.'/solutions/mixed-martial-arts-mma-gym-software', $url);
            $footer = collect(FooterNavigation::groups($locale))->firstWhere('title', 'Solutions');
            $this->assertSame($url, collect($footer['links'])->firstWhere('label', 'Martial Arts')['href']);
            $menu = HeaderNavigation::menus($locale)['solutions'];
            $this->assertSame($url, collect($menu['groups'][0]['links'])->firstWhere('label', 'Martial Arts')['href']);
        }

        config(['cluster.node_role' => 'admin', 'cluster.admin_url' => config('app.url')]);
        $this->withoutMiddleware(ResolveTenantHost::class);
        $this->app->instance(TenantHostContext::class, TenantHostContext::master('localhost'));
        $this->get('/sitemap-solutions.xml')
            ->assertOk()
            ->assertSee('/en/solutions/mixed-martial-arts-mma-gym-software', false);
    }

    #[Test]
    public function page_has_martial_arts_copy_canonical_and_one_signup_action(): void
    {
        $html = view('marketing.martial-arts')->render();
        $payload = $this->payload($html);

        $this->assertTrue($payload['signup']['open']);
        $this->assertSame(route('register'), $payload['signup']['url']);
        $this->assertSame(1, substr_count($html, 'href="'.route('register').'"'));
        foreach ([
            'Martial arts gym software that helps you',
            'run every class with confidence.',
            'Run your martial arts academy from one dashboard.',
            'Track belt and grade progression.',
            'Keep students and families engaged.',
        ] as $copy) {
            $this->assertStringContainsString($copy, $html);
        }
        $this->assertCount(7, $payload['copy']['features']);
        $this->assertSame(route('contact.localized', ['locale' => 'en']), $payload['contactUrl']);
        $this->assertStringContainsString('marketing-martial-arts-root', $html);
        $this->assertStringContainsString('/en/solutions/mixed-martial-arts-mma-gym-software', $html);
    }

    #[Test]
    public function closed_signup_is_escaped_and_does_not_link_to_registration(): void
    {
        $message = 'Back soon </script><script>alert("test")</script> & welcome.';
        $this->signupState(false, $message);
        $html = view('marketing.martial-arts')->render();
        $payload = $this->payload($html);

        $this->assertFalse($payload['signup']['open']);
        $this->assertSame($message, $payload['signup']['closedMessage']);
        $this->assertStringContainsString(e($message), $html);
        $this->assertStringNotContainsString($message, $html);
        $this->assertStringNotContainsString('href="'.route('register').'"', $html);
    }

    private function signupState(bool $open, string $message = 'Registration will reopen soon'): void
    {
        app()->instance(SignupAvailabilityService::class, new class($open, $message) extends SignupAvailabilityService
        {
            public function __construct(private bool $open, private string $message) {}

            public function isOpen(): bool
            {
                return $this->open;
            }

            public function closedMessage(): string
            {
                return $this->message;
            }
        });
    }

    private function payload(string $html): array
    {
        $this->assertSame(1, preg_match('/<script id="marketing-martial-arts-props"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
