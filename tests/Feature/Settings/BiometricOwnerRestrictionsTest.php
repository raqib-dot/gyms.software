<?php

namespace Tests\Feature\Settings;

use App\Http\Controllers\SettingsController;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Tests\TestCase;

class BiometricOwnerRestrictionsTest extends TestCase
{
    public function test_owner_integrations_view_does_not_render_biometric_save_form(): void
    {
        $content = file_get_contents(dirname(__DIR__, 3) . '/resources/views/settings/integrations.blade.php');

        $this->assertIsString($content);
        $this->assertStringNotContainsString("settings.integrations.biometric.update", $content);
        $this->assertStringNotContainsString("pages/settings_integrations.biometric.save", $content);
    }

    public function test_the_access_page_engine_card_renders_locked_biometric_fields(): void
    {
        // The Biometric Service Engine card lives on Settings → Access now.
        // It stays read-only for gym owners: no editable inputs, no submit.
        $engineCard = file_get_contents(dirname(__DIR__, 3) . '/resources/js/settings-access/components/EngineCard.jsx');

        $this->assertIsString($engineCard);
        $this->assertStringContainsString('readOnly', $engineCard);
        $this->assertStringContainsString('Platform support manages these values.', $engineCard);
        $this->assertStringNotContainsString('type="submit"', $engineCard);

        // And the reveal control the card uses never lets a value be edited.
        $ui = file_get_contents(dirname(__DIR__, 3) . '/resources/js/settings-access/components/ui.jsx');

        $this->assertIsString($ui);
        $this->assertStringContainsString('export function SecretValue', $ui);
        $this->assertStringContainsString('readOnly', $ui);
    }

    public function test_update_biometric_redirects_with_error_for_manage_gym_users(): void
    {
        session()->start();

        $request = Request::create('/settings/integrations/biometric', 'PUT', [
            'biometric_url' => 'https://changed.example.com',
            'biometric_api_key' => 'new-api-key',
            'cloudflare_access_client_id' => 'cf-client',
            'cloudflare_access_client_secret' => 'cf-secret',
        ]);
        $request->headers->set('referer', route('settings.integrations'));
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(static fn () => new class
        {
            public int $gym_id = 1;

            public function canManageGym(): bool
            {
                return true;
            }
        });

        /** @var SettingsController $controller */
        $controller = app(SettingsController::class);
        $response = $controller->updateBiometric($request);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(route('settings.integrations'), $response->getTargetUrl());
        $this->assertSame(
            'Biometric Service Engine settings are managed by platform support.',
            session('error')
        );
    }
}
