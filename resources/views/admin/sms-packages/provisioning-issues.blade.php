@extends('layouts.app')

@section('title', 'SMS Provisioning Issues')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Provisioning Issues</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Retry Twilio provisioning for gyms whose Stripe charge succeeded but number activation did not. If the number cannot be bought, cancel the order: the monthly charge comes off the gym's subscription and the owner can choose another number.</p>
    </div>

    <div class="space-y-3">
        @forelse($issues as $issue)
            @php($gym = $gyms->get($issue->gym_id))
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Gym</p>
                        <p class="text-lg font-semibold text-gray-900 dark:text-white">{{ $gym?->name ?? 'Gym #' . $issue->gym_id }}</p>
                        <div class="mt-2 flex flex-wrap gap-2 text-xs">
                            <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">{{ $issue->provisioning_status }}</span>
                            <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 font-semibold text-slate-700 dark:bg-slate-700/40 dark:text-slate-200">{{ $issue->twilio_phone_number ?: 'No phone stored' }}</span>
                            <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 font-semibold text-slate-700 dark:bg-slate-700/40 dark:text-slate-200">{{ $issue->number_country_iso ?: 'No country' }}</span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <form action="{{ route('admin.sms-packages.retry', $gym ?? $issue->gym_id) }}" method="POST">
                            @csrf
                            <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Retry provisioning</button>
                        </form>
                        <form action="{{ route('admin.sms-packages.cancel', $gym ?? $issue->gym_id) }}" method="POST">
                            @csrf
                            <button type="submit" class="inline-flex items-center rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">Cancel order and remove charge</button>
                        </form>
                    </div>
                </div>
            </div>
        @empty
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <p class="text-sm text-gray-700 dark:text-gray-300">No SMS provisioning issues are currently queued.</p>
            </div>
        @endforelse
    </div>
</div>
@endsection
