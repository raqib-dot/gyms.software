@extends('layouts.app')

@section('title', 'SMS Top Up')

@section('content')
<div class="space-y-6 w-full">
    <div class="flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">SMS Credits</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Buy prepaid credit bundles before sending messages.</p>
        </div>
        <div class="rounded-lg bg-white px-4 py-3 text-sm shadow-sm dark:bg-gray-800">
            Current balance: <span class="font-semibold text-gray-900 dark:text-white">{{ $addon?->creditBalance() ?? 'GBP 0.00' }}</span>
        </div>
    </div>

    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @forelse($topupProducts as $product)
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">{{ $product->name }}</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Credits added: GBP {{ number_format($product->credit_amount_pence / 100, 2) }}</p>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Amount charged: GBP {{ number_format($product->price_pence / 100, 2) }}</p>
                <form action="{{ route('addons.sms.topup.checkout') }}" method="POST" class="mt-4">
                    @csrf
                    <input type="hidden" name="sms_topup_product_id" value="{{ $product->id }}">
                    <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Buy credits</button>
                </form>
            </div>
        @empty
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <p class="text-sm text-gray-700 dark:text-gray-300">No SMS top-up products are configured yet.</p>
            </div>
        @endforelse
    </div>
</div>
@endsection
