@extends('layouts.app')

@section('title', 'Conversations')

@section('content')
    @if (($inboxRoutingConfigured ?? true) === false)
        <div class="w-full">
            <div class="flex min-h-[calc(100vh-10rem)] items-center justify-center rounded-xl border border-neutral-200 bg-white px-6 py-16 text-center dark:border-neutral-800 dark:bg-neutral-950">
                <div class="max-w-lg space-y-5">
                    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl border border-neutral-200 bg-neutral-50 text-neutral-400 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-400">
                        <svg viewBox="0 0 24 24" class="h-7 w-7" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="4" width="18" height="14" rx="2"></rect>
                            <path d="M7 8h10"></path>
                            <path d="M7 12h6"></path>
                        </svg>
                    </div>

                    <div>
                        <h1 class="text-2xl font-semibold text-neutral-900 dark:text-white">Set up inbox routing</h1>
                        <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
                            Choose a reply subdomain or catch-all inbox before conversations can receive member replies.
                        </p>
                    </div>

                    <a href="{{ $inboxRoutingUrl ?? route('settings.integrations') }}" class="btn btn-primary">
                        Open email integration
                    </a>
                </div>
            </div>
        </div>
    @else
        @include('reach.conversations._workspace')
    @endif
@endsection
