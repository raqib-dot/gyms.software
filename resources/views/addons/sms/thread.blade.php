@extends('layouts.app')

@section('title', 'SMS Thread')

@section('content')
<div class="space-y-6 w-full">
    <div class="flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">SMS thread</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Message history with {{ $member->full_name }}.</p>
        </div>
        <a href="{{ route('addons.sms.index') }}" class="inline-flex items-center rounded-lg border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-700">Back to SMS addon</a>
    </div>

    <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
        <div class="flex flex-wrap gap-2 text-xs">
            <span class="inline-flex items-center rounded-full px-2.5 py-1 font-semibold {{ $eligibility['eligible'] ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300' }}">{{ $eligibility['eligible'] ? 'Eligible to send' : 'Needs attention before sending' }}</span>
            <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 font-semibold text-slate-700 dark:bg-slate-700/40 dark:text-slate-200">{{ $member->phone ?: 'No phone number stored' }}</span>
            @if(!$eligibility['eligible'] && $eligibility['reason'])
                <span class="inline-flex items-center rounded-full bg-rose-100 px-2.5 py-1 font-semibold text-rose-700 dark:bg-rose-900/40 dark:text-rose-300">Reason: {{ str_replace('_', ' ', $eligibility['reason']) }}</span>
            @endif
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-[1.5fr_1fr]">
        <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Conversation</h2>
            <div class="mt-4 space-y-3">
                @forelse($messages as $message)
                    <div class="rounded-lg px-4 py-3 {{ $message->direction === 'outbound' ? 'bg-primary-50 dark:bg-primary-900/20' : 'bg-gray-50 dark:bg-gray-700/50' }}">
                        <div class="flex items-center justify-between gap-3">
                            <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $message->direction === 'outbound' ? 'Gym to member' : 'Member reply' }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ optional($message->created_at)->format('d M Y H:i') }}</p>
                        </div>
                        <p class="mt-2 whitespace-pre-wrap text-sm text-gray-700 dark:text-gray-300">{{ $message->body }}</p>
                    </div>
                @empty
                    <p class="text-sm text-gray-600 dark:text-gray-300">No SMS messages yet.</p>
                @endforelse
            </div>
        </div>

        <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Send a message</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Outbound SMS is deducted from prepaid credit immediately.</p>
            <form action="{{ route('addons.sms.send', $member) }}" method="POST" class="mt-4 space-y-4">
                @csrf
                <textarea name="body" rows="6" maxlength="1600" class="w-full rounded-lg border border-gray-200 bg-white px-4 py-3 text-sm text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white" placeholder="Write your SMS here...">{{ old('body') }}</textarea>
                <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Send SMS</button>
            </form>
        </div>
    </div>
</div>
@endsection
