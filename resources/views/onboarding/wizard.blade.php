@extends('layouts.app')

@section('title', 'Complete Onboarding')

@php
    $domainCompleted = (bool) data_get($wizard, 'domain_email.completed', false);
    $addressCompleted = (bool) data_get($wizard, 'address.completed', false);
    $serverCompleted = (bool) data_get($wizard, 'server.completed', false);
    $plansCompleted = (bool) data_get($wizard, 'plans.completed', false);

    $savedHostname = (string) data_get($wizard, 'domain_email.hostname', '');
    $trialDays = 14;
    $progressPercent = (int) round((max(0, (int) $stepsCompleted) / max(1, (int) $totalSteps)) * 100);
    $canComplete = $stepsCompleted >= $totalSteps;

    // Rejected submissions come back through old(), so the owner keeps what they typed.
    $formPlanRows = collect(old('plans', $planRows))
        ->map(fn ($row) => [
            'id' => ! empty($row['id']) ? (int) $row['id'] : null,
            'name' => (string) ($row['name'] ?? ''),
            'price' => (string) ($row['price'] ?? ''),
            'billing_period' => (string) ($row['billing_period'] ?? 'monthly'),
        ])
        ->values()
        ->all();

    if ($formPlanRows === []) {
        $formPlanRows = [['id' => null, 'name' => '', 'price' => '', 'billing_period' => 'monthly']];
    }

    $selectedCountry = strtoupper((string) old('country', $gym->country ?: 'GB'));
@endphp

@push('head')
    <style @cspNonce>
        .onboarding-plan-row {
            display: grid;
            grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.4fr) auto;
            gap: 10px;
            align-items: end;
            margin-bottom: 10px;
        }

        .onboarding-plan-row-action {
            padding-bottom: 2px;
        }

        .onboarding-tz-clock {
            display: flex;
            align-items: baseline;
            gap: 10px;
            margin-top: 8px;
            padding: 10px 14px;
            border-radius: 10px;
            background: var(--app-surface-alt, #f1f5f9);
        }

        .onboarding-tz-clock-time {
            font-size: 22px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: var(--app-text, #0f172a);
        }

        .onboarding-tz-clock-date {
            font-size: 13px;
            color: var(--app-text-muted, #64748b);
        }

        .onboarding-launch-panel {
            margin-top: 14px;
            padding: 12px 14px;
            border-radius: 10px;
            border: 1px solid var(--app-border, #e2e8f0);
        }

        .onboarding-launch-bar {
            height: 6px;
            overflow: hidden;
            border-radius: 999px;
            background: var(--app-border, #e2e8f0);
            margin-top: 8px;
        }

        .onboarding-launch-bar > div {
            height: 100%;
            border-radius: 999px;
            background: #006bff;
            transition: width 500ms ease;
        }

        .onboarding-launch-panel[data-state="failed"] {
            border-color: #fecaca;
            background: #fef2f2;
        }

        .onboarding-launch-panel[data-state="succeeded"] {
            border-color: #a7f3d0;
            background: #ecfdf5;
        }

        @media (max-width: 720px) {
            .onboarding-plan-row {
                grid-template-columns: 1fr;
                padding-bottom: 12px;
                border-bottom: 1px solid var(--app-border, #e2e8f0);
            }
        }
    </style>
@endpush

@section('content')
<div class="space-y-6">

    {{-- Progress header --}}
    <div class="app-card">
        <div class="app-card-head">
            <div>
                <p class="app-card-sub" style="text-transform:uppercase; letter-spacing:0.1em; font-weight:700;">Owner Onboarding</p>
                <h1 class="app-card-title" style="font-size:22px; margin-top:4px;">Welcome, {{ $owner->first_name ?: $owner->name }}</h1>
                <p class="app-card-sub" style="margin-top:6px;">
                    Complete these steps to launch <strong>{{ $gym->name }}</strong>. Your {{ $trialDays }}-day trial starts when you finish.
                </p>
            </div>
            <div style="text-align:center; padding:12px 20px; border-radius:12px; background:var(--app-surface-alt,#f1f5f9);">
                <p class="app-card-sub" style="text-transform:uppercase; letter-spacing:0.08em;">Progress</p>
                <p class="app-card-title" style="font-size:20px; margin-top:2px;" data-onboarding-progress-count>{{ $stepsCompleted }}/{{ $totalSteps }}</p>
            </div>
        </div>
        <div style="height:8px; overflow:hidden; border-radius:999px; background:var(--app-border,#e2e8f0);">
            <div style="height:100%; border-radius:999px; background:#006bff; transition:width 500ms ease; width:{{ $progressPercent }}%;"></div>
        </div>
    </div>

    {{-- Subdomain step --}}
    <div class="app-card">
        <div class="app-card-head">
            <h2 class="app-card-title">1. Pick Your Web Address</h2>
            @if($domainCompleted)
                <span style="border-radius:999px; background:#d1fae5; padding:3px 10px; font-size:11px; font-weight:700; color:#065f46;">Saved</span>
            @endif
        </div>

        @if($domainCompleted && $savedHostname !== '')
            <p class="app-card-sub">
                You and your members will sign in at <strong>{{ $savedHostname }}</strong>.
            </p>
        @else
            <form method="POST" action="{{ route('owner.onboarding.step', ['step' => 'domain-email']) }}" class="space-y-3">
                @csrf
                <div>
                    <label for="subdomain_prefix" class="form-label">Your address on {{ $subdomainBaseDomain }}</label>
                    <div class="flex items-center gap-2">
                        <input id="subdomain_prefix"
                               name="subdomain_prefix"
                               value="{{ old('subdomain_prefix', $suggestedSubdomain) }}"
                               maxlength="63"
                               pattern="[A-Za-z0-9]([A-Za-z0-9\-]{0,61}[A-Za-z0-9])?"
                               class="form-input"
                               style="text-transform:lowercase; max-width:280px;"
                               autocomplete="off"
                               required>
                        <span style="font-size:14px; font-weight:600; color:var(--app-text-muted,#64748b); white-space:nowrap;">.{{ $subdomainBaseDomain }}</span>
                    </div>
                    <p class="app-card-sub" style="margin-top:6px;">
                        Letters, numbers and hyphens only. This is where you and your members will sign in.
                    </p>
                </div>
                <button type="submit" class="btn-primary">Save Web Address</button>
            </form>
        @endif
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">

        {{-- Address step --}}
        <div class="app-card">
            <div class="app-card-head">
                <h2 class="app-card-title">2. Gym Address &amp; Location</h2>
                @if($addressCompleted)
                    <span style="border-radius:999px; background:#d1fae5; padding:3px 10px; font-size:11px; font-weight:700; color:#065f46;">Saved</span>
                @endif
            </div>
            <form method="POST" action="{{ route('owner.onboarding.step', ['step' => 'address']) }}" class="space-y-3">
                @csrf
                <div>
                    <label for="address_line_1" class="form-label">Address line 1</label>
                    <input id="address_line_1" name="address_line_1" value="{{ old('address_line_1', $gym->address_line_1) }}" class="form-input" required>
                </div>
                <div>
                    <label for="address_line_2" class="form-label">Address line 2 (optional)</label>
                    <input id="address_line_2" name="address_line_2" value="{{ old('address_line_2', $gym->address_line_2) }}" class="form-input">
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="city" class="form-label">City</label>
                        <input id="city" name="city" value="{{ old('city', $gym->city) }}" class="form-input" required>
                    </div>
                    <div>
                        <label for="county" class="form-label">County (optional)</label>
                        <input id="county" name="county" value="{{ old('county', $gym->county) }}" class="form-input">
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="postcode" class="form-label">Postcode</label>
                        <input id="postcode" name="postcode" value="{{ old('postcode', $gym->postcode) }}" class="form-input" required>
                    </div>
                    <div>
                        <label for="country" class="form-label">Country</label>
                        <select id="country" name="country" class="form-input" required data-gym-country>
                            @foreach($countries as $country)
                                <option value="{{ $country['code'] }}" @selected($selectedCountry === $country['code'])>{{ $country['name'] }}</option>
                            @endforeach
                        </select>
                        @error('country')
                            <p style="font-size:13px; color:#b91c1c; margin-top:4px;">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                <button type="submit" class="btn-primary">Save Address</button>
            </form>
        </div>

        {{-- Server location + time zone step --}}
        <div class="app-card" data-server-step>
            <div class="app-card-head">
                <h2 class="app-card-title">3. Server Location, Time Zone &amp; Currency</h2>
                @if($serverCompleted)
                    <span style="border-radius:999px; background:#d1fae5; padding:3px 10px; font-size:11px; font-weight:700; color:#065f46;">Saved</span>
                @endif
            </div>
            <p class="app-card-sub">
                @if($serverStep['autoLaunchEnabled'])
                    Your gym gets its own server, set up when you finish onboarding. Pick where it should be — closer means faster pages for you and your members — plus the time zone and currency your gym works in.
                @else
                    Pick where your gym's server should be — closer means faster pages for you and your members — plus the time zone and currency your gym works in.
                @endif
            </p>

            <script @cspNonce type="application/json" data-server-step-data>@json($serverStep)</script>

            <form method="POST" action="{{ route('owner.onboarding.step', ['step' => 'server']) }}" class="space-y-3" style="margin-top:12px;">
                @csrf
                <div>
                    <label for="server_country" class="form-label">Which country would you like your server in?</label>
                    <select id="server_country" class="form-input" data-server-country {{ $serverStep['regionLocked'] ? 'disabled' : '' }}></select>
                    <p class="app-card-sub" style="margin-top:6px;" data-server-country-hint>Listed nearest to your gym first.</p>
                </div>
                <div>
                    <label for="vultr_region" class="form-label">Server location</label>
                    <select id="vultr_region" name="vultr_region" class="form-input" required data-server-region {{ $serverStep['regionLocked'] ? 'disabled' : '' }}></select>
                    @if($serverStep['regionLocked'])
                        <input type="hidden" name="vultr_region" value="{{ $serverStep['selectedRegion'] }}">
                        <p class="app-card-sub" style="margin-top:6px;">Your server location is set. Contact support if it needs to move.</p>
                    @endif
                    @error('vultr_region')
                        <p style="font-size:13px; color:#b91c1c; margin-top:4px;">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="timezone" class="form-label">Time zone for your gym and server</label>
                    <select id="timezone" name="timezone" class="form-input" required data-server-timezone></select>
                    <div class="onboarding-tz-clock" data-tz-clock hidden>
                        <span class="onboarding-tz-clock-time" data-tz-clock-time>--:--:--</span>
                        <span class="onboarding-tz-clock-date" data-tz-clock-date></span>
                    </div>
                    <p class="app-card-sub" style="margin-top:6px;">Class times, check-ins and reports use this time zone. You can change it later in Settings.</p>
                    @error('timezone')
                        <p style="font-size:13px; color:#b91c1c; margin-top:4px;">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <label for="currency" class="form-label">Currency</label>
                    <select id="currency" name="currency" class="form-input" required data-server-currency>
                        @foreach($serverStep['currencies'] as $option)
                            <option value="{{ $option['value'] }}" @selected($serverStep['selectedCurrency'] === $option['value'])>{{ $option['label'] }}</option>
                        @endforeach
                    </select>
                    <p class="app-card-sub" style="margin-top:6px;">Membership plans, payments and reports are priced in this currency.</p>
                    @error('currency')
                        <p style="font-size:13px; color:#b91c1c; margin-top:4px;">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" class="btn-primary">{{ $serverCompleted ? 'Update' : 'Save' }}</button>
            </form>

            @if($serverLaunch)
                <div class="onboarding-launch-panel" data-launch-panel data-state="{{ $serverLaunch['status'] }}" data-poll-url="{{ $serverStep['statusUrl'] }}" data-in-flight="{{ $serverLaunch['inFlight'] ? '1' : '0' }}">
                    <div class="flex items-center justify-between gap-3">
                        <p style="font-size:13px; font-weight:700; color:var(--app-text,#0f172a);">
                            Your server{{ $serverLaunch['city'] !== '' ? ' in '.$serverLaunch['city'] : '' }}
                        </p>
                        <span style="font-size:12px; font-weight:700; color:var(--app-text-muted,#64748b);" data-launch-progress>{{ $serverLaunch['progress'] }}%</span>
                    </div>
                    <div class="onboarding-launch-bar"><div style="width:{{ $serverLaunch['progress'] }}%;" data-launch-bar></div></div>
                    <p class="app-card-sub" style="margin-top:8px;" data-launch-message>{{ $serverLaunch['message'] }}</p>
                </div>
            @endif
        </div>

    </div>

    {{-- Plans step --}}
    <div class="app-card">
        <div class="app-card-head">
            <h2 class="app-card-title">4. Add Your Membership Plans</h2>
            @if($plansCompleted)
                <span style="border-radius:999px; background:#d1fae5; padding:3px 10px; font-size:11px; font-weight:700; color:#065f46;">Saved</span>
            @endif
        </div>
        <p class="app-card-sub">
            These are the plans your members buy. You can change the details or add more at any time under Memberships.
        </p>
        <form method="POST" action="{{ route('owner.onboarding.step', ['step' => 'plans']) }}" class="space-y-3" data-plan-rows-form>
            @csrf
            <div data-plan-rows>
                @foreach($formPlanRows as $index => $row)
                    <div class="onboarding-plan-row" data-plan-row>
                        @if($row['id'])
                            <input type="hidden" name="plans[{{ $index }}][id]" value="{{ $row['id'] }}">
                        @endif
                        <div>
                            <label class="form-label" for="plan_name_{{ $index }}">Plan name</label>
                            <input id="plan_name_{{ $index }}"
                                   type="text"
                                   name="plans[{{ $index }}][name]"
                                   value="{{ $row['name'] }}"
                                   class="form-input"
                                   placeholder="Monthly"
                                   maxlength="100"
                                   required>
                        </div>
                        <div>
                            <label class="form-label" for="plan_price_{{ $index }}">Price (<span data-currency-symbol>{{ $currencySymbol }}</span>)</label>
                            <input id="plan_price_{{ $index }}"
                                   type="number"
                                   name="plans[{{ $index }}][price]"
                                   value="{{ $row['price'] }}"
                                   class="form-input"
                                   step="0.01"
                                   min="0"
                                   placeholder="30.00"
                                   required>
                        </div>
                        <div>
                            <label class="form-label" for="plan_period_{{ $index }}">Billing period</label>
                            <select id="plan_period_{{ $index }}" name="plans[{{ $index }}][billing_period]" class="form-input">
                                @foreach($billingPeriods as $value => $label)
                                    <option value="{{ $value }}" @selected($row['billing_period'] === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="onboarding-plan-row-action">
                            @if($row['id'])
                                <span class="app-card-sub" style="font-size:11px;">Saved</span>
                            @else
                                <button type="button" class="btn-secondary" data-remove-plan-row aria-label="Remove this plan">Remove</button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            <template data-plan-row-template>
                <div class="onboarding-plan-row" data-plan-row>
                    <div>
                        <label class="form-label">Plan name</label>
                        <input type="text" name="plans[__INDEX__][name]" class="form-input" placeholder="Monthly" maxlength="100" required>
                    </div>
                    <div>
                        <label class="form-label">Price (<span data-currency-symbol>{{ $currencySymbol }}</span>)</label>
                        <input type="number" name="plans[__INDEX__][price]" class="form-input" step="0.01" min="0" placeholder="30.00" required>
                    </div>
                    <div>
                        <label class="form-label">Billing period</label>
                        <select name="plans[__INDEX__][billing_period]" class="form-input">
                            @foreach($billingPeriods as $value => $label)
                                <option value="{{ $value }}" @selected($value === 'monthly')>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="onboarding-plan-row-action">
                        <button type="button" class="btn-secondary" data-remove-plan-row aria-label="Remove this plan">Remove</button>
                    </div>
                </div>
            </template>

            @error('plans')
                <p style="font-size:13px; color:#b91c1c;">{{ $message }}</p>
            @enderror

            <div class="flex items-center gap-2">
                <button type="button" class="btn-secondary" data-add-plan-row>Add another plan</button>
                <button type="submit" class="btn-primary">Save Plans</button>
            </div>
        </form>
    </div>

    {{-- Complete step --}}
    <div class="app-card">
        <div class="app-card-head">
            <div>
                <h2 class="app-card-title">Finish Setup &amp; Start Trial</h2>
                <p class="app-card-sub" style="margin-top:4px;">
                    Completing onboarding sets your account to <strong>active_trial</strong> and starts your {{ $trialDays }}-day countdown.
                    @if($serverStep['autoLaunchEnabled'])
                        It also starts building your own server — we email you the sign-in link when it is ready.
                    @endif
                </p>
            </div>
            <form method="POST" action="{{ route('owner.onboarding.complete') }}">
                @csrf
                <button type="submit" class="btn-primary" data-complete-button {{ $canComplete ? '' : 'disabled' }}>
                    Complete Onboarding
                </button>
            </form>
        </div>
    </div>

</div>
@endsection

@push('scripts')
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.querySelector('[data-plan-rows-form]');
    if (!form) return;

    const rows = form.querySelector('[data-plan-rows]');
    const template = form.querySelector('[data-plan-row-template]');
    const addButton = form.querySelector('[data-add-plan-row]');
    if (!rows || !template || !addButton) return;

    // Names are indexed, so every row gets renumbered whenever one is added or removed.
    const renumber = () => {
        rows.querySelectorAll('[data-plan-row]').forEach((row, index) => {
            row.querySelectorAll('input[name], select[name]').forEach((field) => {
                field.name = field.name.replace(/plans\[[^\]]*\]/, 'plans[' + index + ']');
            });
        });
    };

    addButton.addEventListener('click', function () {
        const markup = template.innerHTML.replace(/__INDEX__/g, String(rows.querySelectorAll('[data-plan-row]').length));
        rows.insertAdjacentHTML('beforeend', markup);
        renumber();

        const added = rows.querySelector('[data-plan-row]:last-child input[type="text"]');
        if (added) added.focus();
    });

    rows.addEventListener('click', function (event) {
        const button = event.target.closest('[data-remove-plan-row]');
        if (!button) return;

        const row = button.closest('[data-plan-row]');
        if (!row) return;

        // Never leave the owner with nothing to fill in.
        if (rows.querySelectorAll('[data-plan-row]').length <= 1) {
            row.querySelectorAll('input').forEach((field) => { field.value = ''; });

            return;
        }

        row.remove();
        renumber();
    });
});
</script>
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function () {
    const root = document.querySelector('[data-server-step]');
    if (!root) return;

    const dataNode = root.querySelector('[data-server-step-data]');
    let data;
    try {
        data = JSON.parse(dataNode ? dataNode.textContent : '{}');
    } catch (error) {
        return;
    }

    const locations = Array.isArray(data.locations) ? data.locations : [];
    const centres = data.countryCentres || {};
    const timezonesByCountry = data.timezonesByCountry || {};
    const allTimezones = Array.isArray(data.allTimezones) ? data.allTimezones : [];

    const gymCountrySelect = document.querySelector('[data-gym-country]');
    const countrySelect = root.querySelector('[data-server-country]');
    const regionSelect = root.querySelector('[data-server-region]');
    const timezoneSelect = root.querySelector('[data-server-timezone]');
    const countryHint = root.querySelector('[data-server-country-hint]');
    if (!countrySelect || !regionSelect || !timezoneSelect) return;

    let selectedRegion = String(data.selectedRegion || '');
    let selectedTimezone = String(data.selectedTimezone || '');
    // Until the owner picks by hand, both follow the gym's country.
    let regionTouched = Boolean(data.stepCompleted) || Boolean(data.regionLocked);
    let timezoneTouched = Boolean(data.stepCompleted);

    const gymCountry = () => {
        const fromForm = gymCountrySelect ? String(gymCountrySelect.value || '').toUpperCase() : '';
        return fromForm || String(data.gymCountry || 'GB').toUpperCase();
    };

    const distanceKm = (aLat, aLng, bLat, bLng) => {
        const toRad = (deg) => (deg * Math.PI) / 180;
        const dLat = toRad(bLat - aLat);
        const dLng = toRad(bLng - aLng);
        const h = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(aLat)) * Math.cos(toRad(bLat)) * Math.sin(dLng / 2) ** 2;
        return 6371 * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
    };

    const formatDistance = (km) => {
        if (km === null || km === undefined) return '';
        if (km < 100) return 'under 100 km away';
        return 'about ' + Math.round(km / 50) * 50 + ' km away';
    };

    // Every location, nearest to the gym's country first.
    const rankedLocations = () => {
        const centre = centres[gymCountry()];
        return locations
            .map((location) => ({
                ...location,
                distance: centre ? distanceKm(centre[0], centre[1], location.lat, location.lng) : null,
            }))
            .sort((a, b) => {
                if (a.distance === null || b.distance === null) return a.city.localeCompare(b.city);
                return a.distance - b.distance || a.city.localeCompare(b.city);
            });
    };

    // Countries that have a location, nearest first, each carrying its locations.
    const rankedCountries = (ranked) => {
        const seen = new Map();
        ranked.forEach((location) => {
            if (!seen.has(location.country)) {
                seen.set(location.country, { code: location.country, name: location.countryName, distance: location.distance, locations: [] });
            }
            seen.get(location.country).locations.push(location);
        });
        return Array.from(seen.values());
    };

    const fillCountries = () => {
        const ranked = rankedLocations();
        const countries = rankedCountries(ranked);
        const current = selectedRegion ? ranked.find((location) => location.id === selectedRegion) : null;
        const currentCountry = current ? current.country : (countries[0] ? countries[0].code : '');

        countrySelect.innerHTML = '';
        countries.forEach((country, index) => {
            const option = document.createElement('option');
            option.value = country.code;
            const count = country.locations.length;
            let label = country.name;
            if (index === 0) label += ' — nearest to you';
            else if (country.distance !== null) label += ' — ' + formatDistance(country.distance);
            if (count > 1) label += ' (' + count + ' locations)';
            option.textContent = label;
            option.selected = country.code === currentCountry;
            countrySelect.appendChild(option);
        });

        if (countryHint) {
            const home = gymCountry();
            const homeName = (countries.find((country) => country.code === home) || {}).name;
            countryHint.textContent = homeName
                ? 'Listed nearest to your gym first. There is a server location in ' + homeName + '.'
                : 'Listed nearest to your gym first.';
        }

        fillRegions();
    };

    const fillRegions = () => {
        const ranked = rankedLocations();
        const country = countrySelect.value;
        const options = ranked.filter((location) => location.country === country);

        regionSelect.innerHTML = '';
        options.forEach((location, index) => {
            const option = document.createElement('option');
            option.value = location.id;
            let label = location.city;
            if (location.distance !== null) label += ' — ' + formatDistance(location.distance);
            if (index === 0 && options.length > 1) label += ' (nearest)';
            option.textContent = label;
            regionSelect.appendChild(option);
        });

        const stillValid = options.some((location) => location.id === selectedRegion);
        selectedRegion = stillValid ? selectedRegion : (options[0] ? options[0].id : '');
        regionSelect.value = selectedRegion;
        fillTimezones();
    };

    const timezoneLabel = (zone) => {
        try {
            const parts = new Intl.DateTimeFormat('en-GB', { timeZone: zone, timeZoneName: 'shortOffset' }).formatToParts(new Date());
            const offset = (parts.find((part) => part.type === 'timeZoneName') || {}).value || '';
            return zone.replace(/_/g, ' ') + (offset ? ' (' + offset + ')' : '');
        } catch (error) {
            return zone.replace(/_/g, ' ');
        }
    };

    const addGroup = (label, zones, used) => {
        const fresh = zones.filter((zone) => !used.has(zone));
        if (fresh.length === 0) return;
        const group = document.createElement('optgroup');
        group.label = label;
        fresh.forEach((zone) => {
            used.add(zone);
            const option = document.createElement('option');
            option.value = zone;
            option.textContent = timezoneLabel(zone);
            group.appendChild(option);
        });
        timezoneSelect.appendChild(group);
    };

    // Time zones for the gym's country first, then the server's country, then everything else.
    const fillTimezones = () => {
        const home = gymCountry();
        const serverCountry = countrySelect.value;
        const homeZones = timezonesByCountry[home] || [];
        const serverZones = timezonesByCountry[serverCountry] || [];
        const used = new Set();

        timezoneSelect.innerHTML = '';
        const homeName = (locations.find((location) => location.country === home) || {}).countryName
            || (gymCountrySelect && gymCountrySelect.selectedOptions[0] ? gymCountrySelect.selectedOptions[0].textContent : home);
        addGroup('Time zones in ' + homeName, homeZones, used);
        if (serverCountry !== home) {
            const serverName = (locations.find((location) => location.country === serverCountry) || {}).countryName || serverCountry;
            addGroup('Time zones in ' + serverName, serverZones, used);
        }
        addGroup('All time zones', allTimezones, used);

        // Follow the gym's country until the owner picks a zone by hand.
        if (!timezoneTouched && homeZones.length && !homeZones.includes(selectedTimezone)) {
            selectedTimezone = homeZones[0];
        }
        if (!selectedTimezone) {
            selectedTimezone = homeZones[0] || 'UTC';
        }
        timezoneSelect.value = selectedTimezone;
        if (timezoneSelect.value !== selectedTimezone) {
            const option = document.createElement('option');
            option.value = selectedTimezone;
            option.textContent = timezoneLabel(selectedTimezone);
            timezoneSelect.appendChild(option);
            timezoneSelect.value = selectedTimezone;
        }
        tickClock();
    };

    // Live clock in the chosen time zone.
    const clock = root.querySelector('[data-tz-clock]');
    const clockTime = root.querySelector('[data-tz-clock-time]');
    const clockDate = root.querySelector('[data-tz-clock-date]');
    const tickClock = () => {
        const zone = timezoneSelect.value;
        if (!clock || !clockTime || !clockDate || !zone) return;
        try {
            const now = new Date();
            clockTime.textContent = new Intl.DateTimeFormat('en-GB', { timeZone: zone, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(now);
            clockDate.textContent = 'now in ' + zone.replace(/_/g, ' ') + ' · '
                + new Intl.DateTimeFormat('en-GB', { timeZone: zone, weekday: 'short', day: 'numeric', month: 'short' }).format(now);
            clock.hidden = false;
        } catch (error) {
            clock.hidden = true;
        }
    };
    setInterval(tickClock, 1000);

    // Currency: suggested from the gym's country until the owner picks one;
    // the plan price labels follow it.
    const currencySelect = root.querySelector('[data-server-currency]');
    const currencyByCountry = data.currencyByCountry || {};
    const currencySymbols = data.currencySymbols || { GBP: '£', EUR: '€', USD: '$', AUD: 'A$', CAD: 'C$' };
    let currencyTouched = Boolean(data.currencyChosen);
    const syncCurrencySymbol = () => {
        if (!currencySelect) return;
        const symbol = currencySymbols[currencySelect.value] || (currencySelect.value + ' ');
        document.querySelectorAll('[data-currency-symbol]').forEach((node) => { node.textContent = symbol; });
    };
    const suggestCurrency = () => {
        if (!currencySelect || currencyTouched) return;
        const suggested = currencyByCountry[gymCountry()];
        if (suggested && Array.from(currencySelect.options).some((option) => option.value === suggested)) {
            currencySelect.value = suggested;
        }
        syncCurrencySymbol();
    };
    if (currencySelect) {
        currencySelect.addEventListener('change', () => { currencyTouched = true; syncCurrencySymbol(); });
    }

    countrySelect.addEventListener('change', () => { regionTouched = true; selectedRegion = ''; fillRegions(); });
    regionSelect.addEventListener('change', () => { regionTouched = true; selectedRegion = regionSelect.value; });
    timezoneSelect.addEventListener('change', () => { timezoneTouched = true; selectedTimezone = timezoneSelect.value; tickClock(); });
    if (gymCountrySelect) {
        gymCountrySelect.addEventListener('change', () => {
            if (!regionTouched) selectedRegion = '';
            fillCountries();
            suggestCurrency();
        });
    }

    fillCountries();
    suggestCurrency();

    // While a server is being built, keep the progress panel current.
    const panel = root.querySelector('[data-launch-panel]');
    if (!panel || panel.dataset.inFlight !== '1') return;

    const pollUrl = panel.dataset.pollUrl;
    const bar = panel.querySelector('[data-launch-bar]');
    const progressLabel = panel.querySelector('[data-launch-progress]');
    const message = panel.querySelector('[data-launch-message]');
    const progressCount = document.querySelector('[data-onboarding-progress-count]');

    const poll = () => {
        fetch(pollUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : null))
            .then((payload) => {
                if (!payload || !payload.launch) return;
                const launch = payload.launch;
                if (bar) bar.style.width = launch.progress + '%';
                if (progressLabel) progressLabel.textContent = launch.progress + '%';
                if (message) message.textContent = launch.message;
                panel.dataset.state = launch.status;
                if (progressCount) progressCount.textContent = payload.stepsCompleted + '/' + payload.totalSteps;
                if (!launch.inFlight) {
                    panel.dataset.inFlight = '0';
                    return;
                }
                setTimeout(poll, 15000);
            })
            .catch(() => { setTimeout(poll, 30000); });
    };
    setTimeout(poll, 15000);
});
</script>
@endpush
