@extends('layouts.app')

@section('title', 'SMS Addon')

@section('content')
<div class="space-y-6 w-full">
    <div class="flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">SMS Addon</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Buy a Twilio number, top up prepaid credits, and text verified members from one place.</p>
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            <a href="{{ route('addons.sms.topup.show') }}" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 font-medium text-white transition-colors hover:bg-primary-700">Top up credits</a>
            <a href="{{ route('addons.sms.pricing') }}" class="inline-flex items-center rounded-lg border border-gray-200 px-4 py-2 font-medium text-gray-700 transition-colors hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">View pricing</a>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-[1.7fr_1fr]">
        <div class="space-y-6">
            @if($needsSender)
                @if($showAlphaOnboarding)
                    @include('addons.sms.partials.alpha-onboarding', ['country' => $alphaOnboardingCountry])
                @else
                    @include('addons.sms.partials.no-number', ['visibleNumberConfigs' => $visibleNumberConfigs])
                @endif
            @elseif($addon->isNumberSwitchedOff())
                @include('addons.sms.partials.switched-off', ['addon' => $addon, 'gym' => $gym, 'resumeChargeConfig' => $resumeChargeConfig])
            @elseif($addon->provisioning_status !== 'complete' || !$addon->isActive())
                @include('addons.sms.partials.pending', ['addon' => $addon])
            @else
                @include('addons.sms.partials.active', ['addon' => $addon, 'members' => $members, 'recentThreads' => $recentThreads])
            @endif

            @if(!$needsSender)
                @include('addons.sms.partials.alpha-sender', [
                    'addon' => $addon,
                    'alphaSenderCountries' => $alphaSenderCountries,
                    'alphaSenderSummary' => $alphaSenderSummary,
                ])
            @endif
        </div>

        <div class="space-y-6">
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Current balance</p>
                <p class="mt-2 text-3xl font-semibold text-gray-900 dark:text-white">{{ $addon?->creditBalance() ?? 'GBP 0.00' }}</p>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">Every outbound SMS deducts the destination-country rate multiplied by the Twilio segment count.</p>
            </div>

            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">SMS Credits</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Top-up products</p>
                <div class="mt-4 space-y-3">
                    @forelse($topupProducts as $product)
                        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-medium text-gray-900 dark:text-white">{{ $product->name }}</p>
                                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Add GBP {{ number_format($product->credit_amount_pence / 100, 2) }} credit for GBP {{ number_format($product->price_pence / 100, 2) }}.</p>
                                </div>
                                <form action="{{ route('addons.sms.topup.checkout') }}" method="POST">
                                    @csrf
                                    <input type="hidden" name="sms_topup_product_id" value="{{ $product->id }}">
                                    <button type="submit" class="inline-flex items-center rounded-lg border border-primary-200 px-3 py-2 text-sm font-medium text-primary-700 transition-colors hover:bg-primary-50 dark:border-primary-700 dark:text-primary-300 dark:hover:bg-primary-900/20">Buy</button>
                                </form>
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-gray-600 dark:text-gray-300">No SMS top-up products are configured yet.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
