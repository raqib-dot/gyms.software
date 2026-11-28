@extends('layouts.app')

@section('title', 'Orders')

@section('content')
<div class="w-full space-y-6">
    <div class="flex flex-col gap-4 border-b border-neutral-200 pb-5 dark:border-neutral-700 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold font-display text-neutral-900 dark:text-white">Orders</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                View and manage shop orders placed by gym owners.
            </p>
        </div>
        <span class="inline-flex w-fit items-center rounded-md border border-neutral-200 bg-white px-3 py-2 text-sm font-medium text-neutral-700 shadow-sm dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200">
            {{ $orders->count() }} {{ Str::plural('order', $orders->count()) }}
        </span>
    </div>

    @if($orders->isEmpty())
        <div class="rounded-lg border border-dashed border-neutral-300 bg-white px-6 py-12 text-center shadow-sm dark:border-neutral-700 dark:bg-neutral-800">
            <h2 class="text-lg font-semibold text-neutral-900 dark:text-white">No hardware orders yet</h2>
            <p class="mt-3 text-sm text-neutral-600 dark:text-neutral-300">Orders submitted by gym owners will appear here.</p>
        </div>
    @else
        <div class="space-y-4">
            @foreach($orders as $order)
                <article class="overflow-hidden rounded-lg border border-neutral-200 bg-white shadow-sm dark:border-neutral-700 dark:bg-neutral-800">
                    <div class="grid gap-4 border-b border-neutral-200 px-5 py-4 dark:border-neutral-700 lg:grid-cols-[minmax(0,1fr)_auto]">
                        <div>
                            <div class="flex flex-wrap items-center gap-3">
                                <h2 class="text-base font-semibold text-neutral-900 dark:text-white">{{ $order->order_number }}</h2>
                                <span class="rounded-md bg-neutral-100 px-2 py-1 text-xs font-semibold uppercase tracking-[0.12em] text-neutral-600 dark:bg-neutral-900 dark:text-neutral-300">
                                    {{ $order->statusLabel() }}
                                </span>
                                @if($order->isPaid())
                                    <span class="rounded-md bg-emerald-50 px-2 py-1 text-xs font-semibold uppercase tracking-[0.12em] text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                                        Paid{{ $order->paid_at ? ' '.$order->paid_at->format('j M Y') : '' }}
                                    </span>
                                @else
                                    <span class="rounded-md bg-amber-50 px-2 py-1 text-xs font-semibold uppercase tracking-[0.12em] text-amber-700 dark:bg-amber-900/40 dark:text-amber-300">
                                        Awaiting payment
                                    </span>
                                @endif
                            </div>
                            <p class="mt-2 text-sm text-neutral-600 dark:text-neutral-300">
                                {{ $order->gym_name }} · {{ $order->owner_name }} · {{ $order->owner_email }}
                            </p>
                        </div>
                        <p class="text-lg font-semibold text-neutral-900 dark:text-white">{{ $order->formattedTotal() }}</p>
                    </div>

                    <div class="grid gap-5 px-5 py-5 xl:grid-cols-[minmax(0,1fr)_20rem]">
                        <div class="space-y-4">
                            <div class="overflow-hidden rounded-md border border-neutral-200 dark:border-neutral-700">
                                <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-700">
                                    <thead class="bg-neutral-50 text-left text-xs font-semibold uppercase tracking-[0.14em] text-neutral-500 dark:bg-neutral-900 dark:text-neutral-400">
                                        <tr>
                                            <th class="px-3 py-2">Item</th>
                                            <th class="px-3 py-2">Qty</th>
                                            <th class="px-3 py-2 text-right">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-neutral-200 dark:divide-neutral-700">
                                        @foreach($order->items as $item)
                                            <tr>
                                                <td class="px-3 py-3">
                                                    <p class="font-medium text-neutral-900 dark:text-white">{{ $item->product_name }}</p>
                                                    @if($item->sku)
                                                        <p class="mt-1 font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ $item->sku }}</p>
                                                    @endif
                                                </td>
                                                <td class="px-3 py-3 text-neutral-600 dark:text-neutral-300">{{ $item->quantity }}</td>
                                                <td class="px-3 py-3 text-right font-semibold text-neutral-900 dark:text-white">{{ $item->formattedLineTotal() }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            @if($order->shippingAddressLines() !== [])
                                <div class="rounded-md border border-neutral-200 bg-neutral-50 px-4 py-3 dark:border-neutral-700 dark:bg-neutral-900">
                                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-neutral-500 dark:text-neutral-400">Deliver to</p>
                                    <p class="mt-2 text-sm text-neutral-700 dark:text-neutral-200">{{ implode(', ', $order->shippingAddressLines()) }}</p>
                                </div>
                            @endif

                            @if($order->stripe_payment_intent_id)
                                <p class="font-mono text-xs text-neutral-500 dark:text-neutral-400">Stripe payment {{ $order->stripe_payment_intent_id }}</p>
                            @endif

                            @if($order->customer_note)
                                <div class="rounded-md border border-neutral-200 bg-neutral-50 px-4 py-3 dark:border-neutral-700 dark:bg-neutral-900">
                                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-neutral-500 dark:text-neutral-400">Customer Note</p>
                                    <p class="mt-2 text-sm text-neutral-700 dark:text-neutral-200">{{ $order->customer_note }}</p>
                                </div>
                            @endif
                        </div>

                        <form method="POST" action="{{ route('admin.shop.orders.update', $order) }}" class="space-y-3">
                            @csrf
                            @method('PUT')

                            <div>
                                <label for="order_status_{{ $order->id }}" class="text-sm font-medium text-neutral-700 dark:text-neutral-200">Status</label>
                                <select id="order_status_{{ $order->id }}" name="status" class="mt-2 w-full rounded-md border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900 shadow-sm focus:border-neutral-500 focus:outline-none focus:ring-2 focus:ring-neutral-400/20 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
                                    @foreach($statuses as $status)
                                        <option value="{{ $status }}" @selected($order->status === $status)>{{ ucfirst($status) }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div>
                                <label for="order_admin_note_{{ $order->id }}" class="text-sm font-medium text-neutral-700 dark:text-neutral-200">Admin note</label>
                                <textarea id="order_admin_note_{{ $order->id }}" name="admin_note" rows="4" class="mt-2 w-full rounded-md border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900 shadow-sm focus:border-neutral-500 focus:outline-none focus:ring-2 focus:ring-neutral-400/20 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">{{ old('admin_note', $order->admin_note) }}</textarea>
                            </div>

                            <button type="submit" class="w-full rounded-md bg-neutral-900 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-neutral-800 dark:bg-white dark:text-neutral-950 dark:hover:bg-neutral-200">
                                Update order
                            </button>
                        </form>
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
@endsection
