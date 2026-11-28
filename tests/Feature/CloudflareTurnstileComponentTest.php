<?php

namespace Tests\Feature;

use App\Rules\ValidCloudflareTurnstile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CloudflareTurnstileComponentTest extends TestCase
{
    #[Test]
    public function the_sign_in_widget_is_rendered_explicitly_so_the_form_can_wait_for_it(): void
    {
        // The widget only renders outside local and testing.
        app()->instance('env', 'production');
        config()->set('services.cloudflare_turnstile', ['enabled' => true, 'sitekey' => '0xTESTSITEKEY', 'secret' => 'test']);

        $html = Blade::render('<form method="POST"><x-cloudflare-turnstile /></form>');

        $this->assertStringContainsString('turnstile/v0/api.js?render=explicit&amp;onload=gymSoftwareTurnstileReady', $html);
        $this->assertStringContainsString('window.gymSoftwareTurnstileReady = function', $html);
        $this->assertStringContainsString('data-sitekey="0xTESTSITEKEY"', $html);
        $this->assertStringContainsString('data-turnstile-wait', $html);
        // The implicit auto-render class would render a second, unmanaged widget.
        $this->assertStringNotContainsString('class="cf-turnstile"', $html);
    }

    #[Test]
    public function the_widget_stays_out_of_local_and_testing(): void
    {
        config()->set('services.cloudflare_turnstile', ['enabled' => true, 'sitekey' => '0xTESTSITEKEY', 'secret' => 'test']);

        $html = Blade::render('<form method="POST"><x-cloudflare-turnstile /></form>');

        $this->assertStringNotContainsString('challenges.cloudflare.com', $html);
    }

    #[Test]
    public function a_rejected_token_logs_what_cloudflare_said(): void
    {
        app()->instance('env', 'production');
        config()->set('services.cloudflare_turnstile', ['enabled' => true, 'sitekey' => 'test', 'secret' => 'test']);
        Http::fake(['challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response([
            'success' => false,
            'error-codes' => ['timeout-or-duplicate'],
            'hostname' => 'gyms.software',
        ])]);
        Log::spy();

        $this->assertFalse((new ValidCloudflareTurnstile('203.0.113.9'))->passes('cf-turnstile-response', 'spent-token'));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $message === 'Cloudflare Turnstile rejected a token.'
                && $context['error_codes'] === ['timeout-or-duplicate']
                && $context['hostname'] === 'gyms.software')
            ->once();
    }
}
