<?php

namespace Tests\Feature;

use App\Http\Requests\RegistrationWaitlistRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class RegistrationWaitlistLocalizationTest extends TestCase
{
    public function test_missing_and_rejected_security_tokens_use_the_active_waitlist_language(): void
    {
        app()->instance('env', 'production');
        app()->setLocale('fr');
        config()->set('services.cloudflare_turnstile', [
            'enabled' => true,
            'sitekey' => 'test-site-key',
            'secret' => 'test-secret',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => false]),
        ]);
        $translated = 'Veuillez effectuer la vérification de sécurité avant l’envoi.';
        app('translator')->addLines(['marketing-waitlist.text' => [
            'Please complete the security check before sending.' => $translated,
        ]], 'fr');

        $request = new RegistrationWaitlistRequest;
        foreach ([null, 'rejected-token'] as $token) {
            $validator = Validator::make([
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'email' => 'ada@example.test',
                'cf-turnstile-response' => $token,
            ], $request->rules(), $request->messages(), $request->attributes());

            $this->assertFalse($validator->passes());
            $this->assertSame([$translated], $validator->errors()->get('cf-turnstile-response'));
        }
        Http::assertSentCount(1);
    }
}
