@extends('layouts.app')

@section('title', 'Till')

@section('content')
    <div class="mb-6">
        <h1 class="app-page-title">Till</h1>
        @if ($renewingMemberName !== '')
            <p class="app-page-sub">Pick the till to renew {{ $renewingMemberName }}'s membership on.</p>
        @else
            <p class="app-page-sub">Pick the till you are working on.</p>
        @endif
    </div>

    @if ($registers->isEmpty())
        <div class="app-card">
            <h2 class="text-lg font-semibold mb-2">No tills yet</h2>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                @if ($canManageTills)
                    Add a till first — give it a name and a short code, and it will show up here.
                @else
                    Ask the gym owner to add a till, or to add you to one that already exists.
                @endif
            </p>

            @if ($canManageTills)
                <a href="{{ route('pos.settings.registers') }}" class="btn-primary mt-4 inline-flex">
                    Set up a till
                </a>
            @endif
        </div>
    @else
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($registers as $register)
                {{--
                    $deepLinkQuery carries whatever the link into the till asked
                    for — the products catalogue, or a membership to renew — so
                    picking a till here does not lose it.
                --}}
                <a href="{{ route('pos.register', ['register' => $register->id] + $deepLinkQuery) }}" class="app-card block hover:shadow-lg transition">
                    <div class="text-lg font-semibold">{{ $register->name }}</div>
                    <div class="text-sm text-gray-500 dark:text-gray-400 mt-1">Code {{ $register->code }}</div>
                    <div class="mt-4 text-sm font-medium text-primary-600 dark:text-primary-400">Open this till</div>
                </a>
            @endforeach
        </div>

        @if ($canManageTills)
            <div class="mt-6">
                <a href="{{ route('pos.settings.registers') }}" class="text-sm font-medium text-primary-600 dark:text-primary-400">
                    Manage tills
                </a>
            </div>
        @endif
    @endif
@endsection
