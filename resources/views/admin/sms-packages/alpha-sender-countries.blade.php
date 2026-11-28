@extends('layouts.app')

@section('title', 'Alpha Sender Countries')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Alpha Sender Countries</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Reference matrix for supported, unsupported, and registration-gated alpha sender destinations.</p>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm dark:bg-gray-800">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900/40">
                    <tr>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-300">Country</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-300">ISO</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-300">Support</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-300">Registration</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-300">Summary</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($countries as $country)
                        <tr>
                            <td class="px-4 py-3 text-gray-900 dark:text-white">{{ $country['country_name'] }}</td>
                            <td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ $country['iso_code'] ?? 'N/A' }}</td>
                            <td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ strtoupper((string) $country['support_status']) }}</td>
                            <td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ strtoupper((string) $country['registration_requirement']) }}</td>
                            <td class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ $country['support_summary'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
