@extends('layouts.app')

@section('title', 'Website Settings')

@section('content')
@php
    $selectedTemplateKey = old('template_key', $websiteSettings['template_key']);
    $selectedTemplate = collect($templates)->firstWhere('key', $selectedTemplateKey) ?? $templates[0];
    $pageEditors = [
        'home' => ['label' => 'Home', 'cta' => true],
        'facilities' => ['label' => 'Facilities', 'cta' => false],
        'classes' => ['label' => 'Classes', 'cta' => false],
        'memberships' => ['label' => 'Memberships', 'cta' => false],
        'contact' => ['label' => 'Contact', 'cta' => false],
    ];
    $customSectionsByPage = collect($pageEditors)->mapWithKeys(function (array $page, string $pageKey) use ($websiteSettings) {
        $customSection = data_get($websiteSettings, "custom_sections.{$pageKey}", ['enabled' => false, 'html' => '']);

        return [$pageKey => [
            'enabled' => (bool) old("custom_sections.{$pageKey}.enabled", data_get($customSection, 'enabled', false)),
            'html' => (string) old("custom_sections.{$pageKey}.html", data_get($customSection, 'html', '')),
            'preview_html' => trim((string) data_get($customSection, 'html', '')),
        ]];
    })->all();
    $pageOverridesByPage = collect($pageEditors)->mapWithKeys(function (array $page, string $pageKey) use ($websiteSettings, $pageEditorSources) {
        $pageOverride = data_get($websiteSettings, "page_overrides.{$pageKey}", ['enabled' => false, 'html' => '']);
        $sourceHtml = (string) ($pageEditorSources[$pageKey] ?? data_get($pageOverride, 'html', ''));

        return [$pageKey => [
            'enabled' => (bool) old("page_overrides.{$pageKey}.enabled", data_get($pageOverride, 'enabled', false)),
            'restore' => (bool) old("page_overrides.{$pageKey}.restore", false),
            'html' => (string) old("page_overrides.{$pageKey}.html", $sourceHtml),
            'stored_html' => trim((string) data_get($pageOverride, 'html', '')),
        ]];
    })->all();
    $slotsByPage = collect($mediaStudio['slots'])->groupBy('page')->all();
    $mediaStudioConfig = [
        'selectedTemplateKey' => $selectedTemplateKey,
        'templates' => $mediaStudio['templates'],
        'editorPages' => collect($pageEditors)->map(fn (array $page, string $pageKey) => [
            'key' => $pageKey,
            'label' => $page['label'],
        ])->values()->all(),
        'previewUrls' => collect($pageEditors)->mapWithKeys(fn (array $page, string $pageKey) => [
            // frame=1 serves the script-free copy the sandboxed iframe can load.
            $pageKey => route('settings.website.preview', ['page' => $pageKey, 'frame' => 1]),
        ])->all(),
        'defaultSourceUrls' => collect($pageEditors)->mapWithKeys(fn (array $page, string $pageKey) => [
            $pageKey => route('settings.website.default-source', ['page' => $pageKey]),
        ])->all(),
        'slots' => $mediaStudio['slots'],
        'defaults' => $mediaStudio['defaults'],
        'assignments' => $mediaStudio['assignments'],
        'library' => $mediaStudio['library'],
        'staged' => $mediaStudio['staged'],
        'endpoints' => $mediaStudio['endpoints'],
    ];
@endphp
<script type="application/json" id="website-media-studio-config" @cspNonce>@json($mediaStudioConfig)</script>
<div
    class="space-y-6"
    x-data="websiteMediaStudio"
    data-website-media-studio-root="1"
    data-media-endpoint-catalog="{{ route('settings.website.media.catalog') }}"
    data-media-endpoint-library="{{ route('settings.website.media.library') }}"
    data-media-endpoint-stage="{{ route('settings.website.media.stage') }}"
>
    <div class="flex flex-col gap-3 xl:flex-row xl:items-end xl:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Website Settings</h1>
            <p class="text-sm text-gray-500 dark:text-gray-400">Choose the public template, control the publish state, and manage brand colors, copy, and the reusable image library for every public page.</p>
        </div>
        <div class="rounded-[1.75rem] border border-slate-200 bg-white px-5 py-4 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500 dark:text-slate-400">Active gym</div>
            <div class="mt-2 font-semibold text-slate-950 dark:text-white">{{ $gym->name }}</div>
        </div>
    </div>

    <form method="POST" action="{{ route('settings.website.update') }}" enctype="multipart/form-data" class="space-y-6 pb-28 sm:pb-0">
        @csrf
        @method('PUT')

        <div class="hidden">
            <template x-for="assignment in hiddenAssignments()" :key="assignment.slotId">
                <div>
                    <input type="hidden" :name="'media[assignments][' + assignment.slotId + '][source]'" :value="assignment.source">
                    <template x-if="assignment.assetId !== ''">
                        <input type="hidden" :name="'media[assignments][' + assignment.slotId + '][asset_id]'" :value="assignment.assetId">
                    </template>
                    <template x-if="assignment.token !== ''">
                        <input type="hidden" :name="'media[assignments][' + assignment.slotId + '][token]'" :value="assignment.token">
                    </template>
                </div>
            </template>

            <template x-for="slotId in hiddenClearLegacySlots()" :key="'clear-' + slotId">
                <input type="hidden" name="media[clear_legacy_slots][]" :value="slotId">
            </template>

            <template x-for="token in hiddenPromoteTokens()" :key="'promote-' + token">
                <input type="hidden" name="media[promote_tokens][]" :value="token">
            </template>
        </div>

        <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="mb-6">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Template</p>
                <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Choose the website direction</h2>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Each template now carries its own homepage, facilities, classes, memberships, and contact composition.</p>
            </div>

            <div
                data-mobile-template-picker="1"
                class="-mx-6 grid auto-cols-[minmax(17rem,86vw)] grid-flow-col gap-4 overflow-x-auto overscroll-x-contain px-6 pb-2 snap-x snap-mandatory sm:mx-0 sm:grid-flow-row sm:auto-cols-auto sm:grid-cols-2 sm:overflow-visible sm:px-0 sm:pb-0 xl:grid-cols-3"
            >
                @foreach ($templates as $template)
                    @php
                        $selected = old('template_key', $websiteSettings['template_key']) === $template['key'];
                    @endphp
                    <label
                        data-template-option="{{ $template['key'] }}"
                        :aria-checked="selectedTemplateKey === '{{ $template['key'] }}'"
                        class="group block cursor-pointer snap-start scroll-ml-6 rounded-[1.5rem] border p-3 transition sm:rounded-[1.75rem] sm:p-4"
                        :class="selectedTemplateKey === '{{ $template['key'] }}'
                            ? 'border-slate-900 bg-slate-900 text-white shadow-sm dark:border-white dark:bg-white dark:text-slate-950'
                            : 'border-slate-200 bg-white hover:border-slate-300 hover:shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:hover:border-slate-700'"
                    >
                        <input class="sr-only" type="radio" name="template_key" value="{{ $template['key'] }}" x-model="selectedTemplateKey" {{ $selected ? 'checked' : '' }}>
                        <div class="space-y-3 sm:space-y-4">
                            <div class="relative h-32 overflow-hidden rounded-[1.25rem] border border-white/10 sm:h-40" style="background-color: {{ $template['palette']['surface'] }};">
                                <img src="{{ $template['preview_image_path'] }}" alt="{{ $template['name'] }} template preview" class="h-full w-full object-cover transition duration-500 group-hover:scale-[1.03]">
                                <div class="absolute inset-0 bg-gradient-to-t from-black/75 via-black/20 to-transparent"></div>
                                <div class="absolute inset-x-0 bottom-0 flex items-end justify-between gap-3 p-3 sm:gap-4 sm:p-4">
                                    <div>
                                        <div class="text-xs font-semibold uppercase tracking-[0.24em] text-white/70">{{ $template['eyebrow'] }}</div>
                                        <div class="mt-1 text-base font-semibold text-white sm:mt-2 sm:text-lg">{{ $template['name'] }}</div>
                                    </div>
                                    <div class="hidden rounded-full px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-white shadow-sm sm:block" style="background: linear-gradient(135deg, {{ $template['palette']['primary'] }}, {{ $template['palette']['secondary'] }});">
                                        {{ $template['key'] }}
                                    </div>
                                </div>
                            </div>

                            <div>
                                <div class="flex items-center justify-between gap-3">
                                    <h3
                                        class="text-base font-semibold sm:text-lg"
                                        :class="selectedTemplateKey === '{{ $template['key'] }}' ? 'text-white dark:text-slate-950' : 'text-slate-950 dark:text-white'"
                                    >{{ $template['name'] }}</h3>
                                    <span
                                        x-cloak
                                        x-show="selectedTemplateKey === '{{ $template['key'] }}'"
                                        class="rounded-full bg-white/15 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-white dark:bg-slate-900/10 dark:text-slate-950"
                                    >Selected</span>
                                </div>
                                <p
                                    class="mt-2 text-sm"
                                    :class="selectedTemplateKey === '{{ $template['key'] }}' ? 'text-white/75 dark:text-slate-700' : 'text-slate-600 dark:text-slate-300'"
                                >{{ $template['headline'] }}</p>
                                <div class="mt-3 hidden flex-wrap gap-2 sm:flex">
                                    @foreach ($template['gallery_tags'] as $tag)
                                        <span
                                            class="rounded-full border border-slate-200 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em]"
                                            :class="selectedTemplateKey === '{{ $template['key'] }}' ? 'border-white/20 text-white/70 dark:border-slate-900/15 dark:text-slate-700' : 'text-slate-500 dark:border-slate-700 dark:text-slate-400'"
                                        >{{ $tag }}</span>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </label>
                @endforeach
            </div>

            @error('template_key')
                <p class="mt-3 text-sm text-red-600">{{ $message }}</p>
            @enderror
        </section>

        <div class="grid gap-6 xl:grid-cols-[0.9fr_1.1fr]">
            <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Brand</p>
                <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Brand colors</h2>
                <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Override the template palette with your own primary, secondary, and accent glow values.</p>

                <div class="mt-6 grid gap-5 sm:grid-cols-3">
                    @foreach (['primary' => 'Primary', 'secondary' => 'Secondary', 'accent' => 'Accent'] as $key => $label)
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="brand_{{ $key }}">{{ $label }}</label>
                            <div class="flex items-center gap-3 rounded-[1.25rem] border border-slate-200 bg-slate-50 px-3 py-3 dark:border-slate-800 dark:bg-slate-950">
                                <span class="h-8 w-8 rounded-full border border-white/70 shadow-sm" style="background-color: {{ old("brand.{$key}", $websiteSettings['brand'][$key]) ?: data_get($selectedTemplate, "palette.{$key}", '#111111') }};"></span>
                                <input id="brand_{{ $key }}" name="brand[{{ $key }}]" type="text" value="{{ old("brand.{$key}", $websiteSettings['brand'][$key]) }}" placeholder="{{ data_get($selectedTemplate, "palette.{$key}", '#111111') }}" class="w-full border-0 bg-transparent px-0 py-0 text-sm text-slate-900 focus:ring-0 dark:text-white">
                            </div>
                            @error("brand.{$key}")
                                <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </div>

                <div class="mt-6 rounded-[1.5rem] border border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-950">
                    <div>
                        <h3 class="text-sm font-semibold text-slate-950 dark:text-white">Strength header logo size</h3>
                        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Sets the size of your uploaded logo in the Strength & Conditioning header. A logo shorter than the maximum height keeps its own height.</p>
                    </div>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="logo_strength_width">Width</label>
                            <input id="logo_strength_width" name="logo[strength][width]" type="number" min="24" max="180" step="1" value="{{ old('logo.strength.width', data_get($websiteSettings, 'logo.strength.width', 44)) }}" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                            @error('logo.strength.width')
                                <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                        <div>
                            <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="logo_strength_height">Maximum height</label>
                            <input id="logo_strength_height" name="logo[strength][height]" type="number" min="24" max="150" step="1" value="{{ old('logo.strength.height', data_get($websiteSettings, 'logo.strength.height', 44)) }}" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                            @error('logo.strength.height')
                                <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Publish</p>
                <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Control visibility</h2>
                <div class="mt-5 grid gap-4 md:grid-cols-2">
                    @foreach (['draft' => 'Draft', 'published' => 'Published'] as $statusKey => $statusLabel)
                        <label class="flex h-full items-start gap-3 rounded-[1.5rem] border border-slate-200 px-4 py-4 dark:border-slate-800">
                            <input type="radio" name="status" value="{{ $statusKey }}" class="mt-1 h-4 w-4 border-slate-300 text-slate-900 focus:ring-slate-400" {{ old('status', $websiteSettings['status']) === $statusKey ? 'checked' : '' }}>
                            <span>
                                <span class="block font-medium text-slate-950 dark:text-white">{{ $statusLabel }}</span>
                                <span class="mt-1 block text-sm text-slate-500 dark:text-slate-400">{{ $statusKey === 'draft' ? 'Serve the shared holding page.' : 'Serve the selected public website.' }}</span>
                            </span>
                        </label>
                    @endforeach
                </div>
                @error('status')
                    <p class="mt-3 text-sm text-red-600">{{ $message }}</p>
                @enderror
            </section>
        </div>

        <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Content</p>
            <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Per-page hero copy</h2>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Owners can change headings and supporting text on every public page, then edit the complete page source in the website editor below.</p>

            <div class="mt-6 grid gap-5 xl:grid-cols-2">
                @foreach ($pageEditors as $pageKey => $page)
                    <div class="rounded-[1.75rem] border border-slate-200 bg-slate-50 p-5 dark:border-slate-800 dark:bg-slate-950">
                        <div class="mb-4">
                            <h3 class="text-lg font-semibold text-slate-950 dark:text-white">{{ $page['label'] }}</h3>
                            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Hero content for the {{ strtolower($page['label']) }} page.</p>
                        </div>

                        <div class="grid gap-4">
                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="{{ $pageKey }}_heading">Heading</label>
                                <input id="{{ $pageKey }}_heading" name="content[{{ $pageKey }}][hero][heading]" type="text" value="{{ old("content.{$pageKey}.hero.heading", $websiteSettings['content'][$pageKey]['hero']['heading']) }}" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                                @error("content.{$pageKey}.hero.heading")
                                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            <div>
                                <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="{{ $pageKey }}_subheading">Subheading</label>
                                <textarea id="{{ $pageKey }}_subheading" name="content[{{ $pageKey }}][hero][subheading]" rows="4" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">{{ old("content.{$pageKey}.hero.subheading", $websiteSettings['content'][$pageKey]['hero']['subheading']) }}</textarea>
                                @error("content.{$pageKey}.hero.subheading")
                                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>

                            @if ($page['cta'])
                                <div>
                                    <label class="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-200" for="{{ $pageKey }}_cta">CTA label</label>
                                    <input id="{{ $pageKey }}_cta" name="content[{{ $pageKey }}][hero][cta_label]" type="text" value="{{ old("content.{$pageKey}.hero.cta_label", $websiteSettings['content'][$pageKey]['hero']['cta_label']) }}" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                                    @error("content.{$pageKey}.hero.cta_label")
                                        <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <section
            data-safe-html-editor="1"
            data-website-visual-editor="1"
            class="overflow-hidden rounded-[2rem] border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
        >
            <div
                data-website-editor-toolbar="1"
                class="flex flex-col gap-4 border-b border-slate-200 px-4 py-4 dark:border-slate-800 sm:px-6 lg:flex-row lg:items-center lg:justify-between"
            >
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Editor</p>
                    <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Website editor</h2>
                </div>

                <div class="flex flex-col gap-3 md:flex-row md:flex-wrap md:items-center md:justify-end">
                    <div class="inline-grid grid-cols-4 rounded-full border border-slate-200 bg-slate-50 p-1 dark:border-slate-800 dark:bg-slate-950">
                        @foreach (['design' => 'Design', 'rich' => 'Rich', 'split' => 'Split', 'code' => 'Code'] as $modeKey => $modeLabel)
                            <button
                                type="button"
                                data-website-editor-mode="{{ $modeKey }}"
                                class="rounded-full px-3 py-2 text-sm font-semibold transition"
                                :class="websiteEditorMode === '{{ $modeKey }}' ? 'bg-slate-900 text-white shadow-sm dark:bg-white dark:text-slate-950' : 'text-slate-600 hover:text-slate-950 dark:text-slate-300 dark:hover:text-white'"
                                x-on:click="setWebsiteEditorMode('{{ $modeKey }}')"
                            >{{ $modeLabel }}</button>
                        @endforeach
                    </div>

                    <div class="inline-grid grid-cols-2 rounded-full border border-slate-200 bg-slate-50 p-1 dark:border-slate-800 dark:bg-slate-950">
                        @foreach (['desktop' => 'Desktop', 'mobile' => 'Mobile'] as $deviceKey => $deviceLabel)
                            <button
                                type="button"
                                data-website-editor-device="{{ $deviceKey }}"
                                class="rounded-full px-3 py-2 text-sm font-semibold transition"
                                :class="websiteEditorDevice === '{{ $deviceKey }}' ? 'bg-slate-900 text-white shadow-sm dark:bg-white dark:text-slate-950' : 'text-slate-600 hover:text-slate-950 dark:text-slate-300 dark:hover:text-white'"
                                x-on:click="setWebsiteEditorDevice('{{ $deviceKey }}')"
                            >{{ $deviceLabel }}</button>
                        @endforeach
                    </div>

                    <button
                        type="button"
                        class="rounded-full border border-indigo-200 bg-indigo-50 px-5 py-3 text-sm font-semibold text-indigo-700 shadow-sm transition hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-300 dark:hover:bg-indigo-900/50"
                        x-on:click="openFullPageEditor(websiteEditorPage)"
                    >Full editor</button>

                    <button type="submit" class="rounded-full bg-slate-900 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200">Save website</button>
                </div>
            </div>

            <div class="grid min-h-[46rem] lg:grid-cols-[13rem_minmax(0,1fr)] xl:grid-cols-[13rem_minmax(0,1fr)_18rem]">
                <aside class="border-b border-slate-200 bg-slate-50 p-4 dark:border-slate-800 dark:bg-slate-950 lg:border-b-0 lg:border-r">
                    <div class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500 dark:text-slate-400">Pages</div>
                    <div class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-1">
                        @foreach ($pageEditors as $pageKey => $page)
                            <button
                                type="button"
                                class="flex items-center justify-between gap-3 rounded-[1rem] border px-4 py-3 text-left text-sm font-semibold transition"
                                :class="websiteEditorPage === '{{ $pageKey }}' ? 'border-slate-900 bg-white text-slate-950 shadow-sm dark:border-white dark:bg-slate-900 dark:text-white' : 'border-slate-200 bg-transparent text-slate-600 hover:border-slate-300 hover:text-slate-950 dark:border-slate-800 dark:text-slate-300 dark:hover:border-slate-700 dark:hover:text-white'"
                                x-on:click="setWebsiteEditorPage('{{ $pageKey }}')"
                            >
                                <span>{{ $page['label'] }}</span>
                                <span class="text-[11px] uppercase tracking-[0.16em]" x-show="websiteEditorPage === '{{ $pageKey }}'" x-cloak>Editing</span>
                            </button>
                        @endforeach
                    </div>

                    <div class="mt-6 border-t border-slate-200 pt-5 dark:border-slate-800">
                        <div class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500 dark:text-slate-400">Insert</div>
                        <div class="mt-3 grid grid-cols-2 gap-2 lg:grid-cols-1">
                            @foreach (['heading' => 'Heading', 'callout' => 'Callout', 'list' => 'List', 'image' => 'Image', 'link' => 'Link'] as $snippetKey => $snippetLabel)
                                <button
                                    type="button"
                                    class="rounded-full border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 transition hover:border-slate-300 hover:text-slate-950 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-200 dark:hover:border-slate-700 dark:hover:text-white"
                                    x-on:click="insertEditorSnippet('{{ $snippetKey }}')"
                                >{{ $snippetLabel }}</button>
                            @endforeach
                        </div>
                    </div>
                </aside>

                <main data-website-editor-canvas="1" class="min-w-0 bg-slate-100 p-3 dark:bg-slate-950/70 sm:p-4 lg:p-5">
                    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <div class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500 dark:text-slate-400" x-text="websiteEditorMode === 'code' ? 'Source' : websiteEditorMode === 'rich' ? 'Visual editor' : 'Canvas'">Canvas</div>
                            <h3 class="mt-1 text-lg font-semibold text-slate-950 dark:text-white" x-text="websiteEditorPageLabel() + ' page'">Home page</h3>
                        </div>
                        <div class="inline-flex w-fit items-center gap-2 rounded-full border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                            <span class="h-2 w-2 rounded-full bg-emerald-500"></span>
                            <span x-text="websiteEditorDevice">desktop</span>
                        </div>
                    </div>

                    <div
                        x-show="websiteEditorMode === 'design' || websiteEditorMode === 'split'"
                        class="overflow-x-auto rounded-[1.5rem] border border-slate-200 bg-slate-200 p-3 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <div
                            class="mx-auto overflow-hidden rounded-[1.25rem] border border-slate-300 bg-slate-950 shadow-xl transition-all duration-200 dark:border-slate-700"
                            :class="websiteEditorDevice === 'mobile' ? 'max-w-[390px]' : 'max-w-none'"
                            x-effect="syncWebsiteEditorPreview($el)"
                        >
                            <iframe
                                data-website-editor-frame="1"
                                data-website-editor-live-preview="1"
                                title="Website page preview"
                                sandbox=""
                                src="{{ $mediaStudioConfig['previewUrls']['home'] ?? 'about:blank' }}"
                                class="h-[34rem] w-full bg-slate-950"
                            ></iframe>
                        </div>
                    </div>

                    {{-- Rich text editor (visible in 'rich' mode) --}}
                    <div
                        x-show="websiteEditorMode === 'rich'"
                        x-cloak
                        class="mt-4 overflow-hidden rounded-[1.5rem] border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900"
                    >
                        {{-- Toolbar --}}
                        <div class="flex flex-wrap items-center gap-0.5 border-b border-slate-200 bg-slate-50 px-2.5 py-2 dark:border-slate-800 dark:bg-slate-950">

                            {{-- Undo / Redo --}}
                            <button type="button" title="Undo" class="rich-editor-btn" x-on:mousedown.prevent="richExec('undo')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>
                                </svg>
                            </button>
                            <button type="button" title="Redo" class="rich-editor-btn" x-on:mousedown.prevent="richExec('redo')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m15 14 5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>
                                </svg>
                            </button>

                            <span class="rich-editor-sep"></span>

                            {{-- Block format --}}
                            <select
                                data-rich-format-select
                                class="h-8 rounded-[0.6rem] border border-slate-300 bg-white px-2 py-0 text-xs font-medium text-slate-700 shadow-sm focus:outline-none dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                x-on:change="richFormatBlockFrom($el)"
                            >
                                <option value="p">Paragraph</option>
                                <option value="h2">Heading 2</option>
                                <option value="h3">Heading 3</option>
                                <option value="h4">Heading 4</option>
                                <option value="blockquote">Blockquote</option>
                            </select>

                            <span class="rich-editor-sep"></span>

                            {{-- Bold --}}
                            <button type="button" title="Bold" data-rich-cmd="bold" class="rich-editor-btn" x-on:mousedown.prevent="richExec('bold')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M14 12a4 4 0 0 0 0-8H6v8"/><path d="M15 20a4 4 0 0 0 0-8H6v8z"/>
                                </svg>
                            </button>

                            {{-- Italic --}}
                            <button type="button" title="Italic" data-rich-cmd="italic" class="rich-editor-btn" x-on:mousedown.prevent="richExec('italic')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="19" x2="10" y1="4" y2="4"/><line x1="14" x2="5" y1="20" y2="20"/><line x1="15" x2="9" y1="4" y2="20"/>
                                </svg>
                            </button>

                            <span class="rich-editor-sep"></span>

                            {{-- Bullet list --}}
                            <button type="button" title="Bullet list" class="rich-editor-btn" x-on:mousedown.prevent="richExec('insertUnorderedList')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="9" x2="21" y1="6" y2="6"/><line x1="9" x2="21" y1="12" y2="12"/><line x1="9" x2="21" y1="18" y2="18"/>
                                    <circle cx="4" cy="6" r="1" fill="currentColor"/><circle cx="4" cy="12" r="1" fill="currentColor"/><circle cx="4" cy="18" r="1" fill="currentColor"/>
                                </svg>
                            </button>

                            {{-- Ordered list --}}
                            <button type="button" title="Numbered list" class="rich-editor-btn" x-on:mousedown.prevent="richExec('insertOrderedList')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="10" x2="21" y1="6" y2="6"/><line x1="10" x2="21" y1="12" y2="12"/><line x1="10" x2="21" y1="18" y2="18"/>
                                    <path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>
                                </svg>
                            </button>

                            {{-- Indent / outdent --}}
                            <button type="button" title="Indent" class="rich-editor-btn" x-on:mousedown.prevent="richExec('indent')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="3 8 7 12 3 16"/><line x1="21" x2="11" y1="12" y2="12"/><line x1="21" x2="11" y1="6" y2="6"/><line x1="21" x2="11" y1="18" y2="18"/>
                                </svg>
                            </button>
                            <button type="button" title="Outdent" class="rich-editor-btn" x-on:mousedown.prevent="richExec('outdent')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="11 8 7 12 11 16"/><line x1="21" x2="11" y1="12" y2="12"/><line x1="21" x2="3" y1="6" y2="6"/><line x1="21" x2="3" y1="18" y2="18"/>
                                </svg>
                            </button>

                            <span class="rich-editor-sep"></span>

                            {{-- Insert link --}}
                            <button type="button" title="Insert link" class="rich-editor-btn" x-on:mousedown.prevent="richInsertLink()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 1 1 0 10h-2"/><line x1="11" x2="13" y1="12" y2="12"/>
                                </svg>
                            </button>

                            {{-- Remove link --}}
                            <button type="button" title="Remove link" class="rich-editor-btn" x-on:mousedown.prevent="richExec('unlink')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m18.84 12.25 1.72-1.71h-.02a5.004 5.004 0 0 0-.12-7.07 5.006 5.006 0 0 0-6.95 0l-1.72 1.71"/>
                                    <path d="m5.17 11.75-1.71 1.71a5.004 5.004 0 0 0 .12 7.07 5.006 5.006 0 0 0 6.95 0l1.71-1.71"/>
                                    <line x1="8" x2="8" y1="2" y2="5"/><line x1="2" x2="5" y1="8" y2="8"/>
                                    <line x1="16" x2="16" y1="19" y2="22"/><line x1="19" x2="22" y1="16" y2="16"/>
                                </svg>
                            </button>

                            <span class="rich-editor-sep"></span>

                            {{-- Insert image --}}
                            <button type="button" title="Insert image" class="rich-editor-btn" x-on:mousedown.prevent="richInsertImage()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>
                                </svg>
                            </button>

                            {{-- Horizontal rule --}}
                            <button type="button" title="Horizontal divider" class="rich-editor-btn" x-on:mousedown.prevent="richInsertHR()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="3" x2="21" y1="12" y2="12"/>
                                    <line x1="3" x2="7" y1="6" y2="6"/>
                                    <line x1="3" x2="7" y1="18" y2="18"/>
                                    <line x1="17" x2="21" y1="6" y2="6"/>
                                    <line x1="17" x2="21" y1="18" y2="18"/>
                                </svg>
                            </button>

                            {{-- Clear formatting --}}
                            <button type="button" title="Clear formatting" class="rich-editor-btn" x-on:mousedown.prevent="richExec('removeFormat')">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M4 7V4h16v3"/><path d="M5 20h6"/><path d="M13 4 8 20"/><line x1="22" x2="16" y1="15" y2="21"/><line x1="16" x2="22" y1="15" y2="21"/>
                                </svg>
                            </button>

                            {{-- Spacer + view source --}}
                            <div class="ml-auto"></div>

                            <span class="rich-editor-sep"></span>

                            <button
                                type="button"
                                title="View HTML source"
                                class="rich-editor-btn gap-1 px-2 text-[11px] font-semibold uppercase tracking-[0.12em]"
                                style="width: auto;"
                                x-on:mousedown.prevent="setWebsiteEditorMode('code')"
                            >
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/>
                                </svg>
                                HTML
                            </button>
                        </div>

                        {{-- Editor iframes (one per page — designMode editing) --}}
                        @foreach ($pageEditors as $pageKey => $page)
                            {{-- Alpine's CSP build binds nothing on an iframe, so x-show sits on a wrapper. --}}
                            <div x-show="websiteEditorPage === '{{ $pageKey }}'" x-cloak>
                                <iframe
                                    id="rich_iframe_{{ $pageKey }}"
                                    title="{{ $page['label'] }} page rich editor"
                                    sandbox="allow-same-origin"
                                    class="block w-full border-0"
                                    style="min-height: 32rem; height: 32rem;"
                                ></iframe>
                            </div>
                        @endforeach
                    </div>

                    {{-- Code editor (textarea, visible in 'split' and 'code' modes) --}}
                    <div
                        x-show="websiteEditorMode === 'code' || websiteEditorMode === 'split'"
                        class="mt-4 rounded-[1.5rem] border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900"
                    >
                        <div class="mb-3 flex items-center justify-between gap-3">
                            <label class="text-sm font-semibold text-slate-700 dark:text-slate-200" :for="websiteEditorTextareaId()">Full page HTML</label>
                            <span class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-400 dark:text-slate-500" x-text="websiteEditorPageLabel()"></span>
                        </div>

                        @foreach ($pageEditors as $pageKey => $page)
                            @php
                                $pageOverride = $pageOverridesByPage[$pageKey];
                            @endphp
                            <div x-show="websiteEditorPage === '{{ $pageKey }}'" x-cloak>
                                <textarea
                                    id="page_override_{{ $pageKey }}"
                                    name="page_overrides[{{ $pageKey }}][html]"
                                    data-full-page-source="{{ $pageKey }}"
                                    rows="16"
                                    x-on:input="markWebsitePageEdited('{{ $pageKey }}')"
                                    class="min-h-[24rem] w-full resize-y rounded-[1rem] border border-slate-300 bg-slate-950 px-4 py-3 font-mono text-sm leading-6 text-slate-100 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-black dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800"
                                >{{ $pageOverride['html'] }}</textarea>
                                @error("page_overrides.{$pageKey}.html")
                                    <p class="mt-2 text-sm text-red-600">{{ $message }}</p>
                                @enderror
                            </div>
                        @endforeach
                    </div>
                </main>

                <aside data-website-editor-inspector="1" class="border-t border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900 xl:border-l xl:border-t-0">
                    <div class="text-xs font-semibold uppercase tracking-[0.22em] text-slate-500 dark:text-slate-400">Inspector</div>
                    <h3 class="mt-2 text-lg font-semibold text-slate-950 dark:text-white" x-text="websiteEditorPageLabel()">Home</h3>

                    @foreach ($pageEditors as $pageKey => $page)
                        @php
                            $pageOverride = $pageOverridesByPage[$pageKey];
                            $legacySection = $customSectionsByPage[$pageKey];
                        @endphp
                        <div x-show="websiteEditorPage === '{{ $pageKey }}'" x-cloak class="mt-5 space-y-5">
                            <label class="flex items-center justify-between gap-4 rounded-[1.25rem] border border-slate-200 bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-700 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-200">
                                <span>Use edited page</span>
                                <span class="flex items-center gap-3">
                                    <input type="hidden" name="page_overrides[{{ $pageKey }}][enabled]" value="0">
                                    <input type="checkbox" name="page_overrides[{{ $pageKey }}][enabled]" value="1" data-page-override-enabled="{{ $pageKey }}" class="h-5 w-5 rounded border-slate-300 text-slate-900 focus:ring-slate-400" {{ $pageOverride['enabled'] ? 'checked' : '' }}>
                                </span>
                            </label>

                            <label data-restore-page-defaults="{{ $pageKey }}" class="flex items-start gap-3 rounded-[1.25rem] border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-100">
                                <span class="mt-1 flex items-center">
                                    <input type="hidden" name="page_overrides[{{ $pageKey }}][restore]" value="0">
                                    <input type="checkbox" name="page_overrides[{{ $pageKey }}][restore]" value="1" data-page-override-restore="{{ $pageKey }}" class="h-5 w-5 rounded border-amber-300 text-amber-700 focus:ring-amber-400" {{ $pageOverride['restore'] ? 'checked' : '' }}>
                                </span>
                                <span>
                                    <span class="block font-semibold">Restore this page to template defaults on save</span>
                                    <span class="mt-1 block leading-6 text-amber-800/80 dark:text-amber-100/75">This clears the saved full-page edit and lets the selected template render the page again.</span>
                                </span>
                            </label>

                            <div class="space-y-2">
                                <button
                                    type="button"
                                    data-load-page-defaults="{{ $pageKey }}"
                                    x-on:click="loadTemplateDefaults('{{ $pageKey }}')"
                                    x-bind:disabled="loadingTemplateDefaults"
                                    class="inline-flex w-full items-center justify-center gap-2 rounded-[1.25rem] border border-slate-300 bg-white px-4 py-3 text-sm font-semibold text-slate-800 shadow-sm transition hover:bg-slate-50 disabled:cursor-wait disabled:opacity-60 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100 dark:hover:bg-slate-900"
                                >
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/>
                                    </svg>
                                    <span x-text="loadingTemplateDefaults ? 'Loading defaults…' : 'Load template defaults'">Load template defaults</span>
                                </button>
                                <p class="text-xs leading-5 text-slate-500 dark:text-slate-400">Replaces the HTML in the editor with the selected template's own {{ strtolower($page['label']) }} page. Save to put it live, or keep editing from there.</p>
                                <p x-show="templateDefaultsError !== ''" x-cloak x-text="templateDefaultsError" class="text-xs font-semibold text-red-600"></p>
                            </div>

                            <div class="rounded-[1.25rem] border border-slate-200 bg-slate-50 px-4 py-4 dark:border-slate-800 dark:bg-slate-950">
                                <div class="text-xs font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400">Editable scope</div>
                                <div class="mt-3 text-sm leading-6 text-slate-600 dark:text-slate-300">The editor stores the complete {{ strtolower($page['label']) }} page source. Header, menu, content, forms, and footer can all be changed in the HTML panel.</div>
                            </div>

                            <div class="overflow-hidden rounded-[1.25rem] border border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-950" data-safe-html-preview="{{ $pageKey }}">
                                <div class="border-b border-slate-200 px-4 py-3 text-xs font-semibold uppercase tracking-[0.18em] text-slate-500 dark:border-slate-800 dark:text-slate-400">Saved custom section</div>
                                <div class="min-h-28 px-4 py-4 text-sm leading-6 text-slate-600 dark:text-slate-300 [&_a]:font-semibold [&_a]:text-slate-950 [&_a]:underline [&_a]:underline-offset-4 dark:[&_a]:text-white [&_h2]:text-xl [&_h2]:font-semibold [&_h2]:text-slate-950 dark:[&_h2]:text-white [&_h3]:text-lg [&_h3]:font-semibold [&_h3]:text-slate-950 dark:[&_h3]:text-white [&_img]:mt-3 [&_img]:max-h-56 [&_img]:w-full [&_img]:rounded-[1rem] [&_img]:object-cover [&_li]:mt-1 [&_ul]:list-disc [&_ul]:pl-5">
                                    @if ($legacySection['preview_html'] !== '')
                                        {!! $legacySection['preview_html'] !!}
                                    @else
                                        <p class="text-slate-400 dark:text-slate-500">No legacy custom section is saved for this page.</p>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </aside>
            </div>
        </section>

        <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Images</p>
                    <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Media studio</h2>
                    <p class="mt-1 max-w-3xl text-sm text-slate-500 dark:text-slate-400">Every public image slot now supports three recommended premade picks first, the wider local gallery, your reusable gym library, and staged uploads that preview immediately without saving.</p>
                </div>
                <div class="rounded-[1.5rem] border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-200">
                    <div class="font-semibold">Live preview, explicit save</div>
                    <div class="mt-1">Image changes update the cards immediately. The final website only changes after you submit this form.</div>
                </div>
            </div>

            <div class="mt-6 grid gap-6 xl:grid-cols-[1.2fr_0.8fr]">
                <div class="space-y-5">
                    @foreach ($pageEditors as $pageKey => $page)
                        <section class="rounded-[1.75rem] border border-slate-200 bg-slate-50 p-5 dark:border-slate-800 dark:bg-slate-950">
                            <div class="mb-4 flex items-center justify-between gap-4">
                                <div>
                                    <h3 class="text-lg font-semibold text-slate-950 dark:text-white">{{ $page['label'] }}</h3>
                                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Manage every shipped image slot for the {{ strtolower($page['label']) }} page.</p>
                                </div>
                                <span class="rounded-full border border-slate-200 bg-white px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300">{{ count($slotsByPage[$pageKey] ?? []) }} slots</span>
                            </div>

                            <div class="grid gap-4 md:grid-cols-2">
                                @foreach ($slotsByPage[$pageKey] ?? [] as $slot)
                                    <button
                                        type="button"
                                        class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-white text-left shadow-sm transition hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-md dark:border-slate-800 dark:bg-slate-900 dark:hover:border-slate-700"
                                        data-media-slot-id="{{ $slot['id'] }}"
                                        x-on:click="openDrawer('{{ $slot['id'] }}')"
                                    >
                                        <div class="aspect-video overflow-hidden bg-slate-950">
                                            <img :src="slotPreview('{{ $slot['id'] }}')" alt="{{ $slot['label'] }} preview" class="h-full w-full object-cover">
                                        </div>
                                        <div class="space-y-3 p-4">
                                            <div class="flex items-start justify-between gap-3">
                                                <div>
                                                    <p class="text-sm font-semibold text-slate-950 dark:text-white">{{ $slot['label'] }}</p>
                                                    <p class="mt-1 text-xs uppercase tracking-[0.2em] text-slate-400 dark:text-slate-500">{{ $slot['ratio'] }} ratio</p>
                                                </div>
                                                <span class="rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-300" x-text="slotSourceLabel('{{ $slot['id'] }}')"></span>
                                            </div>
                                            <p class="text-sm leading-relaxed text-slate-500 dark:text-slate-400">{{ $slot['description'] }}</p>
                                            <div class="flex items-center justify-between gap-3">
                                                <span class="text-sm font-semibold text-slate-700 dark:text-slate-200">Change image</span>
                                                <span class="rounded-full bg-slate-900 px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-white dark:bg-white dark:text-slate-950">Open drawer</span>
                                            </div>
                                        </div>
                                    </button>
                                @endforeach
                            </div>
                        </section>
                    @endforeach
                </div>

                <aside class="space-y-5">
                    <section class="rounded-[1.75rem] border border-slate-200 bg-slate-50 p-5 shadow-sm dark:border-slate-800 dark:bg-slate-950">
                        <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Active slot</p>
                        <template x-if="activeSlot()">
                            <div class="mt-4 space-y-4">
                                <div class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-slate-950 dark:border-slate-800">
                                    <img :src="slotPreview(activeSlot().id)" alt="Selected slot preview" class="aspect-video w-full object-cover">
                                </div>
                                <div>
                                    <h3 class="text-lg font-semibold text-slate-950 dark:text-white" x-text="activeSlot().label"></h3>
                                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400" x-text="activeSlot().description"></p>
                                </div>
                                <div class="rounded-[1.25rem] border border-slate-200 bg-white px-4 py-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">
                                    <div class="font-semibold text-slate-950 dark:text-white">Current source</div>
                                    <div class="mt-1" x-text="slotSourceLabel(activeSlot().id)"></div>
                                </div>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <button type="button" class="rounded-full bg-slate-900 px-4 py-3 text-sm font-semibold text-white transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200" x-on:click="openDrawer(activeSlot().id)">Browse images</button>
                                    <button type="button" class="rounded-full border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:text-slate-950 dark:border-slate-700 dark:text-slate-200 dark:hover:border-slate-500 dark:hover:text-white" x-on:click="useDefault(activeSlot().id)">Use default</button>
                                </div>
                            </div>
                        </template>
                    </section>

                    <section class="rounded-[1.75rem] border border-slate-200 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                        <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Studio notes</p>
                        <div class="mt-4 space-y-4 text-sm leading-relaxed text-slate-600 dark:text-slate-300">
                            <p>Recommended picks are slot-aware and theme-aware. The wider gallery stays local to the app and never hotlinks external sources.</p>
                            <p>Your uploaded images stage immediately, appear in the library tab right away, and become permanent library assets when you save this form.</p>
                            <p>Resetting a slot moves it back to the template default. Existing legacy hero uploads can also be cleared from here.</p>
                        </div>
                    </section>
                </aside>
            </div>
        </section>

        <div class="grid gap-6 xl:grid-cols-[1.1fr_0.9fr]">
            <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Pages</p>
                <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Toggle public pages</h2>
                <div class="mt-5 grid gap-4 md:grid-cols-2">
                    @foreach ($pageEditors as $pageKey => $page)
                        @php
                            $enabled = (bool) old("pages.{$pageKey}.enabled", $websiteSettings['pages'][$pageKey]['enabled']);
                        @endphp
                        <label class="flex items-center justify-between rounded-[1.5rem] border border-slate-200 px-4 py-4 dark:border-slate-800">
                            <div>
                                <div class="font-medium text-slate-950 dark:text-white">{{ $page['label'] }}</div>
                                <div class="mt-1 text-sm text-slate-500 dark:text-slate-400">Show this page in the public website navigation.</div>
                            </div>
                            <div class="flex items-center gap-3">
                                <input type="hidden" name="pages[{{ $pageKey }}][enabled]" value="0">
                                <input type="checkbox" name="pages[{{ $pageKey }}][enabled]" value="1" class="h-5 w-5 rounded border-slate-300 text-slate-900 focus:ring-slate-400" {{ $enabled ? 'checked' : '' }}>
                            </div>
                        </label>
                    @endforeach
                </div>
            </section>

            <section class="rounded-[2rem] border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900" data-selected-template-summary="1">
                <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Current defaults</p>
                <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white">Selected template summary</h2>
                <div class="mt-5 overflow-hidden rounded-[1.5rem] border border-slate-200 dark:border-slate-800">
                    <img
                        src="{{ $selectedTemplate['preview_image_path'] }}"
                        :src="templateText('preview_image_path', '{{ $selectedTemplate['preview_image_path'] }}')"
                        :alt="templateName() + ' template preview'"
                        alt="Selected template preview"
                        class="aspect-video w-full object-cover"
                    >
                </div>
                <div class="mt-4 space-y-3 text-sm text-slate-600 dark:text-slate-300">
                    <p x-text="templateText('supporting', @js($selectedTemplate['supporting']))">{{ $selectedTemplate['supporting'] }}</p>
                    <div class="flex flex-wrap gap-2">
                        <template x-for="highlight in templateHighlights()" :key="selectedTemplateKey + '-' + highlight">
                            <span class="rounded-full border border-slate-200 px-3 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:border-slate-700 dark:text-slate-400" x-text="highlight"></span>
                        </template>
                    </div>
                </div>
            </section>
        </div>

        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('settings.index') }}" class="rounded-full border border-slate-300 px-5 py-3 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:text-slate-950 dark:border-slate-700 dark:text-slate-200 dark:hover:border-slate-500 dark:hover:text-white">Back to settings</a>
            <button type="submit" class="rounded-full bg-slate-900 px-5 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200">Save website settings</button>
        </div>

        <div data-mobile-website-save-bar="1" class="fixed inset-x-0 bottom-0 z-40 border-t border-slate-200 bg-white/95 px-4 py-3 shadow-[0_-10px_30px_rgba(15,23,42,0.12)] backdrop-blur dark:border-slate-800 dark:bg-slate-950/95 sm:hidden">
            <div class="flex items-center justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500 dark:text-slate-400">Template</div>
                    <div class="mt-0.5 truncate text-sm font-semibold text-slate-950 dark:text-white" x-text="templateName()">{{ $selectedTemplate['name'] }}</div>
                </div>
                <button type="submit" class="shrink-0 rounded-full bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200">Save selection</button>
            </div>
        </div>
    </form>

    <div
        x-cloak
        x-show="drawerOpen"
        x-transition.opacity
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/60 backdrop-blur-sm"
        x-on:keydown.escape.window="closeDrawer()"
    >
        <div class="relative flex h-full w-full max-w-3xl flex-col overflow-hidden border-l border-slate-200 bg-white shadow-2xl dark:border-slate-800 dark:bg-slate-950">
            <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-6 py-5 dark:border-slate-800">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Media studio</p>
                    <h2 class="mt-2 text-xl font-semibold text-slate-950 dark:text-white" x-text="activeSlot() ? activeSlot().label : 'Choose a slot'"></h2>
                    <p class="mt-1 text-sm text-slate-500 dark:text-slate-400" x-text="activeSlot() ? activeSlot().description : ''"></p>
                </div>
                <button type="button" class="rounded-full border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:border-slate-400 hover:text-slate-950 dark:border-slate-700 dark:text-slate-200 dark:hover:border-slate-500 dark:hover:text-white" x-on:click="closeDrawer()">Close</button>
            </div>

            <div class="grid min-h-0 flex-1 overflow-hidden gap-0 xl:grid-cols-[0.64fr_0.36fr]">
                <div class="flex min-h-0 flex-col overflow-hidden border-r border-slate-200 dark:border-slate-800">
                    <div class="border-b border-slate-200 px-6 py-4 dark:border-slate-800">
                        <div class="grid gap-3 md:grid-cols-[1fr_auto]">
                            <input type="search" x-model="catalogSearch" x-on:input.debounce.250ms="resetCatalogScroll($refs.catalogScroller)" placeholder="Search by mood, tag, or photographer" class="w-full rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                            <select x-model="orientationFilter" x-on:change="resetCatalogScroll($refs.catalogScroller)" class="rounded-[1rem] border border-slate-300 bg-white px-4 py-3 text-sm text-slate-900 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-2 focus:ring-slate-200 dark:border-slate-700 dark:bg-slate-900 dark:text-white dark:focus:border-slate-500 dark:focus:ring-slate-800">
                                <option value="all">All orientations</option>
                                <option value="landscape">Landscape</option>
                                <option value="portrait">Portrait</option>
                            </select>
                        </div>

                        <div class="mt-4 flex flex-wrap gap-2">
                            <button type="button" class="rounded-full px-4 py-2 text-sm font-semibold transition" :class="activeTab === 'recommended' ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-300 text-slate-700 dark:border-slate-700 dark:text-slate-200'" x-on:click="activeTab = 'recommended'">Recommended</button>
                            <button type="button" class="rounded-full px-4 py-2 text-sm font-semibold transition" :class="activeTab === 'catalog' ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-300 text-slate-700 dark:border-slate-700 dark:text-slate-200'" x-on:click="showCatalogTab($refs.catalogScroller)">Catalog</button>
                            <button type="button" class="rounded-full px-4 py-2 text-sm font-semibold transition" :class="activeTab === 'library' ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-300 text-slate-700 dark:border-slate-700 dark:text-slate-200'" x-on:click="activeTab = 'library'">Your library</button>
                            <button type="button" class="rounded-full px-4 py-2 text-sm font-semibold transition" :class="activeTab === 'upload' ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-300 text-slate-700 dark:border-slate-700 dark:text-slate-200'" x-on:click="activeTab = 'upload'">Upload</button>
                        </div>
                    </div>

                    <div x-ref="catalogScroller" x-on:scroll.passive="handleCatalogScroll($event)" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-6 py-5">
                        <template x-if="loadingCatalog && activeTab !== 'library' && activeTab !== 'upload'">
                            <div class="rounded-[1.5rem] border border-dashed border-slate-300 px-5 py-8 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">Loading the curated image set for this slot.</div>
                        </template>

                        <template x-if="catalogError !== ''">
                            <div class="mb-4 rounded-[1.5rem] border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200" x-text="catalogError"></div>
                        </template>

                        <div class="space-y-5" x-show="activeTab === 'recommended'">
                            <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">Three recommended picks are shown first for the current template and slot.</div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <template x-for="asset in recommendedAssets().slice(0, 3)" :key="'recommended-' + asset.id">
                                    <button type="button" class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-white text-left shadow-sm transition hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-md dark:border-slate-800 dark:bg-slate-900 dark:hover:border-slate-700" x-on:click="selectCatalogAsset(asset)">
                                        <div class="aspect-video overflow-hidden bg-slate-950">
                                            <img :src="asset.previewUrl" :alt="asset.label" class="h-full w-full object-cover">
                                        </div>
                                        <div class="space-y-2 p-4">
                                            <div class="flex items-start justify-between gap-3">
                                                <div>
                                                    <p class="text-sm font-semibold text-slate-950 dark:text-white" x-text="asset.label"></p>
                                                    <p class="mt-1 text-xs uppercase tracking-[0.18em] text-slate-400 dark:text-slate-500" x-text="asset.orientation"></p>
                                                </div>
                                                <span class="rounded-full px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em]" :class="isAssetSelected(asset) ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-200 text-slate-500 dark:border-slate-700 dark:text-slate-300'">Use</span>
                                            </div>
                                            <p class="text-sm text-slate-500 dark:text-slate-400" x-text="asset.photographer || asset.sourceLabel"></p>
                                        </div>
                                    </button>
                                </template>
                            </div>
                        </div>

                        <div class="space-y-5" x-show="activeTab === 'catalog'">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <template x-for="asset in visibleCatalogAssets()" :key="asset.id">
                                    <button type="button" class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-white text-left shadow-sm transition hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-md dark:border-slate-800 dark:bg-slate-900 dark:hover:border-slate-700" x-on:click="selectCatalogAsset(asset)">
                                        <div class="aspect-video overflow-hidden bg-slate-950">
                                            <img :src="asset.previewUrl" :alt="asset.label" class="h-full w-full object-cover">
                                        </div>
                                        <div class="space-y-2 p-4">
                                            <div class="flex items-start justify-between gap-3">
                                                <div>
                                                    <p class="text-sm font-semibold text-slate-950 dark:text-white" x-text="asset.label"></p>
                                                    <p class="mt-1 text-xs uppercase tracking-[0.18em] text-slate-400 dark:text-slate-500" x-text="asset.sourceLabel || asset.sourceName"></p>
                                                </div>
                                                <span class="rounded-full px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em]" :class="isAssetSelected(asset) ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-200 text-slate-500 dark:border-slate-700 dark:text-slate-300'">Select</span>
                                            </div>
                                            <div class="flex flex-wrap gap-2">
                                                <template x-for="tag in asset.tags.slice(0, 3)" :key="asset.id + '-' + tag">
                                                    <span class="rounded-full border border-slate-200 px-2 py-1 text-[11px] font-semibold uppercase tracking-[0.14em] text-slate-500 dark:border-slate-700 dark:text-slate-300" x-text="tag"></span>
                                                </template>
                                            </div>
                                        </div>
                                    </button>
                                </template>
                            </div>
                            <template x-if="hasMoreCatalogAssets()">
                                <div class="rounded-[1.5rem] border border-dashed border-slate-300 px-5 py-5 text-center text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">
                                    <p>Scroll for more images.</p>
                                    <button type="button" class="mt-3 rounded-full bg-slate-900 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200" x-on:click="showMoreCatalogAssets()">Load more images</button>
                                </div>
                            </template>
                            <template x-if="catalogAssets().length === 0">
                                <div class="rounded-[1.5rem] border border-dashed border-slate-300 px-5 py-8 text-sm text-slate-500 dark:border-slate-700 dark:text-slate-400">No catalog images match these filters.</div>
                            </template>
                        </div>

                        <div class="space-y-5" x-show="activeTab === 'library'">
                            <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">Uploads staged in this session appear here immediately and can be reused across multiple slots before you save.</div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <template x-for="asset in libraryItems()" :key="asset.id || asset.token">
                                    <div class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
                                        <button type="button" class="block w-full text-left" x-on:click="selectLibraryAsset(asset)">
                                            <div class="aspect-video overflow-hidden bg-slate-950">
                                                <img :src="asset.previewUrl" :alt="asset.label" class="h-full w-full object-cover">
                                            </div>
                                            <div class="space-y-2 p-4">
                                                <div class="flex items-start justify-between gap-3">
                                                    <div>
                                                        <p class="text-sm font-semibold text-slate-950 dark:text-white" x-text="asset.label"></p>
                                                        <p class="mt-1 text-xs uppercase tracking-[0.18em] text-slate-400 dark:text-slate-500" x-text="asset.source === 'staged' ? 'Pending upload' : 'Reusable library'"></p>
                                                    </div>
                                                    <span class="rounded-full px-2.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em]" :class="isAssetSelected(asset) ? 'bg-slate-900 text-white dark:bg-white dark:text-slate-950' : 'border border-slate-200 text-slate-500 dark:border-slate-700 dark:text-slate-300'">Use</span>
                                                </div>
                                            </div>
                                        </button>
                                        <template x-if="asset.source === 'staged'">
                                            <div class="border-t border-slate-200 px-4 py-3 dark:border-slate-800">
                                                <button type="button" class="text-sm font-semibold text-red-600 transition hover:text-red-700 dark:text-red-300 dark:hover:text-red-200" x-on:click="removeStagedAsset(asset.token)">Remove staged upload</button>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <div class="space-y-5" x-show="activeTab === 'upload'">
                            <label class="flex cursor-pointer flex-col items-center justify-center rounded-[1.75rem] border border-dashed border-slate-300 bg-slate-50 px-6 py-10 text-center transition hover:border-slate-400 hover:bg-slate-100 dark:border-slate-700 dark:bg-slate-900 dark:hover:border-slate-500 dark:hover:bg-slate-950">
                                <span class="text-sm font-semibold text-slate-950 dark:text-white">Upload a new image</span>
                                <span class="mt-2 max-w-md text-sm leading-relaxed text-slate-500 dark:text-slate-400">Stage a file now, preview it instantly, and keep it reusable across slots before the final save.</span>
                                <input type="file" accept="image/*" class="sr-only" x-on:change="uploadAsset($event)">
                                <span class="mt-4 rounded-full bg-slate-900 px-4 py-2 text-sm font-semibold text-white dark:bg-white dark:text-slate-950">Choose file</span>
                            </label>
                            <template x-if="uploadError !== ''">
                                <div class="rounded-[1.5rem] border border-red-200 bg-red-50 px-5 py-4 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200" x-text="uploadError"></div>
                            </template>
                            <template x-if="uploading">
                                <div class="rounded-[1.5rem] border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-600 dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300">Staging upload and updating the preview.</div>
                            </template>
                        </div>
                    </div>
                </div>

                <aside class="min-h-0 overflow-y-auto bg-slate-50 px-6 py-5 dark:bg-slate-900/40">
                    <div class="space-y-5">
                        <div class="overflow-hidden rounded-[1.5rem] border border-slate-200 bg-slate-950 dark:border-slate-800">
                            <img :src="activeSlot() ? slotPreview(activeSlot().id) : ''" alt="Drawer preview" class="aspect-video w-full object-cover">
                        </div>
                        <div class="rounded-[1.5rem] border border-slate-200 bg-white px-5 py-5 shadow-sm dark:border-slate-800 dark:bg-slate-950">
                            <div class="text-xs font-semibold uppercase tracking-[0.24em] text-slate-500 dark:text-slate-400">Current image</div>
                            <div class="mt-3 text-sm text-slate-600 dark:text-slate-300" x-text="activeSlot() ? slotSourceLabel(activeSlot().id) : ''"></div>
                            <div class="mt-4 grid gap-3">
                                <button type="button" class="rounded-full bg-slate-900 px-4 py-3 text-sm font-semibold text-white transition hover:bg-slate-700 dark:bg-white dark:text-slate-950 dark:hover:bg-slate-200" x-on:click="useDefault(activeSlot().id)">Use template default</button>
                                <p class="text-sm leading-relaxed text-slate-500 dark:text-slate-400">Default previews update with the selected template even before you save.</p>
                            </div>
                        </div>
                    </div>
                </aside>
            </div>
        </div>
    </div>

    {{-- Full-page editor overlay — teleported to body but stays in Alpine scope --}}
    <template x-teleport="body">
    <div
        id="fpe_overlay"
        x-show="fullPageEditorOpen"
        x-cloak
        style="position:fixed;inset:0;z-index:9000;display:flex;flex-direction:column;background:#0f172a;"
    >
        {{-- Header toolbar --}}
        <div id="fpe_header">
            {{-- Exit --}}
            <button
                type="button"
                title="Close full editor"
                class="fpe-btn"
                style="color:#f87171;"
                x-on:click="closeFullPageEditor()"
            >
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="18" x2="6" y1="6" y2="18"/><line x1="6" x2="18" y1="6" y2="18"/>
                </svg>
            </button>

            <div class="fpe-sep"></div>

            {{-- Page tabs --}}
            @foreach ($pageEditors as $pageKey => $page)
                <button
                    type="button"
                    class="fpe-btn"
                    style="width:auto;padding:0 0.625rem;font-size:0.8125rem;"
                    :class="fpePage === '{{ $pageKey }}' ? 'is-active' : ''"
                    x-on:click="fpeSwitchPage('{{ $pageKey }}')"
                >{{ $page['label'] }}</button>
            @endforeach

            <div class="fpe-sep"></div>

            {{-- Format select --}}
            <select
                data-fpe-format-select
                style="height:1.875rem;border-radius:0.5rem;border:1px solid #475569;background:#1e293b;color:#e2e8f0;font-size:0.75rem;font-weight:500;padding:0 0.5rem;outline:none;cursor:pointer;"
                x-on:change="fpeFormatBlockFrom($el)"
            >
                <option value="p">Paragraph</option>
                <option value="h2">Heading 2</option>
                <option value="h3">Heading 3</option>
                <option value="h4">Heading 4</option>
                <option value="blockquote">Blockquote</option>
            </select>

            <div class="fpe-sep"></div>

            {{-- Bold --}}
            <button type="button" title="Bold" data-fpe-header-cmd="bold" class="fpe-btn" x-on:mousedown.prevent="fpeExec('bold')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 12a4 4 0 0 0 0-8H6v8"/><path d="M15 20a4 4 0 0 0 0-8H6v8z"/>
                </svg>
            </button>

            {{-- Italic --}}
            <button type="button" title="Italic" data-fpe-header-cmd="italic" class="fpe-btn" x-on:mousedown.prevent="fpeExec('italic')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="19" x2="10" y1="4" y2="4"/><line x1="14" x2="5" y1="20" y2="20"/><line x1="15" x2="9" y1="4" y2="20"/>
                </svg>
            </button>

            <div class="fpe-sep"></div>

            {{-- Bullet list --}}
            <button type="button" title="Bullet list" class="fpe-btn" x-on:mousedown.prevent="fpeExec('insertUnorderedList')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="9" x2="21" y1="6" y2="6"/><line x1="9" x2="21" y1="12" y2="12"/><line x1="9" x2="21" y1="18" y2="18"/>
                    <circle cx="4" cy="6" r="1" fill="currentColor"/><circle cx="4" cy="12" r="1" fill="currentColor"/><circle cx="4" cy="18" r="1" fill="currentColor"/>
                </svg>
            </button>

            {{-- Ordered list --}}
            <button type="button" title="Numbered list" class="fpe-btn" x-on:mousedown.prevent="fpeExec('insertOrderedList')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="10" x2="21" y1="6" y2="6"/><line x1="10" x2="21" y1="12" y2="12"/><line x1="10" x2="21" y1="18" y2="18"/>
                    <path d="M4 6h1v4"/><path d="M4 10h2"/><path d="M6 18H4c0-1 2-2 2-3s-1-1.5-2-1"/>
                </svg>
            </button>

            <div class="fpe-sep"></div>

            {{-- Insert link --}}
            <button type="button" title="Insert link" class="fpe-btn" x-on:mousedown.prevent="fpeInsertLink()">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 1 1 0 10h-2"/><line x1="11" x2="13" y1="12" y2="12"/>
                </svg>
            </button>

            {{-- Remove link --}}
            <button type="button" title="Remove link" class="fpe-btn" x-on:mousedown.prevent="fpeExec('unlink')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m18.84 12.25 1.72-1.71h-.02a5.004 5.004 0 0 0-.12-7.07 5.006 5.006 0 0 0-6.95 0l-1.72 1.71"/>
                    <path d="m5.17 11.75-1.71 1.71a5.004 5.004 0 0 0 .12 7.07 5.006 5.006 0 0 0 6.95 0l1.71-1.71"/>
                    <line x1="8" x2="8" y1="2" y2="5"/><line x1="2" x2="5" y1="8" y2="8"/>
                    <line x1="16" x2="16" y1="19" y2="22"/><line x1="19" x2="22" y1="16" y2="16"/>
                </svg>
            </button>

            {{-- Insert image --}}
            <button type="button" title="Insert image" class="fpe-btn" x-on:mousedown.prevent="fpeInsertImage()">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>
                </svg>
            </button>

            {{-- Horizontal rule --}}
            <button type="button" title="Horizontal divider" class="fpe-btn" x-on:mousedown.prevent="fpeInsertHR()">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="3" x2="21" y1="12" y2="12"/>
                    <line x1="3" x2="7" y1="6" y2="6"/><line x1="3" x2="7" y1="18" y2="18"/>
                    <line x1="17" x2="21" y1="6" y2="6"/><line x1="17" x2="21" y1="18" y2="18"/>
                </svg>
            </button>

            {{-- Clear formatting --}}
            <button type="button" title="Clear formatting" class="fpe-btn" x-on:mousedown.prevent="fpeExec('removeFormat')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 7V4h16v3"/><path d="M5 20h6"/><path d="M13 4 8 20"/><line x1="22" x2="16" y1="15" y2="21"/><line x1="16" x2="22" y1="15" y2="21"/>
                </svg>
            </button>

            <div class="fpe-sep"></div>

            {{-- Undo / Redo --}}
            <button type="button" title="Undo" class="fpe-btn" x-on:mousedown.prevent="fpeExec('undo')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>
                </svg>
            </button>
            <button type="button" title="Redo" class="fpe-btn" x-on:mousedown.prevent="fpeExec('redo')">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 14 5-5-5-5"/><path d="M20 9H9.5a5.5 5.5 0 0 0 0 11H13"/>
                </svg>
            </button>

            <div class="fpe-sep"></div>

            {{-- Device toggle --}}
            <button
                type="button"
                title="Desktop"
                class="fpe-btn"
                :class="fpeDevice === 'desktop' ? 'is-active' : ''"
                x-on:click="fpeSetDevice('desktop')"
            >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="20" height="14" x="2" y="3" rx="2"/><line x1="8" x2="16" y1="21" y2="21"/><line x1="12" x2="12" y1="17" y2="21"/>
                </svg>
            </button>
            <button
                type="button"
                title="Mobile"
                class="fpe-btn"
                :class="fpeDevice === 'mobile' ? 'is-active' : ''"
                x-on:click="fpeSetDevice('mobile')"
            >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect width="14" height="20" x="5" y="2" rx="2" ry="2"/><path d="M12 18h.01"/>
                </svg>
            </button>

            {{-- Spacer --}}
            <div style="flex:1"></div>

            {{-- Unsaved indicator --}}
            <span
                x-show="fpeUnsaved"
                x-cloak
                style="font-size:0.75rem;color:#fbbf24;font-weight:600;flex-shrink:0;"
            >Unsaved changes</span>

            {{-- Save & Close --}}
            <button
                type="button"
                class="fpe-btn"
                style="width:auto;padding:0 0.875rem;border-radius:9999px;background:#f8fafc;color:#0f172a;font-size:0.8125rem;"
                x-on:click="fpeSaveAndClose()"
            >Save &amp; close</button>

            {{-- Save only --}}
            <button
                type="button"
                class="fpe-btn"
                style="width:auto;padding:0 0.875rem;border-radius:9999px;border:1px solid #334155;font-size:0.8125rem;"
                x-on:click="fpeSave()"
            >Save</button>
        </div>

        {{-- Loading state --}}
        <div id="fpe_loading" x-show="!fpeReady">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="animation:spin 1s linear infinite;margin-right:0.5rem;" aria-hidden="true">
                <path d="M21 12a9 9 0 1 1-6.219-8.56"/>
            </svg>
            Loading page...
        </div>

        {{-- iframe container --}}
        <div id="fpe_iframe_wrap">
            <iframe
                id="fpe_iframe"
                title="Full page editor"
                sandbox="allow-same-origin"
                style="flex:1;width:100%;border:0;display:block;background:#fff;margin:0 auto;"
            ></iframe>
        </div>
    </div>
</template>

{{-- Floating selection toolbar (teleported to body, bound to parent component) --}}
<template x-teleport="body">
    <div id="fpe_floating_bar">
        <select
            data-fpe-format-select
            x-on:change="fpeFormatBlockFrom($el)"
        >
            <option value="p">¶ Para</option>
            <option value="h2">H2</option>
            <option value="h3">H3</option>
            <option value="h4">H4</option>
        </select>

        <span class="fpe-sep"></span>

        <button type="button" title="Bold" data-fpe-cmd="bold" class="fpe-btn" x-on:mousedown.prevent="fpeExec('bold')">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M14 12a4 4 0 0 0 0-8H6v8"/><path d="M15 20a4 4 0 0 0 0-8H6v8z"/>
            </svg>
        </button>

        <button type="button" title="Italic" data-fpe-cmd="italic" class="fpe-btn" x-on:mousedown.prevent="fpeExec('italic')">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="19" x2="10" y1="4" y2="4"/><line x1="14" x2="5" y1="20" y2="20"/><line x1="15" x2="9" y1="4" y2="20"/>
            </svg>
        </button>

        <span class="fpe-sep"></span>

        <button type="button" title="Insert link" class="fpe-btn" x-on:mousedown.prevent="fpeInsertLink()">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 1 1 0 10h-2"/><line x1="11" x2="13" y1="12" y2="12"/>
            </svg>
        </button>

        <button type="button" title="Clear formatting" class="fpe-btn" x-on:mousedown.prevent="fpeExec('removeFormat')">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M4 7V4h16v3"/><path d="M5 20h6"/><path d="M13 4 8 20"/><line x1="22" x2="16" y1="15" y2="21"/><line x1="16" x2="22" y1="15" y2="21"/>
            </svg>
        </button>
    </div>
</template>
</div>

@endsection
