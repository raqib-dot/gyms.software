@props([
    'containerClass' => '',
    'selectClass' => '',
    'id' => 'language-switcher',
])

@php
    $supportedLocales = collect(config('localization.supported_locales', ['en']))
        ->filter(fn (mixed $locale): bool => is_string($locale) && trim($locale) !== '')
        ->map(fn (string $locale): string => str_replace('-', '_', trim($locale)))
        ->values();
    $localeLabels = config('localization.locale_labels', []);
    if (!is_array($localeLabels)) {
        $localeLabels = [];
    }
    $localeFlags = config('localization.locale_flags', []);
    if (!is_array($localeFlags)) {
        $localeFlags = [];
    }
    $currentLocale = app()->getLocale();
@endphp

@if ($supportedLocales->count() > 1)
    <form method="POST" action="{{ route('locale.update', absolute: false) }}" class="{{ $containerClass }}">
        @csrf
        <input type="hidden" name="redirect_to" value="{{ request()->getRequestUri() }}">
        <label for="{{ $id }}" class="sr-only">{{ __('common.language') }}</label>
        <select id="{{ $id }}" name="locale" data-language-switcher class="{{ $selectClass }}">
            @foreach ($supportedLocales as $localeCode)
                @php
                    $localeLabel = is_string($localeLabels[$localeCode] ?? null) && trim((string) $localeLabels[$localeCode]) !== ''
                        ? (string) $localeLabels[$localeCode]
                        : strtoupper($localeCode);
                    $localeFlag = is_string($localeFlags[$localeCode] ?? null) && trim((string) $localeFlags[$localeCode]) !== ''
                        ? trim((string) $localeFlags[$localeCode])
                        : '🌐';
                @endphp
                <option value="{{ $localeCode }}" {{ $currentLocale === $localeCode ? 'selected' : '' }}>
                    {{ $localeFlag }} {{ $localeLabel }}
                </option>
            @endforeach
        </select>
        <noscript>
            <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-full border px-4 text-sm font-semibold">
                {{ __('common.apply') }}
            </button>
        </noscript>
    </form>
    @once
        {{-- Inline event handlers are blocked by the CSP (script-src has no 'unsafe-inline'),
             so auto-submit is bound here via a nonce'd delegated listener. --}}
        @include('tenant.templates.partials.language-switcher-script')
    @endonce
@endif
