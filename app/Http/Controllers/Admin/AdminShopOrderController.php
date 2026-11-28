<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ShopOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminShopOrderController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $orders = ShopOrder::query()
            ->with('items')
            ->latest()
            ->get();

        return view('admin.shop.orders.index', [
            'orders' => $orders,
            'statuses' => ShopOrder::STATUSES,
        ]);
    }

    public function update(Request $request, ShopOrder $shopOrder): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(ShopOrder::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $status = (string) $validated['status'];

        $shopOrder->status = $status;
        $shopOrder->admin_note = $validated['admin_note'] ?? null;

        if ($status === ShopOrder::STATUS_COMPLETED) {
            $shopOrder->completed_at = $shopOrder->completed_at ?? now();
            $shopOrder->cancelled_at = null;
        } elseif ($status === ShopOrder::STATUS_CANCELLED) {
            $shopOrder->cancelled_at = $shopOrder->cancelled_at ?? now();
            $shopOrder->completed_at = null;
        } else {
            $shopOrder->completed_at = null;
            $shopOrder->cancelled_at = null;
        }

        $shopOrder->save();

        return redirect()
            ->route('admin.shop.orders.index')
            ->with('success', 'Order '.$shopOrder->order_number.' updated.');
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'software_admin', 403);
    }
}
