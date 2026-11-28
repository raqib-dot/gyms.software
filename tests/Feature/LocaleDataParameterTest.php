<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `?locale=` on a page link is a visitor choosing a language, and it is
 * remembered. A `locale` field that is ordinary data (the language being
 * edited in the admin translation editor, a gym's locale on a settings
 * form, a background fetch) must not switch and pin the user's own UI
 * language.
 */
class LocaleDataParameterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'localization.supported_locales' => ['en', 'es', 'fr', 'de', 'it'],
            'localization.fallback_locale' => 'en',
            'localization.session_key' => 'app_locale',
            'localization.cookie_key' => 'app_locale',
        ]);

        $probe = function (Request $request) {
            return response()->json([
                'locale' => app()->getLocale(),
                'session_locale' => $request->session()->get('app_locale'),
            ]);
        };

        Route::middleware('web')->get('/_locale-data-probe', $probe);
        Route::middleware('web')->post('/_locale-data-probe', $probe);
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'preferred_language' => 'en',
        ]);
    }

    #[Test]
    public function loading_a_language_in_the_translation_editor_does_not_switch_the_admin_ui(): void
    {
        $admin = $this->softwareAdmin();

        $response = $this->actingAs($admin)->getJson(route('admin.settings.localization.translations', [
            'locale' => 'de',
            'namespace' => 'auth',
        ]));

        $response->assertOk();
        $response->assertCookieMissing('app_locale');
        $response->assertSessionMissing('app_locale');

        $this->actingAs($admin)->get('/_locale-data-probe')
            ->assertJsonPath('locale', 'en')
            ->assertJsonPath('session_locale', null);
    }

    #[Test]
    public function exporting_a_language_does_not_switch_the_admin_ui(): void
    {
        $admin = $this->softwareAdmin();

        $response = $this->actingAs($admin)->get(route('admin.settings.localization.export', ['locale' => 'fr']));

        $response->assertOk();
        $response->assertCookieMissing('app_locale');
        $response->assertSessionMissing('app_locale');
    }

    #[Test]
    public function a_locale_field_in_a_form_body_does_not_switch_the_ui(): void
    {
        $admin = $this->softwareAdmin();

        $response = $this->actingAs($admin)->post('/_locale-data-probe', ['locale' => 'de']);

        $response->assertJsonPath('locale', 'en');
        $response->assertJsonPath('session_locale', null);
        $response->assertCookieMissing('app_locale');
    }

    #[Test]
    public function a_background_json_request_uses_the_query_locale_without_remembering_it(): void
    {
        $response = $this->getJson('/_locale-data-probe?locale=it');

        $response->assertJsonPath('locale', 'it');
        $response->assertJsonPath('session_locale', null);
        $response->assertCookieMissing('app_locale');
    }

    #[Test]
    public function a_locale_link_on_a_page_is_still_remembered(): void
    {
        $response = $this->get('/_locale-data-probe?locale=it');

        $response->assertJsonPath('locale', 'it');
        $response->assertJsonPath('session_locale', 'it');
        $response->assertCookie('app_locale', 'it');
    }
}
