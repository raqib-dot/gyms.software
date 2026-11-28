<div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">SMS number switched off</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">The monthly charge for this number was on a subscription that has ended, so the number cannot send texts.</p>
        </div>
        <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">Off</span>
    </div>

    <div class="mt-6 grid gap-4 sm:grid-cols-2">
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Number</p>
            <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $addon->twilio_phone_number }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Monthly charge</p>
            <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $resumeChargeConfig ? 'GBP ' . number_format($resumeChargeConfig->monthly_charge_pence / 100, 2) : 'Not set' }}</p>
        </div>
    </div>

    @if(!$resumeChargeConfig)
        <p class="mt-6 text-sm text-gray-600 dark:text-gray-300">This number cannot be turned back on from this page. Contact support to turn it back on.</p>
    @elseif(trim((string) $gym?->stripe_subscription_id) === '')
        <p class="mt-6 text-sm text-gray-600 dark:text-gray-300">Choose a plan first. Then come back here to turn the number back on.</p>
    @else
        <form action="{{ route('addons.sms.numbers.resume') }}" method="POST" class="mt-6">
            @csrf
            <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Turn number back on</button>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">This adds GBP {{ number_format($resumeChargeConfig->monthly_charge_pence / 100, 2) }} a month to your plan.</p>
        </form>
    @endif
</div>
