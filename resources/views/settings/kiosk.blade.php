@extends('layouts.app')

@section('title', 'Kiosk Settings')

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Kiosk Settings</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Configure the self-service kiosk for member check-ins</p>
        </div>
        <a href="{{ route('settings.index') }}" class="btn-secondary">
            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
            </svg>
            Back to Settings
        </a>
    </div>

    <div class="grid grid-cols-1 gap-6">
        <!-- Kiosk configuration (form) -->
        <div>
            <form action="{{ route('settings.kiosk.update') }}" method="POST">
                @csrf
                @method('PUT')

                <div class="space-y-6 pb-6">
                    <!-- General Settings -->
                    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">General Settings</h3>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">These settings control what the kiosk allows members and guests to do.</p>
                        </div>
                        <div class="p-6 space-y-6">
                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Enable Kiosk Mode</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Allow members to check in using the self-service kiosk.</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="hidden" name="enabled" value="0">
                                    <input type="checkbox" name="enabled" value="1" 
                                        {{ ($kioskSettings['enabled'] ?? true) ? 'checked' : '' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Allow Guest Check-in</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Allow non-members to check in as guests.</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="hidden" name="allow_guest_checkin" value="0">
                                    <input type="checkbox" name="allow_guest_checkin" value="1" 
                                        {{ ($kioskSettings['allow_guest_checkin'] ?? true) ? 'checked' : '' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Require Waiver for Guests</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Guests must accept a waiver before checking in.</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="hidden" name="require_waiver" value="0">
                                    <input type="checkbox" name="require_waiver" value="1" 
                                        {{ ($kioskSettings['require_waiver'] ?? true) ? 'checked' : '' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Show Feedback Prompt</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Send members to the feedback screen after checking out.</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="hidden" name="show_feedback_prompt" value="0">
                                    <input type="checkbox" name="show_feedback_prompt" value="1" 
                                        {{ ($kioskSettings['show_feedback_prompt'] ?? true) ? 'checked' : '' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>

                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Verify the email address at sign-up</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">The kiosk emails a link the member taps on their phone before the account is created.</p>
                                </div>
                                <label class="relative inline-flex items-center cursor-pointer">
                                    <input type="hidden" name="registration_require_email_otp" value="0">
                                    <input type="checkbox" name="registration_require_email_otp" value="1"
                                        {{ ($kioskSettings['registration_require_email_otp'] ?? false) ? 'checked' : '' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>

                            @php
                                $packageAllowsFingerprintCollection = $gym->hasFeature('fingerprint');
                                // A fingerprint taken here can only be used to sign in, so the
                                // toggle is dead while fingerprint is off under Check-in Methods.
                                $fingerprintIsACheckInMethod = in_array(
                                    'fingerprint',
                                    $kioskSettings['check_in_methods'] ?? ['pin', 'qr_code'],
                                    true
                                );
                                $fingerprintCollectionAvailable = $packageAllowsFingerprintCollection && $fingerprintIsACheckInMethod;
                            @endphp
                            <div class="flex items-center justify-between">
                                <div>
                                    <h4 class="text-sm font-medium text-gray-900 dark:text-white">Fingerprint Collection on Registration</h4>
                                    <p class="text-sm text-gray-500 dark:text-gray-400">Require fingerprint enrollment during member registration.</p>
                                    @if($packageAllowsFingerprintCollection && ! $fingerprintIsACheckInMethod)
                                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Switch fingerprint on under Check-in Methods to collect one during registration.</p>
                                    @endif
                                </div>
                                <label class="relative inline-flex items-center {{ $fingerprintCollectionAvailable ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                                    {{-- A disabled checkbox posts nothing, so the hidden field carries
                                         the stored choice through rather than clearing it. --}}
                                    <input type="hidden" name="registration_collect_fingerprint" value="{{ $fingerprintCollectionAvailable ? '0' : ((($kioskSettings['registration_collect_fingerprint'] ?? true)) ? '1' : '0') }}">
                                    <input type="checkbox" name="registration_collect_fingerprint" value="1"
                                        {{ ($fingerprintCollectionAvailable && ($kioskSettings['registration_collect_fingerprint'] ?? true)) ? 'checked' : '' }}
                                        {{ $fingerprintCollectionAvailable ? '' : 'disabled' }}
                                        class="sr-only peer">
                                    <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none peer-focus:ring-4 peer-focus:ring-neutral-300 dark:peer-focus:ring-neutral-800 rounded-full peer dark:bg-gray-700 peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all dark:border-gray-600 peer-checked:bg-neutral-600"></div>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Check-in Methods -->
                    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Check-in Methods</h3>
                            <p class="text-sm text-gray-500 dark:text-gray-400">Select which methods members can use to check in</p>
                        </div>
                        <div class="p-6">
                            @php
                                $methods = $kioskSettings['check_in_methods'] ?? ['pin', 'qr_code'];

                                $packageAllowsPin = $gym->hasFeature('kiosk_pin');
                                $packageAllowsQr = $gym->hasFeature('kiosk_qr_code');
                                $packageAllowsFingerprint = $gym->hasFeature('fingerprint');
                                $packageAllowsRfid = $gym->hasFeature('kiosk_rfid');
                            @endphp
                            <div class="space-y-4">
                                <label class="flex items-center p-4 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50 {{ $packageAllowsPin ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                                    <input type="checkbox" name="check_in_methods[]" value="pin" 
                                        {{ ($packageAllowsPin && in_array('pin', $methods)) ? 'checked' : '' }}
                                        {{ $packageAllowsPin ? '' : 'disabled' }}
                                        class="h-4 w-4 rounded border-gray-300 text-neutral-600 focus:ring-neutral-500">
                                    <div class="ml-3">
                                        <span class="text-sm font-medium text-gray-900 dark:text-white">PIN Code</span>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            5-digit personal identification number
                                            @if(!$packageAllowsPin)
                                                <span class="text-red-500">(not available on your package)</span>
                                            @endif
                                        </p>
                                    </div>
                                </label>
                                <label class="flex items-center p-4 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50 {{ $packageAllowsQr ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                                    <input type="checkbox" name="check_in_methods[]" value="qr_code" 
                                        {{ ($packageAllowsQr && in_array('qr_code', $methods)) ? 'checked' : '' }}
                                        {{ $packageAllowsQr ? '' : 'disabled' }}
                                        class="h-4 w-4 rounded border-gray-300 text-neutral-600 focus:ring-neutral-500">
                                    <div class="ml-3">
                                        <span class="text-sm font-medium text-gray-900 dark:text-white">QR Code / Membership Card</span>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            Scan QR code or membership card barcode
                                            @if(!$packageAllowsQr)
                                                <span class="text-red-500">(not available on your package)</span>
                                            @endif
                                        </p>
                                    </div>
                                </label>
                                <label class="flex items-center p-4 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50 {{ $packageAllowsFingerprint ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                                    <input type="checkbox" name="check_in_methods[]" value="fingerprint" 
                                        {{ ($packageAllowsFingerprint && in_array('fingerprint', $methods)) ? 'checked' : '' }}
                                        {{ $packageAllowsFingerprint ? '' : 'disabled' }}
                                        class="h-4 w-4 rounded border-gray-300 text-neutral-600 focus:ring-neutral-500">
                                    <div class="ml-3">
                                        <span class="text-sm font-medium text-gray-900 dark:text-white">Fingerprint</span>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            Biometric authentication (requires hardware)
                                            @if(!$packageAllowsFingerprint)
                                                <span class="text-red-500">(not available on your package)</span>
                                            @endif
                                        </p>
                                    </div>
                                </label>
                                <label class="flex items-center p-4 rounded-lg border border-gray-200 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50 {{ $packageAllowsRfid ? 'cursor-pointer' : 'opacity-50 cursor-not-allowed' }}">
                                    <input type="checkbox" name="check_in_methods[]" value="rfid"
                                        {{ ($packageAllowsRfid && in_array('rfid', $methods)) ? 'checked' : '' }}
                                        {{ $packageAllowsRfid ? '' : 'disabled' }}
                                        class="h-4 w-4 rounded border-gray-300 text-neutral-600 focus:ring-neutral-500">
                                    <div class="ml-3">
                                        <span class="text-sm font-medium text-gray-900 dark:text-white">RFID</span>
                                        <p class="text-xs text-gray-500 dark:text-gray-400">
                                            RFID card or fob access
                                            @if(!$packageAllowsRfid)
                                                <span class="text-red-500">(not available on your package or add-ons)</span>
                                            @endif
                                        </p>
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Appearance & Behavior -->
                    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                        <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Appearance & Behavior</h3>
                        </div>
                        <div class="p-6 space-y-6">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                    Idle Timeout (seconds)
                                </label>
                                <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">Time before the kiosk resets to the home screen when inactive.</p>
                                <input type="number" name="idle_timeout" value="{{ $kioskSettings['idle_timeout'] ?? 60 }}" min="30" max="300"
                                    class="block w-32 rounded-md border-gray-300 shadow-sm focus:border-neutral-500 focus:ring-neutral-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white sm:text-sm">
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                    Kiosk Theme
                                </label>
                                <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">Controls the kiosk background style (dark or lighter gradient).</p>
                                <select name="theme" class="block w-full max-w-xs rounded-md border-gray-300 shadow-sm focus:border-neutral-500 focus:ring-neutral-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white sm:text-sm">
                                    <option value="light" {{ ($kioskSettings['theme'] ?? 'dark') === 'light' ? 'selected' : '' }}>Light</option>
                                    <option value="dark" {{ ($kioskSettings['theme'] ?? 'dark') === 'dark' ? 'selected' : '' }}>Dark</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Sticky, docked actions (stays visible while within the form) -->
                <div class="sticky bottom-0 z-30">
                    <div class="rounded-xl border border-gray-200 dark:border-gray-700 bg-white/90 dark:bg-gray-900/80 backdrop-blur shadow-sm">
                        <div class="px-6 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                            <div class="text-sm">
                                <div class="font-medium text-gray-900 dark:text-white">Save kiosk settings</div>
                                <div class="text-xs text-gray-500 dark:text-gray-400">Applies to kiosk check-in/out/registration behavior. Terminal links are managed separately.</div>
                            </div>
                            <button type="submit" class="btn-primary whitespace-nowrap">
                                <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                </svg>
                                Save Settings
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>

        <!-- Terminal Links are managed in their own view -->
        <div>
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Kiosk Links Settings</h3>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Manage terminal links (generate, copy, rotate, revoke) for each kiosk terminal.</p>
                </div>
                <div class="p-6">
                    <a href="{{ route('settings.kiosk.links.index') }}" class="btn-secondary">Open Kiosk Links Settings</a>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
