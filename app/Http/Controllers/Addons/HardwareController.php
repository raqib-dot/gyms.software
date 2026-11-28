<?php

namespace App\Http\Controllers\Addons;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Services\HardwareCatalogService;
use App\Services\HardwareOrderService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class HardwareController extends Controller
{
    public function __construct(
        private readonly HardwareCatalogService $hardwareCatalog,
        private readonly HardwareOrderService $hardwareOrders,
    ) {
    }

    public function index(?Request $request = null): View
    {
        $catalog = $this->hardwareCatalog->catalog();

        return view('addons.hardware', [
            ...$catalog,
            'orderHistory' => $this->orderHistory($request),
        ]);
    }

    public function cart(?Request $request = null): View
    {
        return view('addons.hardware-cart', [
            'orderHistory' => $this->orderHistory($request),
        ]);
    }

    /**
     * Save the order, then send the owner to Stripe Checkout to pay for it.
     * If Stripe cannot be reached the order is kept unpaid and the owner can
     * pay from their order history.
     */
    public function storeOrder(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_note' => ['nullable', 'string', 'max:1000'],
            'redirect_to' => ['nullable', 'string', 'in:cart,index'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'min:1'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        $user = $request->user();
        if (! $user?->gym) {
            throw ValidationException::withMessages([
                'items' => 'A gym is required before hardware orders can be placed.',
            ]);
        }

        $order = $this->hardwareOrders->submitOrder(
            $user->gym,
            $user,
            $validated['items'],
            $validated['customer_note'] ?? null
        );

        $returnTo = ($validated['redirect_to'] ?? null) === 'cart' ? 'addons.hardware.cart' : 'addons.hardware.index';

        try {
            $checkoutUrl = $this->hardwareOrders->checkoutUrl(
                $user->gym,
                (string) $order->uuid,
                $this->successUrl((string) $order->uuid),
                route('addons.hardware.orders.cancelled', ['orderUuid' => $order->uuid])
            );
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route($returnTo)
                ->with('warning', 'Order '.$order->order_number.' is saved but not paid. Use Pay now in your order history to pay by card.')
                ->with('hardware_order_submitted', true);
        }

        return redirect()->away($checkoutUrl);
    }

    /**
     * Pay now, from the order history, for an order that is still unpaid.
     */
    public function pay(Request $request, string $orderUuid): RedirectResponse
    {
        $gym = $this->gymFor($request);

        try {
            $checkoutUrl = $this->hardwareOrders->checkoutUrl(
                $gym,
                $orderUuid,
                $this->successUrl($orderUuid),
                route('addons.hardware.orders.cancelled', ['orderUuid' => $orderUuid])
            );
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.hardware.cart')
                ->with('error', $this->ownerMessage($e, 'Card payment could not be started. Please try again.'));
        }

        return redirect()->away($checkoutUrl);
    }

    /**
     * Stripe sends the owner here after paying.
     */
    public function paid(Request $request, string $orderUuid): RedirectResponse
    {
        $gym = $this->gymFor($request);
        $sessionId = trim((string) $request->query('session_id', ''));

        if ($sessionId === '') {
            return redirect()
                ->route('addons.hardware.cart')
                ->with('error', 'Missing Stripe session reference.')
                ->with('hardware_order_submitted', true);
        }

        try {
            $order = $this->hardwareOrders->confirmPayment($gym, $orderUuid, $sessionId);
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (\Throwable $e) {
            report($e);

            return redirect()
                ->route('addons.hardware.cart')
                ->with('error', $this->ownerMessage($e, 'Your payment could not be confirmed yet. If your card was charged, the order will show as paid shortly.'))
                ->with('hardware_order_submitted', true);
        }

        return redirect()
            ->route('addons.hardware.cart')
            ->with('success', 'Thanks, order '.$order->order_number.' is paid. We will be in touch about delivery.')
            ->with('hardware_order_submitted', true);
    }

    /**
     * Stripe sends the owner here if they back out of paying.
     */
    public function cancelled(Request $request, string $orderUuid): RedirectResponse
    {
        $this->gymFor($request);

        return redirect()
            ->route('addons.hardware.cart')
            ->with('warning', 'Your order is saved but not paid. Use Pay now in your order history when you are ready.')
            ->with('hardware_order_submitted', true);
    }

    private function successUrl(string $orderUuid): string
    {
        return route('addons.hardware.orders.paid', ['orderUuid' => $orderUuid]).'?session_id={CHECKOUT_SESSION_ID}';
    }

    private function gymFor(Request $request): Gym
    {
        $gym = $request->user()?->gym;
        abort_unless($gym instanceof Gym, 404);

        return $gym;
    }

    /**
     * Stripe and validation messages are written for the owner; anything
     * else (network, database) is replaced with a plain fallback.
     */
    private function ownerMessage(\Throwable $e, string $fallback): string
    {
        return $e instanceof \RuntimeException && ! $e instanceof \Stripe\Exception\ApiErrorException
            ? $e->getMessage()
            : $fallback;
    }

    private function orderHistory(?Request $request = null): Collection
    {
        $request ??= request();
        $user = $request->user();

        return $user?->gym ? $this->hardwareOrders->orderHistory($user->gym) : collect();
    }
}
