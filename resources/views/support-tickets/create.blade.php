@extends('layouts.app')

@section('title', 'New Support Ticket')

@section('page-header')
    <a href="{{ route('support-tickets.index') }}" class="inline-flex items-center rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-slate-700 transition-all duration-200 ease-in-out hover:bg-gray-100">
        Back to Support Tickets
    </a>
@endsection

@section('content')
@php
    $categoryOptions = $categories ?? [
        'billing' => 'Billing',
        'bug' => 'Bug',
        'hardware' => 'Hardware',
        'account' => 'Account',
    ];

    $impactLevels = $impactLevels ?? [
        'single_user' => 'Single User',
        'entire_gym' => 'Entire Gym',
        'blocker' => 'Blocker',
    ];

    $gymLocationOptions = $gymLocations ?? [];

    $createFormState = [
        'category' => old('category', ''),
        'impactLevel' => old('impact_level', 'single_user'),
        'gymLocationId' => (string) old('gym_location_id', ''),
        'priority' => old('priority', 'normal'),
    ];
@endphp

<div class="mx-auto w-full max-w-5xl">
    <section class="rounded-md border border-gray-200 bg-white">
        <div class="border-b border-gray-200 px-6 py-4">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Submit Support Ticket</h1>
            <p class="mt-1 text-sm text-slate-500">Provide operational context so our support team can triage and resolve faster.</p>
        </div>

        <form
            action="{{ route('support-tickets.store') }}"
            method="POST"
            enctype="multipart/form-data"
            class="space-y-8 px-6 py-6"
            x-data="supportTicketCreateForm"
        >
            @csrf

            <section class="space-y-6 border border-gray-200 p-5">
                <div>
                    <h2 class="text-base font-semibold tracking-tight text-slate-900">Issue Summary</h2>
                    <p class="mt-1 text-xs text-slate-500">Capture what is affected and how broadly this impacts gym operations.</p>
                </div>

                <div>
                    <label for="subject" class="block text-sm font-semibold text-slate-800">Subject</label>
                    <p class="mt-0.5 text-xs text-slate-500">Use a clear summary line, for example: "POS payments failing at front desk".</p>
                    <input
                        id="subject"
                        name="subject"
                        type="text"
                        value="{{ old('subject') }}"
                        maxlength="180"
                        required
                        class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        placeholder="Short, specific summary"
                    >
                    @error('subject')
                        <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div>
                        <label for="category" class="block text-sm font-semibold text-slate-800">Category</label>
                        <p class="mt-0.5 text-xs text-slate-500">Choose the functional area impacted.</p>
                        <select
                            id="category"
                            name="category"
                            x-model="form.category"
                            class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        >
                            <option value="">Select category</option>
                            @foreach($categoryOptions as $categoryValue => $categoryLabel)
                                @php
                                    $optionValue = is_int($categoryValue)
                                        ? (is_scalar($categoryLabel) ? (string) $categoryLabel : (string) data_get($categoryLabel, 'value', data_get($categoryLabel, 'id', '')))
                                        : (string) $categoryValue;

                                    $optionLabel = is_scalar($categoryLabel)
                                        ? (string) $categoryLabel
                                        : (string) data_get($categoryLabel, 'label', data_get($categoryLabel, 'name', ucfirst(str_replace('_', ' ', $optionValue))));
                                @endphp
                                <option value="{{ $optionValue }}">{{ $optionLabel }}</option>
                            @endforeach
                        </select>
                        @error('category')
                            <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="priority" class="block text-sm font-semibold text-slate-800">Priority</label>
                        <p class="mt-0.5 text-xs text-slate-500">Set urgency based on business impact and workaround availability.</p>
                        <select
                            id="priority"
                            name="priority"
                            x-model="form.priority"
                            required
                            class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        >
                            @foreach($priorities as $priority)
                                <option value="{{ $priority }}">{{ ucfirst($priority) }}</option>
                            @endforeach
                        </select>
                        @error('priority')
                            <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="impact_level" class="block text-sm font-semibold text-slate-800">Impact Level</label>
                        <p class="mt-0.5 text-xs text-slate-500">Identify operational reach of the issue.</p>
                        <select
                            id="impact_level"
                            name="impact_level"
                            x-model="form.impactLevel"
                            class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        >
                            @foreach($impactLevels as $impactValue => $impactLabel)
                                @php
                                    $impactOptionValue = is_int($impactValue)
                                        ? (is_scalar($impactLabel) ? (string) $impactLabel : (string) data_get($impactLabel, 'value', data_get($impactLabel, 'id', '')))
                                        : (string) $impactValue;

                                    $impactOptionLabel = is_scalar($impactLabel)
                                        ? (string) $impactLabel
                                        : (string) data_get($impactLabel, 'label', data_get($impactLabel, 'name', ucfirst(str_replace('_', ' ', $impactOptionValue))));
                                @endphp
                                <option value="{{ $impactOptionValue }}">{{ $impactOptionLabel }}</option>
                            @endforeach
                        </select>
                        @error('impact_level')
                            <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="gym_location_id" class="block text-sm font-semibold text-slate-800">Gym Location</label>
                        <p class="mt-0.5 text-xs text-slate-500">Specify the affected facility or branch.</p>
                        <select
                            id="gym_location_id"
                            name="gym_location_id"
                            x-model="form.gymLocationId"
                            class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        >
                            <option value="">Select location</option>
                            @forelse($gymLocationOptions as $locationValue => $locationLabel)
                                @php
                                    $locationOptionValue = is_int($locationValue)
                                        ? (string) data_get($locationLabel, 'id', data_get($locationLabel, 'value', $locationLabel))
                                        : (string) $locationValue;

                                    $locationOptionLabel = is_scalar($locationLabel)
                                        ? (string) $locationLabel
                                        : (string) data_get($locationLabel, 'name', data_get($locationLabel, 'label', 'Location ' . $locationOptionValue));
                                @endphp
                                <option value="{{ $locationOptionValue }}">{{ $locationOptionLabel }}</option>
                            @empty
                                <option value="" disabled>No locations available</option>
                            @endforelse
                        </select>
                        @error('gym_location_id')
                            <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </section>

            <section class="space-y-6 border border-gray-200 p-5">
                <div>
                    <label for="message" class="block text-sm font-semibold text-slate-800">Detailed Description</label>
                    <p class="mt-0.5 text-xs text-slate-500">Please include any error codes on your screen, steps to reproduce, expected result, and actual result.</p>
                    <textarea
                        id="message"
                        name="message"
                        rows="10"
                        required
                        class="mt-1 block w-full rounded-md border border-gray-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        placeholder="Describe the issue with complete operational context."
                    >{{ old('message') }}</textarea>
                    @error('message')
                        <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                    @enderror
                </div>

                <div
                    class="rounded-xl border-2 border-dashed border-gray-300 p-8 text-center transition-all duration-200 ease-in-out hover:border-neutral-500 hover:bg-neutral-50"
                    x-on:dragover.prevent="$el.classList.add('border-neutral-500', 'bg-neutral-50')"
                    x-on:dragleave.prevent="$el.classList.remove('border-neutral-500', 'bg-neutral-50')"
                    x-on:drop.prevent="dropFiles($event)"
                >
                    <label for="attachments" class="block text-sm font-semibold text-slate-800">Attachments</label>
                    <p class="mt-1 text-xs text-slate-500">Drag files here or browse to upload screenshots, logs, and exported reports.</p>
                    <div class="mt-4 flex justify-center text-slate-400">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-9 w-9" viewBox="0 0 24 24" fill="none" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 16a4 4 0 01-.5-7.97A5.5 5.5 0 0117 8.5h.5a3.5 3.5 0 010 7H16" />
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 11v8m0-8l-3 3m3-3l3 3" />
                        </svg>
                    </div>
                    <input
                        x-ref="attachmentFiles"
                        id="attachments"
                        type="file"
                        name="attachments[]"
                        multiple
                        x-on:change="chooseFiles($event)"
                        class="sr-only"
                    >
                    <label for="attachments" class="mt-4 inline-flex cursor-pointer items-center rounded-md border border-neutral-200 bg-neutral-50 px-4 py-2 text-sm font-semibold text-neutral-700 transition-all duration-200 ease-in-out hover:bg-neutral-100">Choose files</label>
                    @error('attachments')
                        <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                    @enderror
                    @error('attachments.*')
                        <p class="mt-1 text-sm font-medium text-rose-600">{{ $message }}</p>
                    @enderror

                    <template x-if="files.length">
                        <div class="mt-3 rounded border border-gray-200 bg-white p-3">
                            <div class="mb-2 flex items-center justify-between">
                                <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Selected Files</p>
                                <button type="button" x-on:click="clearFiles()" class="text-xs font-medium text-slate-600 transition-all duration-200 ease-in-out hover:text-slate-900">Clear</button>
                            </div>
                            <ul class="space-y-1 text-sm text-slate-700">
                                <template x-for="file in files" :key="file.name + file.size">
                                    <li class="truncate" x-text="fileLabel(file)"></li>
                                </template>
                            </ul>
                        </div>
                    </template>
                </div>
            </section>

            <section class="flex flex-col gap-4 border border-gray-200 p-5 md:flex-row md:items-center md:justify-between">
                <label class="inline-flex items-start gap-2 text-sm text-slate-700">
                    <input
                        type="checkbox"
                        name="notify_via_email"
                        value="1"
                        class="mt-0.5 h-4 w-4 rounded border-gray-300 text-neutral-700 transition-all duration-200 ease-in-out focus:border-neutral-600 focus:outline-none focus:ring-2 focus:ring-neutral-500/30"
                        {{ old('notify_via_email', '1') ? 'checked' : '' }}
                    >
                    <span>
                        <span class="block font-medium text-slate-800">Email me when support replies</span>
                        <span class="block text-xs text-slate-500">You will still receive in-app notifications for this support ticket.</span>
                    </span>
                </label>

                <div class="flex items-center justify-end gap-2">
                    <a href="{{ route('support-tickets.index') }}" class="inline-flex items-center rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-slate-700 transition-all duration-200 ease-in-out hover:bg-gray-100">Cancel</a>
                    <button type="submit" class="inline-flex items-center rounded-md bg-neutral-700 px-4 py-2 text-sm font-semibold text-white transition-all duration-200 ease-in-out hover:bg-neutral-600">Submit Ticket</button>
                </div>
            </section>
        </form>
    </section>
</div>
@endsection

@push('scripts')
<script @cspNonce>
    window.supportTicketCreateFormState = @json($createFormState);

    if (typeof window.supportTicketCreateForm !== 'function') {
        window.supportTicketCreateForm = function supportTicketCreateForm() {
            return {
                form: {
                    category: window.supportTicketCreateFormState?.category ?? '',
                    impactLevel: window.supportTicketCreateFormState?.impactLevel ?? 'single_user',
                    gymLocationId: window.supportTicketCreateFormState?.gymLocationId ?? '',
                    priority: window.supportTicketCreateFormState?.priority ?? 'normal',
                },
                files: [],
                setFiles(fileList) {
                    this.files = Array.from(fileList || []);
                },
                chooseFiles(event) {
                    this.setFiles(event.target.files);
                },
                dropFiles(event) {
                    event.currentTarget?.classList.remove('border-neutral-500', 'bg-neutral-50');
                    const droppedFiles = event.dataTransfer ? Array.from(event.dataTransfer.files || []) : [];
                    const transfer = new DataTransfer();
                    droppedFiles.forEach((file) => transfer.items.add(file));
                    this.$refs.attachmentFiles.files = transfer.files;
                    this.setFiles(transfer.files);
                },
                clearFiles() {
                    this.files = [];
                    this.$refs.attachmentFiles.value = '';
                },
                fileLabel(file) {
                    return `${file.name} (${Math.max(1, Math.round(file.size / 1024))} KB)`;
                },
            };
        };
    }

    // The CSP build of Alpine cannot call a global from x-data, so the form is
    // registered by name before Alpine starts.
    if (window.Alpine) {
        window.Alpine.data('supportTicketCreateForm', window.supportTicketCreateForm);
    } else {
        document.addEventListener('alpine:init', () => {
            window.Alpine.data('supportTicketCreateForm', window.supportTicketCreateForm);
        });
    }
</script>
@endpush
