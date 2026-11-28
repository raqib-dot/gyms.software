<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A small stand-in for the GoCardless Pro SDK, used when the SDK is not
 * installed or services.gocardless.force_http_client is on. Each resource
 * takes the same ['params' => [...], 'headers' => [...]] arrays as the SDK
 * and returns plain objects shaped like the API resource.
 */
class GoCardlessHttpClient
{
    public function __construct(
        private readonly string $accessToken,
        private readonly string $baseUrl
    ) {}

    public function billingRequests(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/billing_requests', 'billing_requests');
    }

    public function billingRequestFlows(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/billing_request_flows', 'billing_request_flows');
    }

    public function subscriptions(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/subscriptions', 'subscriptions');
    }

    public function mandates(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/mandates', 'mandates');
    }

    public function payments(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/payments', 'payments');
    }

    public function refunds(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/refunds', 'refunds');
    }

    public function instalmentSchedules(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/instalment_schedules', 'instalment_schedules');
    }

    public function customers(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/customers', 'customers');
    }

    public function customerBankAccounts(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/customer_bank_accounts', 'customer_bank_accounts');
    }

    public function creditors(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/creditors', 'creditors');
    }

    public function events(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/events', 'events');
    }

    public function outboundPayments(): GoCardlessHttpResource
    {
        return new GoCardlessHttpResource($this, '/outbound_payments', 'outbound_payments');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function requestResource(string $method, string $path, string $resourceKey, array $payload = []): object
    {
        $params = $payload['params'] ?? [];
        if (!is_array($params)) {
            $params = [];
        }

        $request = $this->pendingRequest($payload['headers'] ?? []);
        $url = rtrim($this->baseUrl, '/') . $path;
        $response = match (strtolower($method)) {
            'get' => $request->get($url, $params),
            'put' => $request->put($url, $this->wrapResourceParams($params, $resourceKey)),
            default => $request->post($url, $this->wrapResourceParams($params, $resourceKey)),
        };

        return $this->resourceFromResponse($response, $resourceKey);
    }

    /**
     * GET a list endpoint. Returns an object with `records` (the resources)
     * and `after` (the cursor for the next page, or null), like the SDK's
     * ListResponse.
     *
     * @param  array<string, mixed>  $payload
     */
    public function requestList(string $path, string $resourceKey, array $payload = []): object
    {
        $params = $payload['params'] ?? [];
        $response = $this->pendingRequest($payload['headers'] ?? [])
            ->get(rtrim($this->baseUrl, '/') . $path, is_array($params) ? $params : []);

        $this->throwUnlessSuccessful($response);

        $records = $response->json($resourceKey);

        return (object) [
            'records' => array_map(fn (mixed $record): object => $this->toObject($record), is_array($records) ? $records : []),
            'after' => $response->json('meta.cursors.after'),
        ];
    }

    /**
     * POST an /actions/... endpoint, which expects a {"data": {...}} body
     * rather than a resource-keyed one.
     *
     * @param  array<string, mixed>  $payload
     */
    public function requestAction(string $path, string $resourceKey, array $payload = []): object
    {
        $params = $payload['params'] ?? [];

        $response = $this->pendingRequest($payload['headers'] ?? [])
            ->post(rtrim($this->baseUrl, '/') . $path, ['data' => (object) (is_array($params) ? $params : [])]);

        return $this->resourceFromResponse($response, $resourceKey);
    }

    private function pendingRequest(mixed $extraHeaders): \Illuminate\Http\Client\PendingRequest
    {
        $headers = ['GoCardless-Version' => '2015-07-06'];
        if (is_array($extraHeaders)) {
            $headers = array_merge($headers, $extraHeaders);
        }

        return Http::acceptJson()
            ->timeout(20)
            ->withToken($this->accessToken)
            ->withHeaders($headers);
    }

    private function throwUnlessSuccessful(\Illuminate\Http\Client\Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $message = trim((string) ($response->json('error.message') ?? $response->json('errors.0.message') ?? ''));
        $suffix = $message !== '' ? ' ' . $message : '';
        throw new RuntimeException('GoCardless API request failed (HTTP ' . $response->status() . ').' . $suffix);
    }

    private function resourceFromResponse(\Illuminate\Http\Client\Response $response, string $resourceKey): object
    {
        $this->throwUnlessSuccessful($response);

        $json = $response->json();
        if (!is_array($json)) {
            throw new RuntimeException('GoCardless API returned an invalid JSON payload.');
        }

        $resource = $json[$resourceKey] ?? null;
        if ($resource === null) {
            throw new RuntimeException('GoCardless API response did not include "' . $resourceKey . '".');
        }

        return $this->toObject($resource);
    }

    private function toObject(mixed $value): object
    {
        if (!is_array($value)) {
            return (object) [];
        }

        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function wrapResourceParams(array $params, string $resourceKey): array
    {
        if (array_key_exists($resourceKey, $params)) {
            return $params;
        }

        return [
            $resourceKey => $params,
        ];
    }
}
