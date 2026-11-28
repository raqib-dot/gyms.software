@props(['label' => null])

@php($waitlistContactUrl = route('contact.localized', ['locale' => app(\App\Services\LocaleResolver::class)->toUrlSegment(app()->getLocale())]))
<a href="{{ $waitlistContactUrl }}" {{ $attributes->class(['registration-waitlist-button']) }} data-registration-waitlist aria-haspopup="dialog">
    <span>{{ $label ?? __('marketing-waitlist.notify') }}</span>
    <svg class="registration-waitlist-icon" width="19" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12h16m-6-6 6 6-6 6" /></svg>
</a>
