@props([
    'website',
    'page' => 'home',
])

@php
    $section = data_get($website, "custom_sections.{$page}", []);
    $html = trim((string) data_get($section, 'html', ''));
    $isEnabled = (bool) data_get($section, 'enabled', false);
    $isStrengthTemplate = (string) data_get($website, 'template.key') === 'strength';
@endphp

@if ($isEnabled && $html !== '')
    <section
        data-owner-custom-section="{{ $page }}"
        class="{{ $isStrengthTemplate ? 'border-b border-white/15 bg-black px-5 py-12 sm:px-8 lg:py-16' : 'py-8' }}"
    >
        <div
            class="{{ $isStrengthTemplate ? 'mx-auto max-w-[92rem] text-white/72 [&_a]:text-white [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l [&_blockquote]:border-white/30 [&_blockquote]:pl-5 [&_h2]:font-[var(--tenant-font-display)] [&_h2]:text-3xl [&_h2]:font-extrabold [&_h2]:uppercase [&_h2]:leading-tight [&_h2]:text-white sm:[&_h2]:text-5xl [&_h3]:font-[var(--tenant-font-display)] [&_h3]:text-2xl [&_h3]:font-extrabold [&_h3]:uppercase [&_h3]:text-white [&_h4]:font-semibold [&_h4]:uppercase [&_h4]:text-white [&_hr]:border-white/15 [&_img]:max-h-[32rem] [&_img]:w-full [&_img]:rounded-none [&_img]:object-cover [&_li]:mt-2 [&_p]:max-w-3xl [&_p]:text-base [&_p]:leading-7 [&_p]:text-white/72 [&_section]:space-y-5 [&_ul]:list-disc [&_ul]:pl-5' : 'mx-auto max-w-6xl rounded-[2rem] border border-white/10 bg-white/8 px-5 py-8 text-white/72 shadow-2xl shadow-black/20 backdrop-blur-xl sm:px-8 [&_a]:font-semibold [&_a]:text-[var(--brand-primary)] [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l [&_blockquote]:border-white/20 [&_blockquote]:pl-5 [&_h2]:font-[var(--tenant-font-display)] [&_h2]:text-3xl [&_h2]:font-black [&_h2]:tracking-tight [&_h2]:text-white [&_h3]:font-[var(--tenant-font-display)] [&_h3]:text-2xl [&_h3]:font-bold [&_h3]:text-white [&_h4]:font-semibold [&_h4]:text-white [&_hr]:border-white/12 [&_img]:max-h-[32rem] [&_img]:w-full [&_img]:rounded-[1.5rem] [&_img]:object-cover [&_li]:mt-2 [&_p]:max-w-3xl [&_p]:text-base [&_p]:leading-7 [&_p]:text-white/72 [&_section]:space-y-5 [&_ul]:list-disc [&_ul]:pl-5' }}"
        >
            {!! $html !!}
        </div>
    </section>
@endif
