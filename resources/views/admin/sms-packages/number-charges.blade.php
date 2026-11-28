@extends('layouts.app')

@section('title', 'SMS Number Charges')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">SMS Number Charges</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Set the monthly recurring add-on charge for each country and number type.</p>
    </div>

    <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
        <form action="{{ route('admin.sms-packages.charges.store') }}" method="POST" class="grid gap-4 lg:grid-cols-5">
            @csrf
            <select name="country_iso" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                @foreach($rates as $rate)
                    <option value="{{ $rate->iso_code }}">{{ $rate->country_name }} ({{ $rate->iso_code }})</option>
                @endforeach
            </select>
            <select name="number_type" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                <option value="local">Local</option>
                <option value="mobile">Mobile</option>
                <option value="toll_free">Toll-free</option>
            </select>
            <input type="number" name="monthly_charge_pence" placeholder="Monthly charge pence" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            <input type="text" name="stripe_price_id" placeholder="Stripe price id" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            <button type="submit" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Save charge</button>
        </form>
    </div>

    <div class="space-y-3">
        @foreach($configs as $config)
            <form action="{{ route('admin.sms-packages.charges.update', $config) }}" method="POST" class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                @csrf
                @method('PATCH')
                <div class="grid gap-4 lg:grid-cols-5">
                    <div class="rounded-lg bg-gray-50 px-4 py-2 text-sm dark:bg-gray-900/50">
                        {{ $config->country_iso }} / {{ ucfirst(str_replace('_', ' ', $config->number_type)) }}
                    </div>
                    <input type="number" name="monthly_charge_pence" value="{{ $config->monthly_charge_pence }}" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                    <input type="text" name="stripe_price_id" value="{{ $config->stripe_price_id }}" class="rounded-lg border border-gray-200 px-4 py-2 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                    <label class="inline-flex items-center gap-2 rounded-lg border border-gray-200 px-4 py-2 text-sm text-gray-700 dark:border-gray-600 dark:text-gray-300"><input type="hidden" name="is_visible" value="0"><input type="checkbox" name="is_visible" value="1" {{ $config->is_visible ? 'checked' : '' }}> Visible to owners</label>
                    <button type="submit" class="rounded-lg border border-primary-200 px-4 py-2 text-sm font-medium text-primary-700 transition-colors hover:bg-primary-50 dark:border-primary-700 dark:text-primary-300 dark:hover:bg-primary-900/20">Update</button>
                </div>
            </form>
        @endforeach
    </div>
</div>
@endsection
