<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ValidCloudflareTurnstile implements Rule
{
    public function __construct(
        protected ?string $ipAddress = null
    ) {}

    public function passes($attribute, $value): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        if (! config('services.cloudflare_turnstile.enabled')) {
            return true;
        }

        $secret = (string) config('services.cloudflare_turnstile.secret');
        $token = is_string($value) ? trim($value) : '';

        if ($secret === '' || $token === '') {
            return false;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $this->ipAddress,
                ]);
        } catch (\Throwable $e) {
            report($e);
            return false;
        }

        if (! $response->ok()) {
            Log::warning('Cloudflare Turnstile siteverify returned an error status.', [
                'status' => $response->status(),
            ]);

            return false;
        }

        $data = $response->json();

        if (is_array($data) && ($data['success'] ?? false) === true) {
            return true;
        }

        // "timeout-or-duplicate" means the browser sent a token that was already used.
        Log::warning('Cloudflare Turnstile rejected a token.', [
            'error_codes' => is_array($data) ? ($data['error-codes'] ?? []) : [],
            'hostname' => is_array($data) ? ($data['hostname'] ?? null) : null,
        ]);

        return false;
    }

    public function message(): string
    {
        return 'Please complete the security check.';
    }
}
