@extends('layouts.app')

@section('title', 'Alpha Sender Registrations')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Alpha Sender Registrations</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Review gym requests for countries that require or allow sender ID registration.</p>
    </div>

    <div class="space-y-4">
        @forelse($registrations as $registration)
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <p class="text-lg font-semibold text-gray-900 dark:text-white">{{ $registration->sender_id }}</p>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ $registration->addon?->gym?->name ?? 'Unknown gym' }} · {{ $registration->country_iso }}
                        </p>
                        @if($registration->admin_notes)
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $registration->admin_notes }}</p>
                        @endif
                    </div>

                    <form action="{{ route('admin.sms-packages.alpha-sender.registrations.update', $registration) }}" method="POST" class="grid gap-3 lg:min-w-[22rem]">
                        @csrf
                        @method('PATCH')
                        <select name="status" class="rounded-xl border-gray-300 bg-white text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                            @foreach(['pending', 'approved', 'rejected', 'paused'] as $status)
                                <option value="{{ $status }}" @selected($registration->status === $status)>{{ strtoupper($status) }}</option>
                            @endforeach
                        </select>
                        <textarea name="admin_notes" rows="3" class="rounded-xl border-gray-300 bg-white text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white" placeholder="Add review notes">{{ old('admin_notes', $registration->admin_notes) }}</textarea>
                        <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Save review</button>
                    </form>
                </div>
            </div>
        @empty
            <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
                <p class="text-sm text-gray-700 dark:text-gray-300">No alpha sender registrations are waiting for review.</p>
            </div>
        @endforelse
    </div>
</div>
@endsection
