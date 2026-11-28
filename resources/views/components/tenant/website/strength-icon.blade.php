{{-- Callers pass their own size class; merging a default here would emit two
     conflicting h-*/w-* classes and let stylesheet order decide the winner. --}}
@props(['name' => 'check'])
<svg aria-hidden="true" {{ $attributes }} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
    @switch($name)
        @case('people')
            <path d="M16 21v-2a4 4 0 0 0-8 0v2"></path><circle cx="12" cy="7" r="4"></circle><path d="M20 21v-2a3 3 0 0 0-2-2.83"></path>
            @break
        @case('community')
            <circle cx="9" cy="8" r="3"></circle><circle cx="17" cy="10" r="2.4"></circle><path d="M3 20v-1.6A4.4 4.4 0 0 1 7.4 14h3.2a4.4 4.4 0 0 1 4.4 4.4V20"></path><path d="M17 15.4h.6a3.4 3.4 0 0 1 3.4 3.4V20"></path>
            @break
        @case('target')
            <circle cx="12" cy="12" r="8.5"></circle><circle cx="12" cy="12" r="4.6"></circle><circle cx="12" cy="12" r="1.1" fill="currentColor" stroke="none"></circle>
            @break
        @case('discipline')
            <path d="M12 3.2 19 6v5.4c0 4.2-2.8 7.4-7 9.4-4.2-2-7-5.2-7-9.4V6l7-2.8Z"></path><path d="m9.2 12.1 1.9 1.9 3.7-3.9"></path>
            @break
        @case('trophy')
            <path d="M8 21h8"></path><path d="M12 17v4"></path><path d="M7 4h10v5a5 5 0 0 1-10 0V4Z"></path><path d="M5 5H3v3a4 4 0 0 0 4 4"></path><path d="M19 5h2v3a4 4 0 0 1-4 4"></path>
            @break
        @case('strength')
            <path d="M7 20v-7a5 5 0 0 1 10 0v1"></path><path d="M7 13H5a2 2 0 0 1 0-4h2"></path><path d="M17 13h2a2 2 0 0 0 0-4h-2"></path><path d="M12 4v5"></path>
            @break
        @case('calendar')
            <path d="M8 2v4"></path><path d="M16 2v4"></path><path d="M3 10h18"></path><rect x="3" y="4" width="18" height="18" rx="2"></rect>
            @break
        @case('heart')
            <path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.6l-1-1a5.5 5.5 0 1 0-7.8 7.8l1 1L12 21l7.8-7.6 1-1a5.5 5.5 0 0 0 0-7.8Z"></path><path d="M3.5 12H8l2-3 4 6 2-3h4.5"></path>
            @break
        @case('bolt')
            <path d="M13 2 4.5 13.4H11l-1 8.6 8.5-11.4H12l1-8.6Z"></path>
            @break
        @case('phone')
            <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.3 1.8.6 2.6a2 2 0 0 1-.5 2.1L8 9.7a16 16 0 0 0 6.3 6.3l1.3-1.2a2 2 0 0 1 2.1-.5c.8.3 1.7.5 2.6.6a2 2 0 0 1 1.7 2Z"></path>
            @break
        @case('mail')
            <path d="m22 7-9 5.7a2 2 0 0 1-2 0L2 7"></path><rect x="2" y="4" width="20" height="16" rx="2"></rect>
            @break
        @case('pin')
            <path d="M12 21s7-5.2 7-11a7 7 0 1 0-14 0c0 5.8 7 11 7 11Z"></path><circle cx="12" cy="10" r="2.4"></circle>
            @break
        @case('barbell')
            <path d="M6 7v10"></path><path d="M18 7v10"></path><path d="M3 12h18"></path><path d="M9 9v6"></path><path d="M15 9v6"></path>
            @break
        @case('arrow-right')
            <path d="M5 12h14"></path><path d="m13 6 6 6-6 6"></path>
            @break
        @default
            <circle cx="12" cy="12" r="8.5"></circle><path d="m8.6 12.2 2.3 2.3 4.5-4.7"></path>
    @endswitch
</svg>
