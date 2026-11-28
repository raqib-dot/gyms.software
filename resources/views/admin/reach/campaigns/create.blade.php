@extends('layouts.app')

@section('title', 'New Admin Email Campaign')

@section('content')
<div class="space-y-6 w-full">
    <div>
        <h1 class="text-2xl font-bold text-gray-900 dark:text-white">New platform email campaign</h1>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            Draft a campaign, pick your gym owner audience segment, and build the message below.
        </p>
    </div>

    <form method="POST" action="{{ route('admin.reach.campaigns.store') }}" id="reach-campaign-form" class="space-y-6">
        @csrf

        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-6 space-y-5">
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                <div class="lg:col-span-1">
                    <label for="name" class="block text-sm font-semibold text-gray-700 dark:text-gray-200">Campaign name (optional)</label>
                    <input id="name" name="name" type="text" value="{{ old('name', $campaign->name) }}"
                           class="mt-1 w-full rounded-lg border-gray-200 dark:border-gray-700 dark:bg-gray-900 dark:text-white" />
                    @error('name')
                        <div class="mt-1 text-sm text-red-600">{{ $message }}</div>
                    @enderror
                </div>

                <div class="lg:col-span-1">
                    <label for="segment_key" class="block text-sm font-semibold text-gray-700 dark:text-gray-200">Audience segment</label>
                    <select id="segment_key" name="segment_key"
                            class="mt-1 w-full rounded-lg border-gray-200 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        @foreach($audiences as $key => $label)
                            <option value="{{ $key }}" @selected(old('segment_key', $campaign->segment_key) === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('segment_key')
                        <div class="mt-1 text-sm text-red-600">{{ $message }}</div>
                    @enderror
                </div>

                <div class="lg:col-span-1">
                    <label for="subject" class="block text-sm font-semibold text-gray-700 dark:text-gray-200">Email subject</label>
                    <input id="subject" name="subject" type="text" value="{{ old('subject', $campaign->subject) }}"
                           class="mt-1 w-full rounded-lg border-gray-200 dark:border-gray-700 dark:bg-gray-900 dark:text-white" />
                    @error('subject')
                        <div class="mt-1 text-sm text-red-600">{{ $message }}</div>
                    @enderror
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                <div class="lg:col-span-1">
                    <label for="template" class="block text-sm font-semibold text-gray-700 dark:text-gray-200">Start from template</label>
                    <select id="template" class="mt-1 w-full rounded-lg border-gray-200 dark:border-gray-700 dark:bg-gray-900 dark:text-white">
                        <option value="">(No template)</option>
                        @foreach($templates as $template)
                            <option value="{{ $template->uuid }}" @selected($selectedTemplateUuid === $template->uuid)>{{ $template->name }}</option>
                        @endforeach
                    </select>
                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">Changing this reloads the page and replaces the draft design.</div>
                </div>

                <div class="lg:col-span-2 flex flex-col gap-3 justify-end">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" name="replies_enabled" value="1" class="rounded border-gray-300 dark:border-gray-700"
                               @checked(old('replies_enabled', $campaign->replies_enabled)) />
                        <span>Enable replies</span>
                    </label>

                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                        <input type="checkbox" name="is_marketing" value="1" class="rounded border-gray-300 dark:border-gray-700"
                               @checked(old('is_marketing', $campaign->is_marketing)) />
                        <span>Marketing message</span>
                    </label>
                    <div class="-mt-2 ml-6 text-xs text-gray-500 dark:text-gray-400">Only goes to gym owners who said yes to marketing emails. Owners who never answered are left out.</div>
                </div>
            </div>

            <input type="hidden" name="editor_state_json" id="editor_state_json" value="">
            <input type="hidden" name="html" id="html" value="{{ old('html') }}">

            <div>
                <div class="mb-2">
                    <div class="text-sm font-semibold text-gray-700 dark:text-gray-200">Email content</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        Build this campaign visually with merge tags like <code class="bg-gray-100 px-1 rounded">@{{owner_first_name}}</code>, <code class="bg-gray-100 px-1 rounded">@{{gym_name}}</code>, and <code class="bg-gray-100 px-1 rounded">@{{platform_name}}</code>.
                    </div>
                </div>

                @include('reach.partials.editor-embed', [
                    'editorProps' => $editorProps,
                    'formId' => 'reach-campaign-form',
                ])

                @error('html')
                    <div class="mt-2 text-sm text-red-600">{{ $message }}</div>
                @enderror
            </div>

            <div class="flex items-center justify-between gap-3">
                <a href="{{ route('admin.reach.campaigns.index') }}" class="btn btn-secondary">Back</a>
                <button type="submit" class="btn btn-primary">Create draft</button>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
    <script @cspNonce>
        (() => {
            const templateSelect = document.getElementById('template');
            if (!templateSelect) {
                return;
            }

            templateSelect.addEventListener('change', () => {
                const value = templateSelect.value;
                const url = new URL(window.location.href);

                if (value) {
                    url.searchParams.set('template', value);
                } else {
                    url.searchParams.delete('template');
                }

                window.location.href = url.toString();
            });
        })();
    </script>
@endpush
