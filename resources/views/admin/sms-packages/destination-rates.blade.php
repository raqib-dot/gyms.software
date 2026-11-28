@extends('layouts.app')

@section('title', 'SMS Destination Rates')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">SMS Destination Rates</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Imported pricing used to deduct prepaid SMS balance per destination country.</p>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm dark:bg-gray-800">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-900/60">
                <tr>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Country</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">ISO</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Rate / segment</th>
                    <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                @foreach($rates as $rate)
                    <tr>
                        <td class="px-4 py-3 text-sm text-gray-900 dark:text-white">{{ $rate->country_name }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">{{ $rate->iso_code }}</td>
                        <td class="px-4 py-3 text-sm text-gray-600 dark:text-gray-300">GBP {{ number_format($rate->rate_pence_per_segment / 100, 2) }}</td>
                        <td class="px-4 py-3 text-sm">
                            <form action="{{ route('admin.sms-packages.rates.update', $rate) }}" method="POST" class="flex items-center gap-2">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="is_active" value="{{ $rate->is_active ? 0 : 1 }}">
                                <button type="submit" class="inline-flex items-center rounded-lg px-3 py-2 text-xs font-medium {{ $rate->is_active ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300' : 'bg-slate-100 text-slate-700 dark:bg-slate-700/40 dark:text-slate-200' }}">
                                    {{ $rate->is_active ? 'Active' : 'Disabled' }}
                                </button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{ $rates->links() }}
</div>
@endsection
