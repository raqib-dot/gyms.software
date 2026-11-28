<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\Setting;
use App\Models\User;
use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class LocaleResolverTest extends TestCase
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
    }

    public function test_it_uses_explicit_locale_before_other_signals(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/?locale=it');
        $request->headers->set('CF-IPCountry', 'ES');
        $request->headers->set('Accept-Language', 'de-DE,de;q=0.9');
        $request->setUserResolver(function () {
            return new class
            {
                public string $preferred_language = 'fr';
            };
        });

        $this->assertSame('it', $resolver->resolve($request));
    }

    public function test_it_uses_user_preference_before_gym_locale_and_geo_headers(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-IPCountry', 'ES');
        $request->headers->set('Accept-Language', 'de-DE,de;q=0.9');
        $request->setUserResolver(function () {
            return new User([
                'preferred_language' => 'fr',
            ]);
        });

        $gym = new Gym();
        $gym->locale = 'de';
        app()->instance(TenantHostContext::class, TenantHostContext::tenant('acme.test', $gym, 'acme.test'));

        $this->assertSame('fr', $resolver->resolve($request));
    }

    public function test_it_maps_cloudflare_country_header_when_available(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-IPCountry', 'BR');

        $this->assertSame('pt_BR', $resolver->resolve($request));
    }

    public function test_it_uses_accept_language_when_no_other_source_is_available(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('Accept-Language', 'de-DE,de;q=0.9,en;q=0.7');

        $this->assertSame('de', $resolver->resolve($request));
    }

    public function test_it_falls_back_to_english_for_unsupported_values(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-IPCountry', 'ZZ');
        $request->headers->set('Accept-Language', 'ja-JP,ja;q=0.9');

        $this->assertSame('en', $resolver->resolve($request));
    }

    public function test_it_uses_runtime_country_locale_map_from_settings(): void
    {
        Setting::set('localization.country_locale_map', [
            'PT' => 'pt_BR',
        ], 'json');

        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-IPCountry', 'PT');

        $this->assertSame('pt_BR', $resolver->resolve($request));
    }

    public function test_it_can_disable_ip_country_resolution_via_runtime_setting(): void
    {
        Setting::set('localization.ip_country.enabled', false, 'boolean');

        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-IPCountry', 'ES');
        $request->headers->set('Accept-Language', 'de-DE,de;q=0.9');

        $this->assertSame('de', $resolver->resolve($request));
    }

    public function test_it_can_disable_accept_language_resolution_via_runtime_setting(): void
    {
        Setting::set('localization.accept_language.enabled', false, 'boolean');

        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('Accept-Language', 'de-DE,de;q=0.9');

        $this->assertSame('en', $resolver->resolve($request));
    }

    public function test_it_ignores_the_country_header_on_a_request_that_did_not_come_through_cloudflare(): void
    {
        $resolver = app(LocaleResolver::class);

        // Anyone reaching the origin directly can send both headers.
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9']);
        $request->headers->set('CF-IPCountry', 'BR');
        $request->headers->set('CF-Ray', 'forged0001-GRU');

        $this->assertNull($resolver->requestCountryCode($request));
        $this->assertSame('en', $resolver->resolve($request));
    }

    public function test_it_ignores_the_country_header_on_a_request_sent_by_a_cloudflare_worker(): void
    {
        $resolver = app(LocaleResolver::class);

        $request = $this->cloudflareRequest('/');
        $request->headers->set('CF-Worker', 'attacker.example');
        $request->headers->set('CF-IPCountry', 'BR');

        $this->assertNull($resolver->requestCountryCode($request));
    }

    /**
     * The country map is what puts a visitor in their own language before they
     * touch the switcher, so every language the switcher offers has to be some
     * country's default. A language no country points at is one only the people
     * who go looking for it will ever read.
     */
    public function test_every_published_language_is_some_country_default(): void
    {
        $shipped = require config_path('localization.php');

        $this->assertEqualsCanonicalizing(
            $shipped['supported_locales'],
            array_values(array_unique(array_values($shipped['country_locale_map'])))
        );
    }

    /**
     * The shipped table, not the stub the rest of this class works with. The
     * browser asks for English throughout: a country that maps to a locale
     * settles the question on its own, so the answer has to ignore it.
     */
    public function test_shipped_country_map_answers_in_the_local_language(): void
    {
        $shipped = require config_path('localization.php');

        config([
            'localization.supported_locales' => $shipped['supported_locales'],
            'localization.country_locale_map' => $shipped['country_locale_map'],
            'localization.language_locale_map' => $shipped['language_locale_map'],
        ]);

        $resolver = app(LocaleResolver::class);

        $expectations = [
            'JP' => 'ja', 'KR' => 'ko', 'CN' => 'zh_CN', 'TW' => 'zh_TW', 'HK' => 'zh_TW',
            'TH' => 'th', 'VN' => 'vi', 'ID' => 'id', 'MY' => 'ms', 'IN' => 'hi',
            'SA' => 'ar', 'AE' => 'ar', 'MA' => 'ar', 'PS' => 'ar',
            'BR' => 'pt_BR', 'PT' => 'pt_BR', 'AO' => 'pt_BR',
            'FR' => 'fr', 'SN' => 'fr', 'LU' => 'fr', 'HT' => 'fr',
            'DE' => 'de', 'LI' => 'de', 'IT' => 'it', 'SM' => 'it',
            'NL' => 'nl', 'SR' => 'nl', 'ES' => 'es', 'MX' => 'es', 'CU' => 'es',
            'GB' => 'en', 'US' => 'en', 'CA' => 'en',
        ];

        foreach ($expectations as $country => $expected) {
            $request = $this->cloudflareRequest('/');
            $request->headers->set('CF-IPCountry', $country);
            $request->headers->set('Accept-Language', 'en-US,en;q=0.9');

            $this->assertSame($expected, $resolver->resolve($request), "{$country} should resolve to {$expected}");
        }
    }

    /**
     * CF-IPCountry only counts on a request from a Cloudflare edge.
     */
    private function cloudflareRequest(string $uri): Request
    {
        return Request::create($uri, 'GET', [], [], [], ['REMOTE_ADDR' => '172.68.10.11']);
    }
}
