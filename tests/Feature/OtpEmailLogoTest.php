<?php

namespace Tests\Feature;

use App\Models\Gym;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OtpEmailLogoTest extends TestCase
{
    #[Test]
    public function gym_owner_registration_otp_email_embeds_the_white_platform_logo(): void
    {
        $message = $this->fakeEmbeddingMessage();

        $html = view('emails.gym-owner-registration-otp', [
            'message' => $message,
            'otpCode' => '123456',
            'expiresInMinutes' => 10,
            'brandLogoUrl' => 'https://gyms.software/images/logo-black.png',
        ])->render();

        $this->assertStringEndsWith('images/logo-white.png', $message->embeddedPath);
        $this->assertStringContainsString('src="cid:otp-logo"', $html);
        $this->assertStringContainsString('width="148"', $html);
        $this->assertStringContainsString('height="69"', $html);
    }

    #[Test]
    public function kiosk_registration_otp_email_embeds_the_gym_logo(): void
    {
        $message = $this->fakeEmbeddingMessage();
        Storage::fake('local');
        $gym = (new Gym)->forceFill(['id' => 7, 'name' => 'Demo Gym', 'slug' => 'demo', 'logo_path' => 'gyms/7/logo.png']);
        Storage::disk('local')->put($gym->logo_path, file_get_contents(public_path('images/logo-blue.png')));

        $html = view('emails.kiosk-registration-otp', [
            'message' => $message,
            'gym' => $gym,
            'otpCode' => '123456',
            'expiresInMinutes' => 10,
        ])->render();

        $this->assertStringEndsWith('gyms/7/logo.png', $message->embeddedPath);
        $this->assertStringContainsString('src="cid:otp-logo"', $html);
        $this->assertStringContainsString('alt="Demo Gym"', $html);
        $this->assertStringContainsString('class="email-shell"', $html);
    }

    private function fakeEmbeddingMessage(): object
    {
        return new class
        {
            public string $embeddedPath = '';

            public function embed(string $path): string
            {
                $this->embeddedPath = str_replace('\\', '/', $path);

                return 'cid:otp-logo';
            }
        };
    }
}
