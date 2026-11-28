@extends('layouts.app')

@section('title', 'Hardware Cart')

@section('content')
<div class="w-full space-y-6" data-hardware-cart @if(session('hardware_order_submitted')) data-cart-clear-on-load="1" @endif>

    <!-- Hero -->
    <div class="app-shop-hero">
        <div>
            <span class="app-shop-hero-eyebrow">Gyms Software hardware shop</span>
            <h1 class="app-shop-hero-title">Your cart</h1>
            <p class="app-shop-hero-sub">Check your items and quantities, then pay by card. You enter the delivery address on the payment page.</p>
        </div>
        <div class="app-shop-hero-actions">
            <a href="{{ route('addons.hardware.index') }}" class="btn btn-secondary">
                Continue shopping
            </a>
        </div>
    </div>

    <form method="POST" action="{{ route('addons.hardware.orders.store') }}" data-cart-form>
        @csrf
        <input type="hidden" name="redirect_to" value="cart">
        <div data-cart-fields></div>

        <div class="app-hwcart-layout">
            <!-- Items -->
            <section aria-labelledby="hardware-cart-heading">
                <div class="app-hwcart-panel">
                    <div class="app-hwcart-panel-head">
                        <h2 class="app-hwcart-panel-title" id="hardware-cart-heading">
                            Items
                            <span class="app-cart-count" style="margin-left:6px;"><span data-cart-count>0</span> <span data-cart-count-label>{{ Str::plural('item', 0) }}</span></span>
                        </h2>
                        <button type="button" class="app-hwcart-remove" data-cart-clear disabled>Clear cart</button>
                    </div>

                    @error('items')
                        <p class="app-hwcart-error">{{ $message }}</p>
                    @enderror

                    <div class="app-hwcart-empty" data-cart-empty>
                        <div class="app-hwcart-empty-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z" />
                            </svg>
                        </div>
                        <h3>Your cart is empty</h3>
                        <p>Add kiosks, readers, printers or card terminals from the shop.</p>
                        <a href="{{ route('addons.hardware.index') }}" class="btn btn-primary">Browse hardware</a>
                    </div>

                    <div class="app-hwcart-lines" data-cart-lines></div>

                    <div class="app-hwcart-note hidden" data-cart-when-filled>
                        <label for="hardware_cart_customer_note">Note for our team (optional)</label>
                        <textarea id="hardware_cart_customer_note" name="customer_note" rows="3" class="form-input w-full" placeholder="Anything we should know about delivery or setup">{{ old('customer_note') }}</textarea>
                    </div>
                </div>
            </section>

            <!-- Summary -->
            <aside class="app-hwcart-summary" aria-labelledby="hardware-cart-summary-heading">
                <div class="app-hwcart-summary-body">
                    <h2 class="app-hwcart-summary-title" id="hardware-cart-summary-heading">Order summary</h2>

                    <div class="app-hwcart-sum-row">
                        <span>Subtotal (<span data-cart-count>0</span> <span data-cart-count-label>items</span>)</span>
                        <span data-cart-subtotal>&pound;0.00</span>
                    </div>
                    <div class="app-hwcart-sum-row">
                        <span>Delivery</span>
                        <span class="app-hwcart-sum-hint">Quoted after payment</span>
                    </div>
                    <div class="app-hwcart-sum-row is-total">
                        <span>Total</span>
                        <strong data-cart-total>&pound;0.00</strong>
                    </div>

                    <button type="submit" class="btn btn-primary app-hwcart-pay" data-cart-submit disabled>Pay by card</button>

                    <p class="app-hwcart-secure">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                        Secure card payment by Stripe
                    </p>
                </div>

                <div class="app-hwcart-summary-foot">
                    <ul>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                            <span>Devices arrive set up for your gym.</span>
                        </li>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                            <span>Delivery address is taken on the payment page.</span>
                        </li>
                        <li>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" /></svg>
                            <span>Paid orders show in your order history below.</span>
                        </li>
                    </ul>
                </div>
            </aside>
        </div>
    </form>

    <!-- Order History -->
    <section class="space-y-4" aria-labelledby="hardware-cart-history-heading">
        <div class="app-card-head" style="padding-bottom:12px;border-bottom:1px solid var(--app-border);">
            <h2 id="hardware-cart-history-heading" class="app-card-title">Order History</h2>
        </div>

        @if(($orderHistory ?? collect())->isNotEmpty())
            @include('addons.partials.hardware-order-history', ['orders' => $orderHistory])
        @else
            <div class="app-empty">
                <p>No hardware orders yet.</p>
            </div>
        @endif
    </section>
</div>
@endsection

@push('scripts')
    @include('addons.partials.hardware-cart-script')
@endpush
