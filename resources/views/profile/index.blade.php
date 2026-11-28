@extends('layouts.app')

@section('title', 'My Profile')

@section('content')
<div class="space-y-6">
    <!-- Header -->
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ __('settings.profile.title') }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('settings.profile.subtitle') }}</p>
        </div>
        <form action="{{ route('locale.update') }}" method="POST" class="flex items-end gap-2">
            @csrf
            <input type="hidden" name="redirect_to" value="{{ request()->getRequestUri() }}">
            <div>
                <label for="active_locale" class="form-label">{{ __('common.language') }}</label>
                <select id="active_locale" name="locale" class="form-select min-w-[11rem]">
                    @foreach(($localeOptions ?? []) as $localeCode => $localeLabel)
                        <option value="{{ $localeCode }}" {{ app()->getLocale() === $localeCode ? 'selected' : '' }}>{{ $localeLabel }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="btn-secondary">{{ __('common.apply') }}</button>
        </form>
    </div>

    <!-- Profile Form -->
    <div class="w-full max-w-none">
        <form action="{{ route('profile.update') }}" method="POST">
            @csrf
            @method('PUT')

            <!-- Basic Information -->
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm mb-6">
                <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Basic Information</h3>
                </div>
                <div class="p-6 space-y-6">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="first_name" class="form-label">
                                First Name <span class="text-error-600">*</span>
                            </label>
                            <input type="text" name="first_name" id="first_name" value="{{ old('first_name', $user->first_name) }}" required class="form-input">
                            @error('first_name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="last_name" class="form-label">
                                Last Name <span class="text-error-600">*</span>
                            </label>
                            <input type="text" name="last_name" id="last_name" value="{{ old('last_name', $user->last_name) }}" required class="form-input">
                            @error('last_name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>

                    <div>
                        <label for="email" class="form-label">
                            Email <span class="text-error-600">*</span>
                        </label>
                        <input type="email" name="email" id="email" value="{{ old('email', $user->email) }}" required class="form-input">
                        @error('email')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    @php
                        $transactionalOptIn = old('transactional_consent', data_get($user->notification_preferences, 'transactional_opt_in', false));
                        $marketingOptIn = old('marketing_consent', data_get($user->notification_preferences, 'marketing_opt_in', false));
                    @endphp
                    <div class="space-y-3 rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900/50">
                        <label class="flex items-start gap-3">
                            <input type="checkbox" name="transactional_consent" value="1" @checked($transactionalOptIn) required class="mt-1 h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                            <span class="text-sm text-gray-600 dark:text-gray-300">
                                <span class="font-semibold text-gray-900 dark:text-white">Send essential account emails *</span><br>
                                Required for security, billing, membership, booking, and support emails.
                                @error('transactional_consent')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror
                            </span>
                        </label>
                        <label class="flex items-start gap-3">
                            <input type="checkbox" name="marketing_consent" value="1" @checked($marketingOptIn) class="mt-1 h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                            <span class="text-sm text-gray-600 dark:text-gray-300">
                                <span class="font-semibold text-gray-900 dark:text-white">Marketing email consent</span><br>
                                Optional offers, product updates, and gym announcements.
                            </span>
                        </label>
                    </div>

                    <div>
                        <label for="phone" class="form-label">
                            Phone
                        </label>
                        <input type="text" name="phone" id="phone" value="{{ old('phone', $user->phone) }}" class="form-input">
                        @error('phone')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="date_of_birth" class="form-label">
                            Date of Birth
                        </label>
                        <input type="date" name="date_of_birth" id="date_of_birth" value="{{ old('date_of_birth', $user->date_of_birth?->format('Y-m-d')) }}" class="form-input">
                        @error('date_of_birth')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </div>

            <!-- Address -->
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm mb-6">
                <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Address</h3>
                </div>
                <div class="p-6 space-y-6">
                    <div>
                        <label for="address_line_1" class="form-label">
                            Address Line 1
                        </label>
                        <input type="text" name="address_line_1" id="address_line_1" value="{{ old('address_line_1', $user->address_line_1) }}" class="form-input">
                        @error('address_line_1')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="address_line_2" class="form-label">
                            Address Line 2
                        </label>
                        <input type="text" name="address_line_2" id="address_line_2" value="{{ old('address_line_2', $user->address_line_2) }}" class="form-input">
                        @error('address_line_2')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                        <div>
                            <label for="city" class="form-label">
                                City
                            </label>
                            <input type="text" name="city" id="city" value="{{ old('city', $user->city) }}" class="form-input">
                            @error('city')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="postcode" class="form-label">
                                Postcode
                            </label>
                            <input type="text" name="postcode" id="postcode" value="{{ old('postcode', $user->postcode) }}" class="form-input">
                            @error('postcode')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="country" class="form-label">
                                Country
                            </label>
                            <input type="text" name="country" id="country" value="{{ old('country', $user->country ?? 'United Kingdom') }}" class="form-input">
                            @error('country')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="preferred_language" class="form-label">
                                {{ __('settings.profile.preferred_language') }}
                            </label>
                            <select name="preferred_language" id="preferred_language" class="form-select">
                                @foreach(($localeOptions ?? []) as $localeCode => $localeLabel)
                                    <option value="{{ $localeCode }}" {{ old('preferred_language', $user->preferred_language ?? app()->getLocale()) === $localeCode ? 'selected' : '' }}>{{ $localeLabel }}</option>
                                @endforeach
                            </select>
                            @error('preferred_language')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>

            <!-- Emergency Contact -->
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm mb-6">
                <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Emergency Contact</h3>
                </div>
                <div class="p-6 space-y-6">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="emergency_contact_name" class="form-label">
                                Contact Name
                            </label>
                            <input type="text" name="emergency_contact_name" id="emergency_contact_name" value="{{ old('emergency_contact_name', $user->emergency_contact_name) }}" class="form-input">
                            @error('emergency_contact_name')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="emergency_contact_phone" class="form-label">
                                Contact Phone
                            </label>
                            <input type="text" name="emergency_contact_phone" id="emergency_contact_phone" value="{{ old('emergency_contact_phone', $user->emergency_contact_phone) }}" class="form-input">
                            @error('emergency_contact_phone')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
            </div>

            <!-- Actions -->
            <div class="flex items-center justify-end bg-white dark:bg-gray-800 rounded-xl shadow-sm p-6">
                <button type="submit" class="btn-primary">
                    <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                    Save Changes
                </button>
            </div>
        </form>

        <!-- Change Password Section -->
        <form action="{{ route('profile.password') }}" method="POST" class="mt-6">
            @csrf
            @method('PUT')

            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Change Password</h3>
                    <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">Update your password to keep your account secure</p>
                </div>
                <div class="p-6 space-y-6">
                    <div>
                        <label for="current_password" class="form-label">
                            Current Password <span class="text-error-600">*</span>
                        </label>
                        <input type="password" name="current_password" id="current_password" required class="form-input">
                        @error('current_password')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="password" class="form-label">
                                New Password <span class="text-error-600">*</span>
                            </label>
                            <input type="password" name="password" id="password" required class="form-input">
                            @error('password')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div>
                            <label for="password_confirmation" class="form-label">
                                Confirm New Password <span class="text-error-600">*</span>
                            </label>
                            <input type="password" name="password_confirmation" id="password_confirmation" required class="form-input">
                        </div>
                    </div>

                    <div class="flex items-center justify-end pt-4">
                        <button type="submit" class="btn-primary">
                            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Update Password
                        </button>
                    </div>
                </div>
            </div>
        </form>

        @if ($user->isStaff() && $user->can('process-epos'))
            @php($tillPinSetAt = $user->till_pin_set_at ? \Illuminate\Support\Carbon::parse($user->till_pin_set_at) : null)
            <!-- Till PIN Section -->
            <form id="till-pin" action="{{ route('profile.till-pin') }}" method="POST" class="mt-6">
                @csrf
                @method('PUT')

                <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
                    <div class="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                        <h3 class="text-lg font-semibold text-gray-900 dark:text-white">Till PIN</h3>
                        <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">
                            The till asks for this PIN when you open a shift.
                            @if (in_array($user->role, [\App\Models\User::ROLE_GYM_OWNER, \App\Models\User::ROLE_GYM_MANAGER], true))
                                You also type it on the till to approve a discount or a refund.
                            @endif
                        </p>
                        <p class="text-sm mt-2 {{ $tillPinSetAt ? 'text-gray-700 dark:text-gray-300' : 'text-amber-700 dark:text-amber-400' }}">
                            @if ($tillPinSetAt)
                                You set your till PIN on {{ $tillPinSetAt->format('j M Y') }}. Forgotten it? Set a new one below.
                            @else
                                You do not have a till PIN yet.
                            @endif
                        </p>
                    </div>
                    <div class="p-6 space-y-6">
                        @error('till_pin', 'tillPin')
                            <p class="text-sm text-red-600">{{ $message }}</p>
                        @enderror

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                            <div>
                                <label for="till_pin" class="form-label">
                                    New till PIN <span class="text-error-600">*</span>
                                </label>
                                <input type="password" name="till_pin" id="till_pin" required class="form-input"
                                    inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password">
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">4 to 6 numbers.</p>
                            </div>

                            <div>
                                <label for="till_pin_confirmation" class="form-label">
                                    Type the PIN again <span class="text-error-600">*</span>
                                </label>
                                <input type="password" name="till_pin_confirmation" id="till_pin_confirmation" required class="form-input"
                                    inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password">
                            </div>
                        </div>

                        <div>
                            <label for="till_pin_password" class="form-label">
                                Your account password <span class="text-error-600">*</span>
                            </label>
                            <input type="password" name="till_pin_password" id="till_pin_password" required class="form-input" autocomplete="current-password">
                            @error('till_pin_password', 'tillPin')
                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="flex items-center justify-end pt-4">
                            <button type="submit" class="btn-primary">
                                {{ $tillPinSetAt ? 'Change till PIN' : 'Set till PIN' }}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        @endif

    </div>
</div>

@push('scripts')
    <script @cspNonce>
        document.addEventListener('DOMContentLoaded', async () => {
            const buttonEl = document.getElementById('webauthn-setup-button');
            const statusEl = document.getElementById('webauthn-setup-status');

            if (!buttonEl || !statusEl) {
                return;
            }

            if (typeof WebAuthnHelper === 'undefined' || !WebAuthnHelper.isSupported()) {
                statusEl.textContent = 'Windows Hello is not available in this browser.';
                statusEl.classList.add('text-red-600');
                buttonEl.disabled = true;
                return;
            }

            try {
                const platformAvailable = await WebAuthnHelper.isPlatformAuthenticatorAvailable();
                if (!platformAvailable) {
                    statusEl.textContent = 'Windows Hello is not configured on this device.';
                    statusEl.classList.add('text-yellow-600');
                    buttonEl.disabled = true;
                    return;
                }
            } catch (error) {
                console.error('WebAuthn availability check failed:', error);
                statusEl.textContent = 'Could not check Windows Hello availability.';
                statusEl.classList.add('text-red-600');
                buttonEl.disabled = true;
                return;
            }

            buttonEl.addEventListener('click', async () => {
                buttonEl.disabled = true;
                statusEl.textContent = 'Starting Windows Hello enrollment...';
                statusEl.classList.remove('text-red-600', 'text-yellow-600');

                try {
                    const optionsResponse = await fetch('{{ route('webauthn.register.options') }}', {
                        method: 'GET',
                        headers: {
                            'Accept': 'application/json',
                        },
                    });

                    if (!optionsResponse.ok) {
                        throw new Error('Unable to start Windows Hello enrollment.');
                    }

                    const options = await optionsResponse.json();

                    const credential = await WebAuthnHelper.register({
                        userId: options.userId,
                        userName: options.userName,
                        displayName: options.displayName,
                        challenge: options.challenge,
                    });

                    const registerResponse = await fetch('{{ route('webauthn.register') }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            credential,
                        }),
                    });

                    if (!registerResponse.ok) {
                        const data = await registerResponse.json().catch(() => ({}));
                        throw new Error(data.message || 'Unable to save Windows Hello credential.');
                    }

                    statusEl.textContent = 'Windows Hello has been set up for this account on this device.';
                    statusEl.classList.add('text-emerald-600');
                } catch (error) {
                    console.error('Windows Hello setup failed:', error);
                    statusEl.textContent = error.message || 'Windows Hello setup failed.';
                    statusEl.classList.add('text-red-600');
                } finally {
                    buttonEl.disabled = false;
                }
            });
        });
    </script>
@endpush

@endsection
