<?php

namespace App\Services;

/**
 * One GoCardless API resource for GoCardlessHttpClient. Method names and
 * arguments follow the GoCardless Pro SDK services, so callers work the same
 * whichever client the factory returned.
 */
class GoCardlessHttpResource
{
    public function __construct(
        private readonly GoCardlessHttpClient $client,
        private readonly string $path,
        private readonly string $resourceKey,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(array $payload = []): object
    {
        return $this->client->requestResource('post', $this->path, $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function get(string $id, array $payload = []): object
    {
        return $this->client->requestResource('get', $this->path . '/' . rawurlencode($id), $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function list(array $payload = []): object
    {
        return $this->client->requestList($this->path, $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(string $id, array $payload = []): object
    {
        return $this->client->requestResource('put', $this->path . '/' . rawurlencode($id), $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function cancel(string $id, array $payload = []): object
    {
        return $this->action($id, 'cancel', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function retry(string $id, array $payload = []): object
    {
        return $this->action($id, 'retry', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function pause(string $id, array $payload = []): object
    {
        return $this->action($id, 'pause', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function resume(string $id, array $payload = []): object
    {
        return $this->action($id, 'resume', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function reinstate(string $id, array $payload = []): object
    {
        return $this->action($id, 'reinstate', $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function approve(string $id, array $payload = []): object
    {
        return $this->action($id, 'approve', $payload);
    }

    /**
     * Instalment schedule with explicit dates and amounts.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createWithDates(array $payload = []): object
    {
        return $this->create($payload);
    }

    /**
     * Instalment schedule described by a start date, interval and amounts.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createWithSchedule(array $payload = []): object
    {
        return $this->create($payload);
    }

    /**
     * Outbound payment that withdraws funds to the creditor's own account.
     * Named withdraw(), and sent as {"data": {...}}, as the SDK does.
     *
     * @param  array<string, mixed>  $payload
     */
    public function withdraw(array $payload = []): object
    {
        return $this->client->requestAction($this->path . '/withdrawal', $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function stats(array $payload = []): object
    {
        return $this->client->requestResource('get', $this->path . '/stats', $this->resourceKey, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function action(string $id, string $action, array $payload): object
    {
        return $this->client->requestAction(
            $this->path . '/' . rawurlencode($id) . '/actions/' . $action,
            $this->resourceKey,
            $payload,
        );
    }
}
