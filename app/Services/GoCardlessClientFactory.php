<?php

namespace App\Services;

use App\Models\GymPaymentConnection;
use GoCardlessPro\Client;
use GoCardlessPro\Environment;
use InvalidArgumentException;

class GoCardlessClientFactory
{
    public function authorizationBaseUrl(string $environment): string
    {
        return match ($environment) {
            'sandbox' => (string) config('services.gocardless.authorize_base_sandbox', 'https://connect-sandbox.gocardless.com/oauth/authorize'),
            'live' => (string) config('services.gocardless.authorize_base_live', 'https://connect.gocardless.com/oauth/authorize'),
            default => throw new InvalidArgumentException('Unsupported GoCardless environment.'),
        };
    }

    public function accessTokenUrl(string $environment): string
    {
        return match ($environment) {
            'sandbox' => (string) config('services.gocardless.access_token_url_sandbox', 'https://connect-sandbox.gocardless.com/oauth/access_token'),
            'live' => (string) config('services.gocardless.access_token_url_live', 'https://connect.gocardless.com/oauth/access_token'),
            default => throw new InvalidArgumentException('Unsupported GoCardless environment.'),
        };
    }

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        $token = trim((string) $connection->access_token);
        if ($token === '') {
            throw new InvalidArgumentException('GoCardless connection does not have an access token.');
        }

        $environment = match ($connection->environment) {
            'sandbox' => 'sandbox',
            'live' => 'live',
            default => throw new InvalidArgumentException('Unsupported GoCardless environment.'),
        };

        $forceHttpClient = (bool) config('services.gocardless.force_http_client', false);
        if (!$forceHttpClient && class_exists(Client::class) && class_exists(Environment::class)) {
            return new Client([
                'access_token' => $token,
                'environment' => $environment === 'sandbox'
                    ? Environment::SANDBOX
                    : Environment::LIVE,
            ]);
        }

        $baseUrl = $environment === 'live'
            ? (string) config('services.gocardless.api_base_live', 'https://api.gocardless.com')
            : (string) config('services.gocardless.api_base_sandbox', 'https://api-sandbox.gocardless.com');

        return new GoCardlessHttpClient($token, $baseUrl);
    }
}
