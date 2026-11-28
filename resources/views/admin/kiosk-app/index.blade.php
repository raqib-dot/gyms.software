@extends('layouts.app')

@section('title', 'Kiosk App')

@section('content')
<div class="flex flex-col gap-6 w-full">

    <div>
        <h1 class="font-display text-2xl font-bold text-neutral-900 dark:text-white">{{ __('admin.kiosk_app.title') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ trans_choice('admin.kiosk_app.builds_uploaded', $releaseCount, ['count' => $releaseCount]) }}
            {{ __('admin.kiosk_app.intro') }}
        </p>
    </div>

    @if(session('success'))
        <div class="rounded-xl border border-secondary-200 bg-secondary-50 px-4 py-3 text-sm text-secondary-800 dark:border-secondary-800/60 dark:bg-secondary-950/20 dark:text-secondary-300">
            {{ session('success') }}
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900/60 dark:bg-red-950/20 dark:text-red-300">
            <ul class="list-disc pl-4">
                @foreach($errors->all() as $error)
                    <li>
                        {{ $error }}
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="rounded-2xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900" aria-labelledby="download-password-heading">
        <h2 id="download-password-heading" class="text-base font-semibold text-neutral-900 dark:text-white">Download password</h2>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            Set the shared password for the Resources Downloads page and its APK files. Share it with the people who install your kiosks.
            Changing it locks all previously unlocked browsers.
        </p>
        <p class="mt-2 text-sm text-neutral-700 dark:text-neutral-300">
            {{ $downloadPasswordConfigured ? 'A download password is set.' : 'No password is set. The Downloads area is locked.' }}
            <a href="{{ route('resources.downloads.localized', ['locale' => 'en']) }}" class="underline">Open Downloads</a>
        </p>
        <form method="POST" action="{{ route('admin.kiosk-app.download-password') }}" class="mt-4 grid gap-4 sm:grid-cols-2">
            @csrf
            @method('PUT')
            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">New download password</span>
                <input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password" class="form-input" aria-describedby="download-password-help">
                <span id="download-password-help" class="text-xs text-neutral-500 dark:text-neutral-400">Use at least 12 characters, up to 72 bytes. The current password cannot be viewed.</span>
            </label>
            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">Confirm download password</span>
                <input type="password" name="password_confirmation" required minlength="12" maxlength="72" autocomplete="new-password" class="form-input">
            </label>
            <div class="sm:col-span-2"><button type="submit" class="btn-primary">Save download password</button></div>
        </form>
    </section>

    {{-- ── UPLOAD ──────────────────────────────────────────────────────────── --}}
    <div class="rounded-2xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
        <h2 class="text-base font-semibold text-neutral-900 dark:text-white">{{ __('admin.kiosk_app.upload_heading') }}</h2>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ __('admin.kiosk_app.upload_source') }} <code class="text-xs">android-kiosk-webview/app/build/outputs/apk/</code>.
            {{ __('admin.kiosk_app.upload_intro') }}
        </p>

        <form method="POST" action="{{ route('admin.kiosk-app.store') }}" enctype="multipart/form-data" class="mt-4 grid gap-4 sm:grid-cols-2">
            @csrf

            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_terminal_type') }}</span>
                <select name="terminal_type" required class="form-input">
                    @foreach($terminalTypes as $terminal)
                        <option value="{{ $terminal['type'] }}" @selected(old('terminal_type') === $terminal['type'])>
                            {{ $terminal['label'] }} ({{ $terminal['flavor'] }})
                        </option>
                    @endforeach
                </select>
            </label>

            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_apk') }}</span>
                <input type="file" name="apk" accept=".apk" required class="form-input">
            </label>

            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_version_name') }}</span>
                <input type="text" name="version_name" value="{{ old('version_name') }}" placeholder="1.0.0" required maxlength="40" class="form-input">
            </label>

            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_version_code') }}</span>
                <input type="number" name="version_code" value="{{ old('version_code') }}" placeholder="1" min="1" required class="form-input">
                <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('admin.kiosk_app.hint_version_code') }}</span>
            </label>

            <label class="flex flex-col gap-1.5 text-sm">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_min_android') }}</span>
                <input type="text" name="min_android_version" value="{{ old('min_android_version') }}" placeholder="5.0" maxlength="20" class="form-input">
            </label>

            <label class="flex flex-col gap-1.5 text-sm sm:col-span-2">
                <span class="font-medium text-neutral-700 dark:text-neutral-300">{{ __('admin.kiosk_app.field_release_notes') }}</span>
                {{-- The value starts at column 0: HTML drops the first newline after <textarea>, so this keeps the old input free of stray indentation. --}}
                <textarea name="release_notes" rows="3" maxlength="2000" class="form-input">
{{ old('release_notes') }}</textarea>
            </label>

            <div class="sm:col-span-2">
                <button type="submit" class="btn-primary">{{ __('admin.kiosk_app.submit') }}</button>
            </div>
        </form>
    </div>

    {{-- ── BUILDS ──────────────────────────────────────────────────────────── --}}
    @foreach($terminalTypes as $terminal)
        <div class="rounded-2xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
            <div class="flex items-baseline justify-between gap-3">
                <h2 class="text-base font-semibold text-neutral-900 dark:text-white">
                    {{ $terminal['label'] }}
                </h2>
                <span class="text-xs text-neutral-500 dark:text-neutral-400">
                    {{ $terminal['flavor'] }}
                </span>
            </div>

            @if($terminal['releases']->isEmpty())
                <p class="mt-3 text-sm text-neutral-500 dark:text-neutral-400">{{ __('admin.kiosk_app.empty') }}</p>
            @else
                <div class="mt-4 overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
                            <tr>
                                <th class="py-2 pr-4 font-medium">{{ __('admin.kiosk_app.column_version') }}</th>
                                <th class="py-2 pr-4 font-medium">{{ __('admin.kiosk_app.column_code') }}</th>
                                <th class="py-2 pr-4 font-medium">{{ __('admin.kiosk_app.column_size') }}</th>
                                <th class="py-2 pr-4 font-medium">{{ __('admin.kiosk_app.column_status') }}</th>
                                <th class="py-2 pr-4 font-medium">{{ __('admin.kiosk_app.column_uploaded') }}</th>
                                <th class="py-2 font-medium"><span class="sr-only">{{ __('admin.kiosk_app.column_actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-100 dark:divide-neutral-800">
                            @foreach($terminal['releases'] as $release)
                                <tr>
                                    <td class="py-3 pr-4 font-medium text-neutral-900 dark:text-white">
                                        {{ $release->version_name }}
                                    </td>
                                    <td class="py-3 pr-4 text-neutral-600 dark:text-neutral-400">
                                        {{ $release->version_code }}
                                    </td>
                                    <td class="py-3 pr-4 text-neutral-600 dark:text-neutral-400">
                                        {{ $release->readableSize() }}
                                    </td>
                                    <td class="py-3 pr-4">
                                        @if($release->is_published)
                                            <span class="rounded-full bg-secondary-50 px-2 py-0.5 text-xs font-medium text-secondary-700 dark:bg-secondary-950/30 dark:text-secondary-300">{{ __('admin.kiosk_app.status_published') }}</span>
                                        @else
                                            <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-600 dark:bg-neutral-800 dark:text-neutral-400">{{ __('admin.kiosk_app.status_hidden') }}</span>
                                        @endif
                                    </td>
                                    <td class="py-3 pr-4 text-neutral-600 dark:text-neutral-400">
                                        {{ $release->created_at?->format('j M Y') }}
                                    </td>
                                    <td class="py-3">
                                        <div class="flex flex-wrap items-center justify-end gap-2">
                                            <a href="{{ route('admin.kiosk-app.download', $release) }}" class="btn-secondary btn-sm">{{ __('admin.kiosk_app.action_download') }}</a>

                                            <form method="POST" action="{{ route('admin.kiosk-app.publish', $release) }}">
                                                @csrf
                                                <input type="hidden" name="publish" value="{{ $release->is_published ? 0 : 1 }}">
                                                <button type="submit" class="btn-secondary btn-sm">
                                                    {{ $release->is_published ? __('admin.kiosk_app.action_hide') : __('admin.kiosk_app.action_publish') }}
                                                </button>
                                            </form>

                                            <form method="POST" action="{{ route('admin.kiosk-app.destroy', $release) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-secondary btn-sm text-red-600 dark:text-red-400">{{ __('admin.kiosk_app.action_delete') }}</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endforeach
</div>
@endsection
