{{-- One gym's hardware orders, newest first, with a Pay now button on any still unpaid. --}}
<div class="app-card" style="padding:0;">
    <div class="divide-y divide-neutral-200 dark:divide-neutral-700">
        @foreach($orders as $order)
            <article class="p-4" data-hardware-order="{{ $order->order_number }}">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="text-sm font-semibold">{{ $order->order_number }}</p>
                        <p class="mt-1 app-card-sub uppercase tracking-wider text-xs">
                            {{ $order->statusLabel() }}
                            <span aria-hidden="true">&middot;</span>
                            <span class="{{ $order->isPaid() ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600 dark:text-amber-400' }}">{{ $order->paymentLabel() }}</span>
                        </p>
                    </div>
                    <div class="flex items-center gap-3 sm:flex-col sm:items-end sm:gap-2">
                        <p class="text-sm font-semibold">{{ $order->formattedTotal() }}</p>
                        @if($order->awaitsPayment())
                            <form method="POST" action="{{ route('addons.hardware.orders.pay', ['orderUuid' => $order->uuid]) }}">
                                @csrf
                                <button type="submit" class="btn btn-primary" style="padding:6px 14px;font-size:13px;">Pay now</button>
                            </form>
                        @endif
                    </div>
                </div>

                <ul class="mt-3 space-y-1 app-card-sub text-sm">
                    @foreach($order->items as $item)
                        <li>{{ $item->quantity }} x {{ $item->product_name }}</li>
                    @endforeach
                </ul>

                @if($order->shippingAddressLines() !== [])
                    <p class="mt-3 app-card-sub text-xs">Deliver to: {{ implode(', ', $order->shippingAddressLines()) }}</p>
                @endif
            </article>
        @endforeach
    </div>
</div>
