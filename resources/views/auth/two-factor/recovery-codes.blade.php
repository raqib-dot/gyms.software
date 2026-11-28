@extends('layouts.app')

@section('title', 'Recovery Codes')

@section('content')
<div class="max-w-2xl mx-auto">
    <div class="bg-white dark:bg-gray-800 shadow rounded-lg">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">
                Recovery Codes
            </h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                Store these recovery codes in a secure password manager. They can be used to recover access to your account if your two-factor authentication device is lost.
            </p>
        </div>

        <div class="p-6">
            @if (session('status'))
                <div class="mb-4 p-4 bg-green-100 dark:bg-green-900 text-green-700 dark:text-green-300 rounded-lg">
                    {{ session('status') }}
                </div>
            @endif

            <div class="bg-gray-100 dark:bg-gray-700 rounded-lg p-4 mb-6">
                <div class="grid grid-cols-2 gap-2 font-mono text-sm">
                    @foreach ($recoveryCodes as $code)
                        <div class="p-2 {{ Str::contains($code, 'USED') ? 'line-through text-gray-500' : 'text-gray-900 dark:text-white' }}">
                            {{ $code }}
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-200 dark:border-yellow-800 rounded-lg p-4 mb-6">
                <div class="flex">
                    <div class="flex-shrink-0">
                        <svg class="h-5 w-5 text-yellow-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <div class="ml-3">
                        <h3 class="text-sm font-medium text-yellow-800 dark:text-yellow-200">
                            Important
                        </h3>
                        <div class="mt-2 text-sm text-yellow-700 dark:text-yellow-300">
                            <ul class="list-disc list-inside space-y-1">
                                <li>Each recovery code can only be used once.</li>
                                <li>Store these codes securely - treat them like passwords.</li>
                                <li>If you regenerate codes, your old codes will no longer work.</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-between">
                <a href="{{ route('two-factor.show', absolute: false) }}" class="text-sm text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white">
                    &larr; Back to 2FA Settings
                </a>

                <form method="POST" action="{{ route('two-factor.recovery-codes.regenerate', absolute: false) }}" class="inline-block">
                    @csrf
                    <div class="flex items-center space-x-4">
                        <input type="password" name="password" placeholder="Current password" required class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                        <button type="submit" class="inline-flex items-center px-4 py-2 bg-gray-600 hover:bg-gray-700 text-white text-sm font-medium rounded-lg transition-colors">
                            Regenerate Codes
                        </button>
                    </div>
                    @error('password')
                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
