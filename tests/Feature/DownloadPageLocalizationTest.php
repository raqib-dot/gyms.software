<?php

namespace Tests\Feature;

use App\Http\Controllers\PublicKioskAppDownloadController;
use App\Services\KioskAppReleaseService;
use App\Services\KioskDownloadAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DownloadPageLocalizationTest extends TestCase
{
    public function test_rejected_download_password_uses_the_page_language(): void
    {
        app()->setLocale('fr');
        app('translator')->addLines(['resources-page.text' => [
            'The download password is incorrect. Please try again.' => 'Mot de passe incorrect.',
        ]], 'fr');
        $access = new class extends KioskDownloadAccess
        {
            public function unlock(Request $request, string $password): bool
            {
                return false;
            }
        };
        $controller = new PublicKioskAppDownloadController(app(KioskAppReleaseService::class), $access);
        try {
            $controller->unlock(Request::create('/fr/resources/downloads/unlock', 'POST', ['password' => 'invalid']));
            $this->fail('Invalid password should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame(['password' => ['Mot de passe incorrect.']], $exception->errors());
        }
    }
}
