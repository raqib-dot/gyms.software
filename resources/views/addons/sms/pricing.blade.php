@extends('layouts.app')

@section('title', 'SMS Pricing')

@section('content')
<div class="space-y-6 w-full">
    <div class="flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Destination pricing</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Outbound SMS is charged per Twilio billable segment using the imported GBP country rate.</p>
        </div>
        <div class="rounded-lg bg-white px-4 py-3 text-sm shadow-sm dark:bg-gray-800">
            Current balance: <span class="font-semibold text-gray-900 dark:text-white">{{ $addon?->creditBalance() ?? 'GBP 0.00' }}</span>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm dark:bg-gray-800">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-900/60">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Country</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">ISO</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Rate / segment</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @forelse($rates as $rate)
                    <tr>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">{{ $rate->country_name }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">{{ $rate->iso_code }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">GBP {{ number_format($rate->rate_pence_per_segment / 100, 2) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-6 text-sm text-gray-600 dark:text-gray-300">No destination pricing has been imported yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
