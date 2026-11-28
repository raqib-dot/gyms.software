@extends('layouts.app')

@section('title', 'Two-Factor Authentication')

@section('content')
<div class="max-w-2xl mx-auto">
    <div class="bg-white dark:bg-gray-800 shadow rounded-lg">
        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
            <h2 class="text-xl font-semibold text-gray-900 dark:text-white">
                Two-Factor Authentication
            </h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                Add additional security to your account using two-factor authentication.
            </p>
        </div>

        <div class="p-6">
            @if (session('status'))
                <div class="mb-4 p-4 bg-green-100 dark:bg-green-900 text-green-700 dark:text-green-300 rounded-lg">
                    {{ session('status') }}
                </div>
            @endif

            @if (session('error'))
                <div class="mb-4 p-4 bg-red-100 dark:bg-red-900 text-red-700 dark:text-red-300 rounded-lg">
                    {{ session('error') }}
                </div>
            @endif

            @if ($enabled && $confirmed)
                {{-- 2FA is enabled and confirmed --}}
                <div class="flex items-center mb-6">
                    <div class="flex-shrink-0">
                        <svg class="h-8 w-8 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                        </svg>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-lg font-medium text-gray-900 dark:text-white">
                            Two-factor authentication is enabled
                        </h3>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Your account is protected with two-factor authentication.
                        </p>
                    </div>
                </div>

                <div class="space-y-4">
                    <a href="{{ route('two-factor.recovery-codes', absolute: false) }}" class="inline-flex items-center px-4 py-2 bg-gray-600 hover:bg-gray-700 text-white text-sm font-medium rounded-lg transition-colors">
                        View Recovery Codes
                    </a>

                    <form method="POST" action="{{ route('two-factor.disable', absolute: false) }}" class="inline-block ml-4">
                        @csrf
                        <div class="flex items-center space-x-4">
                            <input type="password" name="password" placeholder="Current password" required class="rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-sm">
                            <button type="submit" class="inline-flex items-center px-4 py-2 bg-red-600 hover:bg-red-700 text-white text-sm font-medium rounded-lg transition-colors">
                                Disable 2FA
                            </button>
                        </div>
                        @error('password')
                            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </form>
                </div>

            @elseif ($enabled && !$confirmed)
                {{-- 2FA is enabled but needs confirmation --}}
                <div class="flex items-center mb-6">
                    <div class="flex-shrink-0">
                        <svg class="h-8 w-8 text-yellow-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-lg font-medium text-gray-900 dark:text-white">
                            Finish setting up two-factor authentication
                        </h3>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            Scan the QR code below with your authenticator app and enter the code to confirm.
                        </p>
                    </div>
                </div>

                <div class="space-y-6">
                    {{-- QR code, drawn by our server. It holds the secret, so it never comes from an outside QR service. --}}
                    <div class="flex justify-center">
                        <div class="p-4 bg-white rounded-lg">
                            @if (!empty($qrCodeImage))
                                <img src="{{ $qrCodeImage }}" alt="QR code for your authenticator app" class="w-48 h-48">
                            @else
                                <p class="w-48 text-sm text-gray-600">The QR code could not be shown. Type the code below into your authenticator app instead.</p>
                            @endif
                        </div>
                    </div>

                    {{-- Manual entry code --}}
                    <div class="text-center">
                        <p class="text-sm text-gray-600 dark:text-gray-400 mb-2">
                            Or enter this code manually:
                        </p>
                        <code class="px-4 py-2 bg-gray-100 dark:bg-gray-700 rounded text-sm font-mono select-all">
                            {{ $secret }}
                        </code>
                    </div>

                    {{-- Confirmation form --}}
                    <form method="POST" action="{{ route('two-factor.confirm', absolute: false) }}" class="max-w-sm mx-auto">
                        @csrf
                        <div class="mb-4">
                            <label for="code" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                Authentication Code
                            </label>
                            <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9]*" maxlength="6" required autofocus autocomplete="one-time-code" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white text-center text-2xl tracking-widest">
                            @error('code')
                                <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                        <button type="submit" class="w-full inline-flex justify-center items-center px-4 py-2 bg-neutral-900 hover:bg-neutral-800 text-white text-sm font-medium rounded-lg transition-colors">
                            Confirm & Enable 2FA
                        </button>
                    </form>
                </div>

            @else
                {{-- 2FA is not enabled --}}
                <div class="flex items-center mb-6">
                    <div class="flex-shrink-0">
                        <svg class="h-8 w-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                    </div>
                    <div class="ml-4">
                        <h3 class="text-lg font-medium text-gray-900 dark:text-white">
                            Two-factor authentication is not enabled
                        </h3>
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            When two-factor authentication is enabled, you will be prompted for a secure, random token during authentication. You may retrieve this token from your phone's Google Authenticator application.
                        </p>
                    </div>
                </div>

                <form method="POST" action="{{ route('two-factor.enable', absolute: false) }}">
                    @csrf
                    <button type="submit" class="inline-flex items-center px-4 py-2 bg-neutral-900 hover:bg-neutral-800 text-white text-sm font-medium rounded-lg transition-colors">
                        <svg class="h-5 w-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                        </svg>
                        Enable Two-Factor Authentication
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>
@endsection
