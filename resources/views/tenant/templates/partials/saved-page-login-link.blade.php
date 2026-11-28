{{--
    The visitor's sign-in link for a saved ("Use edited page") page, in place of
    the owner's Dashboard button the page was saved with. Each one copies the
    link the live template shows a visitor in that spot, so the saved page looks
    the same: components/tenant/website/nav.blade.php for the header and menus,
    components/tenant/website/footer.blade.php for the footer. Change them
    together. Anything not listed gets a plain link keeping the saved classes.
--}}
@php
    $memberLoginHref = route('member.login', [], false);
    // The live footer sends visitors to the gym sign-in page, not the member one.
    $footerLoginHref = route('gym.login', [], false);
    $loginLabel = __('website.ui.login');
    $key = ($template ?? '').':'.($position ?? '');
@endphp
@switch($key)
    @case('strength:desktop')
<a href="{{ $memberLoginHref }}" data-strength-member-login="header" class="hidden min-h-[44px] items-center justify-center rounded-xl border border-white/16 bg-white/[0.035] px-4 font-[var(--tenant-font-mono)] text-[0.68rem] font-bold uppercase tracking-[0.12em] text-white/72 shadow-[inset_0_1px_0_rgba(255,255,255,0.08)] transition duration-300 hover:border-white/34 hover:text-white min-[1180px]:inline-flex">{{ $loginLabel }}</a>
        @break
    @case('strength:mobile-menu')
<a href="{{ $memberLoginHref }}" data-strength-member-login="mobile" class="flex min-h-14 w-full items-center justify-center rounded-xl border border-white/18 bg-white/[0.045] font-[var(--tenant-font-mono)] text-[0.72rem] font-bold uppercase tracking-[0.14em] text-white/78 transition duration-200 active:scale-95">{{ $loginLabel }}</a>
        @break
    @case('strength:footer')
<a href="{{ $footerLoginHref }}" data-strength-member-login="footer" class="text-sm font-semibold text-white/72 transition duration-200 hover:text-[var(--strength-accent)]">{{ $loginLabel }}</a>
        @break
    @case('boutique:desktop')
<a href="{{ $memberLoginHref }}" data-boutique-login-link class="inline-flex min-h-12 items-center justify-center gap-2 text-[0.94rem] font-medium text-[#5D6C7B] transition duration-200 hover:text-[#0057FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"><svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg> {{ $loginLabel }}</a>
        @break
    @case('boutique:mobile')
<a href="{{ $memberLoginHref }}" data-boutique-mobile-login-shortcut class="ml-auto inline-flex min-h-11 items-center justify-center gap-1.5 px-1 text-sm font-semibold text-[#0057FF] transition duration-200 hover:text-[#0143B5] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4 sm:gap-2 sm:px-2 sm:text-[0.98rem] xl:hidden"><svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg> {{ $loginLabel }}</a>
        @break
    @case('boutique:mobile-menu')
<a href="{{ $memberLoginHref }}" data-boutique-mobile-login-link class="inline-flex min-h-[3.75rem] w-full items-center justify-center gap-3 rounded-[0.5rem] border border-[#0057FF] px-6 text-lg font-semibold text-[#0057FF] transition duration-200 hover:bg-[#EAF2FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#0057FF] focus-visible:ring-offset-4"><svg aria-hidden="true" class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg> {{ $loginLabel }}</a>
        @break
    @case('boutique:footer')
<a href="{{ $footerLoginHref }}" class="block transition hover:text-[#0064E0]">{{ $loginLabel }}</a>
        @break
    @default
<a href="{{ $memberLoginHref }}" data-tenant-member-login-link="{{ $position }}"@if (($savedClass ?? '') !== '') class="{{ $savedClass }}"@endif>{{ $loginLabel }}</a>
@endswitch
