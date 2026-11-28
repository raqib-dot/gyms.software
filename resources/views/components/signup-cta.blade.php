@props(['href' => null, 'waitlistClass' => null])

@php
    $signups = app(\App\Services\SignupAvailabilityService::class);
@endphp

@if($signups->isOpen())
    <a href="{{ $href ?? route('register') }}" {{ $attributes }}>{{ $slot }}</a>
@else
    {{-- waitlist-class adds layout only; the shared button owns its appearance. --}}
    <x-registration-waitlist-button :label="$signups->closedMessage()" {{ $attributes->except(['class', 'style'])->merge(['class' => $waitlistClass ?? '']) }} />
@endif
