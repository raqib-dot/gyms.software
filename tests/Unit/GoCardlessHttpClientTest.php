<?php

namespace Tests\Unit;

use App\Services\GoCardlessHttpClient;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GoCardlessHttpClientTest extends TestCase
{
    public function test_billing_request_create_wraps_payload_in_billing_requests_envelope(): void
    {
        Http::fake([
            'https://api-sandbox.gocardless.com/billing_requests' => Http::response([
                'billing_requests' => [
                    'id' => 'BRQ_HTTP_TEST_1',
                ],
            ], 201),
        ]);

        $client = new GoCardlessHttpClient('connected_token', 'https://api-sandbox.gocardless.com');

        $client->billingRequests()->create([
            'params' => [
                'mandate_request' => [
                    'scheme' => 'bacs',
                ],
            ],
        ]);

        Http::assertSent(function (HttpRequest $request): bool {
            $payload = $request->data();

            return $request->url() === 'https://api-sandbox.gocardless.com/billing_requests'
                && data_get($payload, 'billing_requests.mandate_request.scheme') === 'bacs'
                && !array_key_exists('mandate_request', $payload);
        });
    }
}
