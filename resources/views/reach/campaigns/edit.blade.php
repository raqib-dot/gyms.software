@extends('layouts.app')

@section('title', 'Edit Email Campaign')

@section('content')
<div class="space-y-6 w-full">
    <div class="app-page-head">
        <div>
            <h1 class="app-page-title">Edit campaign</h1>
            <p class="app-page-sub">This is still a draft. Sending + recipient logging comes next.</p>
        </div>

        <div class="flex flex-wrap gap-3 items-center">
            <a href="{{ route('reach.campaigns.index') }}" class="app-btn app-btn-secondary">Back to campaigns</a>
        </div>
    </div>

    <form method="POST" action="{{ route('reach.campaigns.update', $campaign) }}" id="reach-campaign-form" class="space-y-6">
        @csrf
        @method('PUT')

        <div class="app-card space-y-5">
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

            <div class="flex flex-col gap-3">
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" name="replies_enabled" value="1" class="rounded border-gray-300 dark:border-gray-700"
                           @checked(old('replies_enabled', $campaign->replies_enabled)) />
                    <span>Enable replies (Conversations)</span>
                </label>

                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="checkbox" name="is_marketing" value="1" class="rounded border-gray-300 dark:border-gray-700"
                           @checked(old('is_marketing', $campaign->is_marketing)) />
                    <span>Marketing message</span>
                </label>
            </div>

            <input type="hidden" name="editor_state_json" id="editor_state_json" value="{{ old('editor_state_json') }}">
            <input type="hidden" name="html" id="html" value="{{ old('html') }}">

            <div>
                <div class="mb-2">
                    <div class="text-sm font-semibold text-gray-700 dark:text-gray-200">Email content</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        Build this campaign visually with merge tags like <code class="bg-gray-100 px-1 rounded">@{{member_first_name}}</code>, <code class="bg-gray-100 px-1 rounded">@{{gym_name}}</code>, and <code class="bg-gray-100 px-1 rounded">@{{membership_end_date}}</code>.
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
                <div class="text-xs text-gray-500 dark:text-gray-400">Campaign ID: {{ $campaign->uuid }} • Status: {{ $campaign->status }}</div>
                <div class="flex flex-wrap gap-3 items-center justify-end">
                    <button type="submit" class="app-btn app-btn-primary">Save campaign</button>
                    {{-- Submits this form, so what is on screen is saved and then sent.
                         Kept after Save so Enter in a field saves and does not send. --}}
                    @if($campaign->status === 'draft')
                        <button type="submit" name="save_and_queue" value="1" class="app-btn app-btn-primary"
                                data-confirm="Save this campaign and queue it for sending to the selected segment?">Queue send</button>
                    @endif
                </div>
            </div>
        </div>
    </form>

    <div class="app-card !p-0 overflow-hidden">
        <div class="px-6 py-4 border-b border-neutral-100 dark:border-neutral-700 flex items-start justify-between gap-4">
            <div>
                <h2 class="text-base font-semibold text-neutral-900 dark:text-white">Recipient log</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Shows the latest delivery status. (Refresh to see updates.)</p>
            </div>

            <div class="text-xs text-gray-500 dark:text-gray-400">
                <div>Pending: {{ (int) ($recipientStats['pending'] ?? 0) }}</div>
                <div>Sent: {{ (int) ($recipientStats['sent'] ?? 0) }}</div>
                <div>Failed: {{ (int) ($recipientStats['failed'] ?? 0) }}</div>
                {{-- Members left out at send time for a marketing campaign, so the figures add up. --}}
                @if((int) ($recipientStats['skipped'] ?? 0) > 0)
                    <div>Not sent (marketing emails off): {{ (int) $recipientStats['skipped'] }}</div>
                @endif
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="app-table w-full">
                <thead>
                    <tr>
                        <th>Email</th>
                        <th>Status</th>
                        <th>Sent at</th>
                        <th>Error</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recentRecipients as $recipient)
                        <tr>
                            <td>{{ $recipient->email }}</td>
                            <td>{{ $recipient->status }}</td>
                            <td>{{ $recipient->sent_at?->format('Y-m-d H:i') }}</td>
                            <td>{{ $recipient->error_message }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-6 text-center text-sm text-gray-500 dark:text-gray-400">
                                No recipients yet. Queue the campaign to populate this log.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
