<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopProduct;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HardwareOrderService
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
        private readonly HardwareCheckoutService $checkout,
    ) {
    }

    /**
     * A Stripe Checkout link to pay for one of the gym's orders. Admin nodes
     * create it here; client nodes ask the admin, which holds the order.
     */
    public function checkoutUrl(Gym $gym, string $orderUuid, string $successUrl, string $cancelUrl): string
    {
        if ($this->shouldUseLocalOrders()) {
            return $this->checkout->createCheckoutSession($this->localOrder($gym, $orderUuid), $successUrl, $cancelUrl);
        }

        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->post('/api/internal/shop/hardware/orders/'.$orderUuid.'/checkout', [
                'gym_uuid' => $gym->uuid,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ]);

        if ($response->status() === 404) {
            throw (new ModelNotFoundException())->setModel(ShopOrder::class);
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            throw new \RuntimeException((string) ($response->json('message') ?? 'Unable to start card payment.'));
        }

        $url = trim((string) $response->json('checkout_url'));
        if ($url === '') {
            throw new \RuntimeException('Unable to start card payment.');
        }

        return $url;
    }

    /**
     * The owner is back from Stripe: have the order's node check the session
     * with Stripe and record the payment.
     */
    public function confirmPayment(Gym $gym, string $orderUuid, string $stripeSessionId): ShopOrder
    {
        if ($this->shouldUseLocalOrders()) {
            return $this->checkout->confirmPayment($this->localOrder($gym, $orderUuid), $stripeSessionId);
        }

        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->post('/api/internal/shop/hardware/orders/'.$orderUuid.'/confirm-payment', [
                'gym_uuid' => $gym->uuid,
                'session_id' => $stripeSessionId,
            ]);

        if ($response->status() === 404) {
            throw (new ModelNotFoundException())->setModel(ShopOrder::class);
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            throw new \RuntimeException((string) ($response->json('message') ?? 'Unable to confirm card payment.'));
        }

        $payload = $response->json('order');
        if (! is_array($payload)) {
            throw new \RuntimeException('Unable to confirm card payment.');
        }

        return $this->hydrateOrder($payload);
    }

    /**
     * One of the gym's own orders on this (admin) node.
     */
    public function localOrder(Gym $gym, string $orderUuid): ShopOrder
    {
        return ShopOrder::query()
            ->with('items')
            ->where('gym_uuid', $gym->uuid)
            ->where('uuid', $orderUuid)
            ->firstOrFail();
    }

    /**
     * @param array<int, array{id?: mixed, quantity?: mixed}> $items
     */
    public function submitOrder(Gym $gym, User $owner, array $items, ?string $customerNote = null): ShopOrder
    {
        if ($this->shouldUseLocalOrders()) {
            return $this->createLocalOrder(
                $this->gymContext($gym),
                $this->ownerContext($owner),
                $items,
                $customerNote,
                (string) config('cluster.node_id', '')
            );
        }

        $response = $this->serverConnector
            ->toAdmin()
            ->timeout(15)
            ->post('/api/internal/shop/hardware/orders', [
                'gym' => $this->gymContext($gym),
                'owner' => $this->ownerContext($owner),
                'items' => $items,
                'customer_note' => $customerNote,
                'source_node_id' => (string) config('cluster.node_id', ''),
            ]);

        if (!$response->successful() || !(bool) $response->json('success')) {
            $message = (string) ($response->json('message') ?? 'Unable to place hardware order.');
            throw ValidationException::withMessages(['items' => $message]);
        }

        $payload = $response->json('order');
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['items' => 'Unable to place hardware order.']);
        }

        return $this->hydrateOrder($payload);
    }

    /**
     * @param array<string, mixed> $gym
     * @param array<string, mixed> $owner
     * @param array<int, array{id?: mixed, quantity?: mixed}> $items
     */
    public function createLocalOrder(array $gym, array $owner, array $items, ?string $customerNote = null, ?string $sourceNodeId = null): ShopOrder
    {
        $lines = $this->validatedLines($items);
        $productIds = $lines->pluck('id')->all();
        $products = ShopProduct::query()
            ->active()
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        if ($products->count() !== count($productIds)) {
            throw ValidationException::withMessages([
                'items' => 'One or more hardware products are no longer available.',
            ]);
        }

        $currencies = $products->pluck('currency')->map(fn ($currency): string => strtoupper((string) $currency))->unique();
        if ($currencies->count() > 1) {
            throw ValidationException::withMessages([
                'items' => 'Hardware orders cannot mix currencies.',
            ]);
        }

        $currency = $currencies->first() ?: 'GBP';

        return DB::transaction(function () use ($gym, $owner, $lines, $products, $currency, $customerNote, $sourceNodeId): ShopOrder {
            $subtotal = $lines->sum(function (array $line) use ($products): float {
                $product = $products->get($line['id']);

                return round((float) $product->price * (int) $line['quantity'], 2);
            });

            $order = ShopOrder::query()->create([
                'gym_id' => $this->intOrNull($gym['id'] ?? null),
                'gym_uuid' => $this->stringOrNull($gym['uuid'] ?? null),
                'gym_name' => (string) ($gym['name'] ?? 'Unknown gym'),
                'gym_email' => $this->stringOrNull($gym['email'] ?? null),
                'gym_subdomain' => $this->stringOrNull($gym['subdomain'] ?? null),
                'owner_user_id' => $this->intOrNull($owner['id'] ?? null),
                'owner_uuid' => $this->stringOrNull($owner['uuid'] ?? null),
                'owner_name' => (string) ($owner['name'] ?? 'Unknown owner'),
                'owner_email' => (string) ($owner['email'] ?? ''),
                'status' => ShopOrder::STATUS_PENDING,
                'payment_status' => ShopOrder::PAYMENT_UNPAID,
                'currency' => $currency,
                'subtotal' => $subtotal,
                'total' => $subtotal,
                'customer_note' => $customerNote,
                'source_node_id' => $sourceNodeId,
            ]);

            $order->order_number = 'HW-'.now()->format('ymd').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
            $order->save();

            foreach ($lines as $line) {
                $product = $products->get($line['id']);
                $quantity = (int) $line['quantity'];
                $unitPrice = (float) $product->price;

                $order->items()->create([
                    'shop_product_id' => $product->id,
                    'product_uuid' => $product->uuid,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'currency' => strtoupper((string) ($product->currency ?? 'GBP')),
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'line_total' => round($unitPrice * $quantity, 2),
                    'product_snapshot' => [
                        'short_description' => $product->short_description,
                        'description' => $product->description,
                        'description_html' => $product->description_html,
                        'image_path' => $product->image_path,
                    ],
                ]);
            }

            return $order->load('items');
        });
    }

    /**
     * @return Collection<int, ShopOrder>
     */
    public function orderHistory(Gym $gym): Collection
    {
        if (! $this->shouldUseLocalOrders()) {
            try {
                $response = $this->serverConnector
                    ->toAdmin()
                    ->timeout(15)
                    ->get('/api/internal/shop/hardware/orders', [
                        'gym_uuid' => $gym->uuid,
                    ]);

                if (!$response->successful() || !(bool) $response->json('success')) {
                    return collect();
                }

                $payload = $response->json('orders');
                if (! is_array($payload)) {
                    return collect();
                }

                return collect($payload)
                    ->map(fn ($row) => is_array($row) ? $this->hydrateOrder($row) : null)
                    ->filter(fn ($order): bool => $order instanceof ShopOrder)
                    ->values();
            } catch (\Throwable) {
                return collect();
            }
        }

        return ShopOrder::query()
            ->with('items')
            ->where('gym_uuid', $gym->uuid)
            ->latest()
            ->limit(20)
            ->get();
    }

    private function shouldUseLocalOrders(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    /**
     * @param array<int, array{id?: mixed, quantity?: mixed}> $items
     * @return Collection<int, array{id: int, quantity: int}>
     */
    private function validatedLines(array $items): Collection
    {
        $lines = collect($items)
            ->map(function (array $item): ?array {
                $id = filter_var($item['id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);

                if ($id === false || $quantity === false || $id < 1 || $quantity < 1) {
                    return null;
                }

                return [
                    'id' => (int) $id,
                    'quantity' => min((int) $quantity, 99),
                ];
            })
            ->filter()
            ->groupBy('id')
            ->map(fn (Collection $group): array => [
                'id' => (int) $group->first()['id'],
                'quantity' => min((int) $group->sum('quantity'), 99),
            ])
            ->values();

        if ($lines->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'Choose at least one hardware product.',
            ]);
        }

        return $lines;
    }

    /**
     * @return array{id: int|null, uuid: string|null, name: string, email: string|null, subdomain: string|null}
     */
    private function gymContext(Gym $gym): array
    {
        return [
            'id' => $gym->id ? (int) $gym->id : null,
            'uuid' => $gym->uuid,
            'name' => (string) $gym->name,
            'email' => $gym->email,
            'subdomain' => $gym->subdomain,
        ];
    }

    /**
     * @return array{id: int|null, uuid: string|null, name: string, email: string}
     */
    private function ownerContext(User $owner): array
    {
        return [
            'id' => $owner->id ? (int) $owner->id : null,
            'uuid' => $owner->uuid,
            'name' => (string) $owner->name,
            'email' => (string) $owner->email,
        ];
    }

    private function hydrateOrder(array $payload): ShopOrder
    {
        $items = collect($payload['items'] ?? [])
            ->map(fn ($row) => is_array($row) ? $this->hydrateOrderItem($row) : null)
            ->filter(fn ($item): bool => $item instanceof ShopOrderItem)
            ->values();

        unset($payload['items']);

        $order = new ShopOrder();
        $order->forceFill($payload);
        $order->exists = true;
        $order->setRelation('items', $items);

        return $order;
    }

    private function hydrateOrderItem(array $payload): ShopOrderItem
    {
        $item = new ShopOrderItem();
        $item->forceFill($payload);
        $item->exists = true;

        return $item;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
