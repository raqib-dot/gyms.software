@props([
    'tone' => 'light',
])

@php
    $isDark = $tone === 'dark';
    $labelClass = $isDark ? 'text-xs font-extrabold uppercase tracking-[0.2em] text-white/65' : 'text-xs font-extrabold uppercase tracking-[0.2em] text-slate-500';
    $inputClass = $isDark
        ? 'mt-2 w-full rounded-xl border border-white/14 bg-black/30 px-3 py-2.5 text-sm text-white placeholder:text-white/45 focus:border-white/30 focus:outline-none focus:ring-2 focus:ring-white/20'
        : 'mt-2 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-slate-400 focus:outline-none focus:ring-2 focus:ring-slate-400/25';
    $hintClass = $isDark ? 'text-xs text-rose-300' : 'text-xs text-rose-600';
    $buttonClass = $isDark
        ? 'inline-flex min-h-11 items-center justify-center rounded-xl border border-white/20 bg-white text-sm font-black tracking-tight text-slate-950 transition hover:bg-white/90'
        : 'inline-flex min-h-11 items-center justify-center rounded-xl bg-slate-900 px-4 text-sm font-black tracking-tight text-white transition hover:bg-slate-800';
    $flashClass = $isDark
        ? 'rounded-xl border border-emerald-300/30 bg-emerald-500/15 px-4 py-3 text-sm text-emerald-100'
        : 'rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700';
@endphp

<div id="contact-enquiry-form" class="rounded-[1.5rem] border {{ $isDark ? 'border-white/10 bg-black/15' : 'border-slate-200 bg-slate-50' }} p-5">
    <p class="{{ $isDark ? 'text-white' : 'text-slate-900' }} text-lg font-black tracking-tight">Send us an enquiry</p>
    <p class="mt-1 text-sm {{ $isDark ? 'text-white/72' : 'text-slate-600' }}">Share your question and the gym team will reply by email.</p>

    @if (session('success'))
        <div class="{{ $flashClass }} mt-4">{{ session('success') }}</div>
    @endif

    {{-- Set when the visitor sent too many enquiries; field errors show under each field. --}}
    @if (is_string(session('error')) && trim(session('error')) !== '')
        <div role="alert" data-contact-enquiry-errors class="mt-4 rounded-xl border px-4 py-3 text-sm {{ $isDark ? 'border-rose-300/30 bg-rose-500/15 text-rose-100' : 'border-rose-200 bg-rose-50 text-rose-700' }}">{{ session('error') }}</div>
    @endif

    {{-- Post to this page's language, so the visitor comes back to it. --}}
    <form method="POST" action="{{ rtrim((string) data_get($website ?? [], 'pages.contact.href', '/contact'), '/') }}/enquiry" class="mt-4 grid gap-4" novalidate>
        @csrf

        <div class="grid gap-4 sm:grid-cols-2">
            <label>
                <span class="{{ $labelClass }}">Full name</span>
                <input name="full_name" type="text" value="{{ is_string(old('full_name')) ? old('full_name') : '' }}" required class="{{ $inputClass }}">
                @error('full_name')
                    <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span class="{{ $labelClass }}">Email</span>
                <input name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" required class="{{ $inputClass }}">
                @error('email')
                    <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
                @enderror
            </label>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <label>
                <span class="{{ $labelClass }}">Phone (optional)</span>
                <input name="phone" type="text" value="{{ is_string(old('phone')) ? old('phone') : '' }}" class="{{ $inputClass }}">
                @error('phone')
                    <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
                @enderror
            </label>

            <label>
                <span class="{{ $labelClass }}">Subject</span>
                <input name="subject" type="text" value="{{ is_string(old('subject')) ? old('subject') : '' }}" required class="{{ $inputClass }}">
                @error('subject')
                    <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
                @enderror
            </label>
        </div>

        <label>
            <span class="{{ $labelClass }}">Message</span>
            <textarea name="message" rows="5" required class="{{ $inputClass }}">{{ is_string(old('message')) ? old('message') : '' }}</textarea>
            @error('message')
                <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
            @enderror
        </label>

        <div class="grid gap-3">
            <label class="flex items-start gap-3 rounded-xl border {{ $isDark ? 'border-white/10 bg-white/[0.04] text-white/78' : 'border-slate-200 bg-white text-slate-700' }} p-3">
                <input type="checkbox" name="transactional_consent" value="1" {{ old('transactional_consent') ? 'checked' : '' }} required class="mt-1 h-4 w-4 rounded border-slate-300 text-slate-900 focus:ring-slate-500">
                <span class="text-sm">
                    <strong class="block {{ $isDark ? 'text-white' : 'text-slate-900' }}">Send essential reply emails *</strong>
                    <span class="block text-xs {{ $isDark ? 'text-white/62' : 'text-slate-500' }}">Required so the gym can respond to your enquiry.</span>
                    @error('transactional_consent')
                        <span class="{{ $hintClass }} mt-1 block">{{ $message }}</span>
                    @enderror
                </span>
            </label>
            <label class="flex items-start gap-3 rounded-xl border {{ $isDark ? 'border-white/10 bg-white/[0.04] text-white/78' : 'border-slate-200 bg-white text-slate-700' }} p-3">
                <input type="checkbox" name="marketing_consent" value="1" {{ old('marketing_consent') ? 'checked' : '' }} class="mt-1 h-4 w-4 rounded border-slate-300 text-slate-900 focus:ring-slate-500">
                <span class="text-sm">
                    <strong class="block {{ $isDark ? 'text-white' : 'text-slate-900' }}">Send gym updates</strong>
                    <span class="block text-xs {{ $isDark ? 'text-white/62' : 'text-slate-500' }}">Optional offers, announcements, and training updates.</span>
                </span>
            </label>
        </div>

        <button type="submit" class="{{ $buttonClass }}">Send enquiry</button>
    </form>
</div>
