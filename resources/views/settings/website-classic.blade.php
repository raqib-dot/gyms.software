@extends('layouts.app')

@section('title', 'Website Settings')

@section('content')
<div class="space-y-6">
    <div class="flex flex-col gap-2 md:flex-row md:items-end md:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Website Settings</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">Choose a public template, refine the hero copy, control page visibility, and publish when the site is ready.</p>
        </div>
        <div class="flex flex-col items-start gap-2 md:items-end">
            <div class="rounded-2xl border border-indigo-200 bg-indigo-50 px-4 py-3 text-sm text-indigo-900 dark:border-indigo-900/60 dark:bg-indigo-950/40 dark:text-indigo-100">
                <div class="font-semibold">{{ $gym->name }}</div>
                <div class="text-indigo-700 dark:text-indigo-200">Public website module enabled</div>
            </div>
            <a href="{{ route('settings.website') }}" class="text-sm font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-300 dark:hover:text-indigo-200">Open the full editor</a>
        </div>
    </div>

    <form method="POST" action="{{ route('settings.website.update') }}" class="space-y-6">
        @csrf
        @method('PUT')
        <input type="hidden" name="ui[return]" value="classic">
        {{-- Keep existing brand colors when saving from this form (the update endpoint clears any brand field it does not receive). --}}
        <input type="hidden" name="brand[primary]" value="{{ $websiteSettings['brand']['primary'] }}">
        <input type="hidden" name="brand[secondary]" value="{{ $websiteSettings['brand']['secondary'] }}">
        <input type="hidden" name="brand[accent]" value="{{ $websiteSettings['brand']['accent'] }}">

        <section class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
            <div class="mb-6">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-indigo-600 dark:text-indigo-300">Template</p>
                <h2 class="mt-2 text-xl font-semibold text-gray-900 dark:text-white">Choose the website direction</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">The gallery stays data-driven. Your existing gym, class, and membership data still populate the public site by default.</p>
            </div>

            <div class="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
                @foreach ($templates as $template)
                    @php
                        $selected = old('template_key', $websiteSettings['template_key']) === $template['key'];
                    @endphp
                    <label class="group block cursor-pointer rounded-3xl border p-5 transition {{ $selected ? 'border-indigo-500 bg-indigo-50/80 shadow-sm dark:border-indigo-400 dark:bg-indigo-950/40' : 'border-gray-200 bg-white hover:border-indigo-300 hover:shadow-sm dark:border-gray-800 dark:bg-gray-950/40 dark:hover:border-indigo-700' }}">
                        <input class="sr-only" type="radio" name="template_key" value="{{ $template['key'] }}" {{ $selected ? 'checked' : '' }}>
                        <div class="space-y-4" data-preview-path="{{ $template['preview_image_path'] }}">
                            <div class="h-36 rounded-2xl border border-white/20 bg-[radial-gradient(circle_at_top_left,var(--tw-gradient-stops))] from-white/30 via-transparent to-transparent dark:from-white/10" style="background-color: {{ $template['palette']['surface'] }};">
                                <div class="flex h-full items-end justify-between rounded-2xl bg-gradient-to-br from-white/10 via-transparent to-black/10 p-4">
                                    <div>
                                        <div class="text-xs font-semibold uppercase tracking-[0.24em] text-white/70">{{ $template['eyebrow'] }}</div>
                                        <div class="mt-2 text-lg font-semibold text-white">{{ $template['name'] }}</div>
                                    </div>
                                    <div class="rounded-full px-3 py-1 text-xs font-semibold text-white" style="background: linear-gradient(135deg, {{ $template['palette']['primary'] }}, {{ $template['palette']['secondary'] }});">
                                        {{ ucfirst($template['key']) }}
                                    </div>
                                </div>
                            </div>

                            <div>
                                <div class="flex items-center justify-between">
                                    <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ $template['name'] }}</h3>
                                    @if($selected)
                                        <span class="rounded-full bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white">Selected</span>
                                    @endif
                                </div>
                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $template['headline'] }}</p>
                                <p class="mt-3 text-xs font-medium uppercase tracking-[0.18em] text-gray-400 dark:text-gray-500">{{ implode(' / ', $template['supported_pages']) }}</p>
                            </div>
                        </div>
                    </label>
                @endforeach
            </div>

            @error('template_key')
                <p class="mt-3 text-sm text-red-600">{{ $message }}</p>
            @enderror
        </section>

        @php
            $savedLogoWidth = (int) data_get($websiteSettings, 'logo.strength.width', 44);
            $savedLogoMaxHeight = (int) data_get($websiteSettings, 'logo.strength.height', 44);
            $logoWidth = (int) old('logo.strength.width', $savedLogoWidth);
            $logoMaxHeight = (int) old('logo.strength.height', $savedLogoMaxHeight);
            // The Strength header is black, so it shows the light logo when the gym has one.
            $headerLogoUrl = $gym->public_light_logo_url ?: $gym->public_logo_url;
        @endphp
        <section data-classic-logo-size class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
            <p class="text-xs font-semibold uppercase tracking-[0.24em] text-indigo-600 dark:text-indigo-300">Logo</p>
            <h2 class="mt-2 text-xl font-semibold text-gray-900 dark:text-white">Header logo size</h2>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Set how big your logo is in the header at the top of your website. Only the Strength & Conditioning template shows your logo in the header.</p>

            <div class="mt-6 grid gap-6 lg:grid-cols-2">
                <div class="grid content-start gap-5 sm:grid-cols-2">
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200" for="logo_strength_width">Width</label>
                        <input id="logo_strength_width" name="logo[strength][width]" type="number" min="24" max="180" step="1" value="{{ $logoWidth }}" aria-describedby="logo_strength_width_hint" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:focus:border-indigo-400 dark:focus:ring-indigo-900">
                        <p id="logo_strength_width_hint" class="mt-2 text-sm text-gray-500 dark:text-gray-400">24 to 180 pixels.</p>
                        @error('logo.strength.width')
                            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200" for="logo_strength_height">Maximum height</label>
                        <input id="logo_strength_height" name="logo[strength][height]" type="number" min="24" max="150" step="1" value="{{ $logoMaxHeight }}" aria-describedby="logo_strength_height_hint" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:focus:border-indigo-400 dark:focus:ring-indigo-900">
                        <p id="logo_strength_height_hint" class="mt-2 text-sm text-gray-500 dark:text-gray-400">24 to 150 pixels. A shorter logo keeps its own height.</p>
                        @error('logo.strength.height')
                            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <p data-classic-logo-saved-size class="text-sm text-gray-700 sm:col-span-2 dark:text-gray-200">Saved size: {{ $savedLogoWidth }}px wide, up to {{ $savedLogoMaxHeight }}px tall.</p>
                </div>

                <div>
                    <div class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-200">Preview</div>
                    @if ($headerLogoUrl)
                        <div data-classic-logo-preview class="flex min-h-[88px] items-center gap-3 overflow-hidden rounded-2xl bg-black px-5 py-2">
                            <span data-classic-logo-frame class="inline-flex shrink-0 items-center justify-center overflow-hidden rounded-xl bg-white/[0.035]" style="width: {{ min(max($logoWidth, 24), 180) }}px;">
                                <img data-classic-logo-image src="{{ $headerLogoUrl }}" alt="{{ $gym->name }} logo" class="block h-auto w-full object-contain" style="max-height: {{ min(max($logoMaxHeight, 24), 150) }}px;">
                            </span>
                            <span data-classic-logo-name class="min-w-0 truncate text-base font-extrabold uppercase text-white" @if ($logoWidth > 96) hidden @endif>{{ $gym->name }}</span>
                        </div>
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">If the logo is wider than 96 pixels, the header leaves out your gym name.</p>
                    @else
                        <p class="rounded-2xl border border-dashed border-gray-300 px-4 py-6 text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
                            You haven't uploaded a logo yet. Add one in <a href="{{ route('settings.gym') }}" class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-300 dark:hover:text-indigo-200">General settings</a>.
                        </p>
                    @endif
                </div>
            </div>
        </section>

        <div class="grid gap-6 xl:grid-cols-[1.2fr_0.8fr]">
            <section class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-indigo-600 dark:text-indigo-300">Content</p>
                <h2 class="mt-2 text-xl font-semibold text-gray-900 dark:text-white">Light marketing overrides</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Leave fields blank to keep using the gym-derived defaults.</p>

                <div class="mt-6 grid gap-5">
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200" for="hero_heading">Hero heading</label>
                        <input id="hero_heading" name="overrides[hero][heading]" type="text" value="{{ old('overrides.hero.heading', $websiteSettings['overrides']['hero']['heading']) }}" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:focus:border-indigo-400 dark:focus:ring-indigo-900">
                        @error('overrides.hero.heading')
                            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200" for="hero_subheading">Hero subheading</label>
                        <textarea id="hero_subheading" name="overrides[hero][subheading]" rows="4" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:focus:border-indigo-400 dark:focus:ring-indigo-900">{{ old('overrides.hero.subheading', $websiteSettings['overrides']['hero']['subheading']) }}</textarea>
                        @error('overrides.hero.subheading')
                            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-200" for="hero_cta_label">Hero CTA label</label>
                        <input id="hero_cta_label" name="overrides[hero][cta_label]" type="text" value="{{ old('overrides.hero.cta_label', $websiteSettings['overrides']['hero']['cta_label']) }}" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:focus:border-indigo-400 dark:focus:ring-indigo-900">
                        @error('overrides.hero.cta_label')
                            <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </section>

            <div class="space-y-6">
                <section class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-indigo-600 dark:text-indigo-300">Pages</p>
                    <h2 class="mt-2 text-xl font-semibold text-gray-900 dark:text-white">Toggle the public pages</h2>
                    <div class="mt-5 space-y-4">
                        @foreach (['home' => 'Home', 'facilities' => 'Facilities', 'classes' => 'Classes', 'memberships' => 'Memberships', 'contact' => 'Contact'] as $pageKey => $pageLabel)
                            @php
                                $enabled = (bool) old("pages.{$pageKey}.enabled", $websiteSettings['pages'][$pageKey]['enabled']);
                            @endphp
                            <label class="flex items-center justify-between rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800">
                                <div>
                                    <div class="font-medium text-gray-900 dark:text-white">{{ $pageLabel }}</div>
                                    <div class="text-sm text-gray-500 dark:text-gray-400">Show this page in the public tenant website.</div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <input type="hidden" name="pages[{{ $pageKey }}][enabled]" value="0">
                                    <input type="checkbox" name="pages[{{ $pageKey }}][enabled]" value="1" class="h-5 w-5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" {{ $enabled ? 'checked' : '' }}>
                                </div>
                            </label>
                        @endforeach
                    </div>
                </section>

                <section class="rounded-3xl bg-white p-6 shadow-sm ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800">
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-indigo-600 dark:text-indigo-300">Publish</p>
                    <h2 class="mt-2 text-xl font-semibold text-gray-900 dark:text-white">Control visibility</h2>
                    <div class="mt-5 space-y-3">
                        @foreach (['draft' => 'Draft', 'published' => 'Published'] as $statusKey => $statusLabel)
                            <label class="flex items-start gap-3 rounded-2xl border border-gray-200 px-4 py-3 dark:border-gray-800">
                                <input type="radio" name="status" value="{{ $statusKey }}" class="mt-1 h-4 w-4 border-gray-300 text-indigo-600 focus:ring-indigo-500" {{ old('status', $websiteSettings['status']) === $statusKey ? 'checked' : '' }}>
                                <span>
                                    <span class="block font-medium text-gray-900 dark:text-white">{{ $statusLabel }}</span>
                                    <span class="block text-sm text-gray-500 dark:text-gray-400">
                                        {{ $statusKey === 'draft' ? 'Keep serving the holding page on the tenant root.' : 'Serve the selected public website on the tenant host root.' }}
                                    </span>
                                </span>
                            </label>
                        @endforeach
                        @error('status')
                            <p class="text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>
                </section>
            </div>
        </div>

        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('settings.index') }}" class="rounded-full border border-gray-300 px-5 py-3 text-sm font-semibold text-gray-700 transition hover:border-gray-400 hover:text-gray-900 dark:border-gray-700 dark:text-gray-200 dark:hover:border-gray-500 dark:hover:text-white">Back to settings</a>
            <button type="submit" class="rounded-full bg-indigo-600 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500">Save website settings</button>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script @cspNonce>
    (() => {
        const root = document.querySelector('[data-classic-logo-size]');
        const widthInput = root?.querySelector('#logo_strength_width');
        const heightInput = root?.querySelector('#logo_strength_height');
        const frame = root?.querySelector('[data-classic-logo-frame]');
        const image = root?.querySelector('[data-classic-logo-image]');
        const name = root?.querySelector('[data-classic-logo-name]');

        if (!widthInput || !heightInput || !frame || !image) {
            return;
        }

        // The header's own limits, and 44 for an empty box as on save.
        const size = (input, max) => {
            const value = Number.parseInt(input.value, 10);

            return Math.min(Math.max(Number.isNaN(value) ? 44 : value, 24), max);
        };

        const render = () => {
            const width = size(widthInput, 180);

            frame.style.width = `${width}px`;
            image.style.maxHeight = `${size(heightInput, 150)}px`;

            if (name) {
                name.hidden = width > 96;
            }
        };

        widthInput.addEventListener('input', render);
        heightInput.addEventListener('input', render);
    })();
</script>
@endpush
