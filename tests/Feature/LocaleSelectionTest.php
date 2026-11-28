<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenantHost;
use App\Models\Gym;
use App\Models\User;
use App\Support\TenantHostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LocaleSelectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'localization.supported_locales' => ['en', 'es', 'pt_BR', 'fr', 'de', 'it', 'nl'],
            'localization.fallback_locale' => 'en',
            'localization.session_key' => 'app_locale',
            'localization.cookie_key' => 'app_locale',
            'localization.country_locale_map' => [
                'ES' => 'es',
                'BR' => 'pt_BR',
                'FR' => 'fr',
                'DE' => 'de',
                'IT' => 'it',
                'NL' => 'nl',
            ],
            'localization.language_locale_map' => [
                'pt' => 'pt_BR',
            ],
            'security.proxy.trust_cloudflare_headers' => true,
        ]);

        // CF-IPCountry only counts on a request from a Cloudflare edge.
        $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11']);

        Route::middleware('web')->get('/_locale-probe', function (Request $request) {
            return response()->json([
                'locale' => app()->getLocale(),
                'session_locale' => $request->session()->get('app_locale'),
            ]);
        });
    }

    public function test_guest_locale_uses_ip_country_mapping(): void
    {
        $response = $this->withHeader('CF-IPCountry', 'ES')
            ->get('/_locale-probe');

        $response->assertOk();
        $response->assertJsonPath('locale', 'es');
        // Geo detection is a guess, not a choice — it must not be persisted.
        $response->assertJsonPath('session_locale', null);
    }

    public function test_geo_detected_locale_is_re_evaluated_when_the_country_changes(): void
    {
        $first = $this->withHeader('CF-IPCountry', 'ES')
            ->get('/_locale-probe');
        $first->assertOk();
        $first->assertJsonPath('locale', 'es');

        // Same session, different country (e.g. visitor travels or uses a
        // VPN): the earlier auto-detection must not lock the locale in.
        $second = $this->withHeader('CF-IPCountry', 'FR')
            ->get('/_locale-probe');
        $second->assertOk();
        $second->assertJsonPath('locale', 'fr');
        $second->assertJsonPath('session_locale', null);
    }

    public function test_authenticated_user_preference_overrides_ip_country(): void
    {
        $gym = Gym::factory()->create([
            'locale' => 'de',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'preferred_language' => 'fr',
        ]);

        $response = $this->actingAs($user)
            ->withHeader('CF-IPCountry', 'ES')
            ->get('/_locale-probe');

        $response->assertOk();
        $response->assertJsonPath('locale', 'fr');
        // Stored in the account already — no session write needed.
        $response->assertJsonPath('session_locale', null);
    }

    public function test_gym_locale_is_used_when_user_preference_is_absent(): void
    {
        $gym = Gym::factory()->create([
            'locale' => 'de',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'preferred_language' => '',
        ]);

        $response = $this->actingAs($user)
            ->withHeader('CF-IPCountry', 'ES')
            ->get('/_locale-probe');

        $response->assertOk();
        $response->assertJsonPath('locale', 'de');
        // Gym default is not the visitor's choice — not persisted.
        $response->assertJsonPath('session_locale', null);
    }

    public function test_explicit_query_locale_overrides_user_preference_and_geo_headers(): void
    {
        $gym = Gym::factory()->create([
            'locale' => 'de',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'preferred_language' => 'fr',
        ]);

        $response = $this->actingAs($user)
            ->withHeader('CF-IPCountry', 'ES')
            ->withHeader('Accept-Language', 'de-DE,de;q=0.9')
            ->get('/_locale-probe?locale=it');

        $response->assertOk();
        $response->assertJsonPath('locale', 'it');
        $response->assertJsonPath('session_locale', 'it');
    }

    public function test_locale_switch_endpoint_persists_session_cookie_and_user_preference(): void
    {
        $gym = Gym::factory()->create([
            'locale' => 'en_GB',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'preferred_language' => 'en',
        ]);

        $response = $this->actingAs($user)
            ->from('/settings/gym')
            ->post(route('locale.update'), [
                'locale' => 'es',
                'redirect_to' => '/settings/gym',
            ]);

        $response->assertRedirect('/settings/gym');
        $response->assertSessionHas('app_locale', 'es');
        $response->assertCookie('app_locale', 'es');

        $this->assertSame('es', (string) $user->fresh()->preferred_language);

        $followUp = $this->actingAs($user->fresh())
            ->get('/_locale-probe');

        $followUp->assertOk();
        $followUp->assertJsonPath('locale', 'es');
        $followUp->assertJsonPath('session_locale', 'es');
    }

    public function test_marketing_home_page_renders_translated_content_for_selected_locale(): void
    {
        app()->setLocale('es');

        $html = view('welcome')->render();

        // The hero reads from the home-page catalogue; marketing.home.* is an
        // older set of keys the page no longer renders.
        $this->assertStringContainsString(
            e(__('home-page.text', [], 'es')['Run a more professional gym.']),
            $html
        );
        $this->assertStringContainsString(e(__('marketing-shell.text', [], 'es')['Features']), $html);
    }

    public function test_marketing_plans_page_renders_translated_content_for_selected_locale(): void
    {
        app()->setLocale('fr');

        $html = view('plans')->render();

        $this->assertStringContainsString(e(__('pricing-page.hero_heading', [], 'fr')), $html);
        $this->assertStringContainsString(e(__('pricing-page.comparison.heading', [], 'fr')), $html);
    }

    public function test_marketing_pages_render_localized_canonical_and_hreflang_links(): void
    {
        app()->setLocale('es');
        $welcomeHtml = view('welcome')->render();

        $this->assertStringContainsString(
            'rel="canonical" href="'.route('home.localized', ['locale' => 'es']).'"',
            $welcomeHtml
        );
        $this->assertStringContainsString(
            'rel="alternate" hreflang="fr" href="'.route('home.localized', ['locale' => 'fr']).'"',
            $welcomeHtml
        );

        app()->setLocale('fr');
        $plansHtml = view('plans')->render();

        $this->assertStringContainsString(
            'rel="canonical" href="'.route('pricing.localized', ['locale' => 'fr']).'"',
            $plansHtml
        );
        $this->assertStringContainsString(
            'rel="alternate" hreflang="es" href="'.route('pricing.localized', ['locale' => 'es']).'"',
            $plansHtml
        );
    }

    public function test_sitemap_includes_localized_urls_with_hreflang_alternates(): void
    {
        config(['cluster.node_role' => 'admin']);
        $this->withoutMiddleware(ResolveTenantHost::class);
        $this->app->instance(TenantHostContext::class, TenantHostContext::master('localhost'));

        $response = $this->get(route('sitemap.section', ['section' => 'pages']));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        $xml = (string) $response->getContent();
        $enHome = route('home.localized', ['locale' => 'en']);
        $esHome = route('home.localized', ['locale' => 'es']);
        $ptBrPricing = route('pricing.localized', ['locale' => 'pt-br']);

        $this->assertStringContainsString('xmlns:xhtml="http://www.w3.org/1999/xhtml"', $xml);
        $this->assertStringContainsString('<loc>'.$enHome.'</loc>', $xml);
        $this->assertStringContainsString('rel="alternate" hreflang="es" href="'.$esHome.'"', $xml);
        $this->assertStringContainsString('<loc>'.$ptBrPricing.'</loc>', $xml);
        $this->assertStringNotContainsString('<loc>'.url('/plans').'</loc>', $xml);
    }

    public function test_locale_switch_endpoint_rewrites_localized_public_paths(): void
    {
        $response = $this->post(route('locale.update'), [
            'locale' => 'fr',
            'redirect_to' => '/en/pricing',
        ]);

        $response->assertRedirect('/fr/pricing');
    }

    public function test_locale_switch_endpoint_keeps_tenant_root_path_unprefixed(): void
    {
        $this->withoutMiddleware(ResolveTenantHost::class);

        $gym = Gym::factory()->create();
        $tenantContext = TenantHostContext::tenant('acme.test', $gym, 'acme.test');
        app()->instance(TenantHostContext::class, $tenantContext);
        app()->instance('tenant_host_context', $tenantContext);

        $response = $this->post(route('locale.update'), [
            'locale' => 'fr',
            'redirect_to' => '/',
        ]);

        $response->assertRedirect('/');
    }
}
