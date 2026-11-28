@extends('layouts.app')

@section('title', 'Edit Admin Email Campaign')

@section('content')
<div class="space-y-6 w-full">
    <div class="flex items-start justify-between gap-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Edit platform campaign</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">This is still a draft. Send it to gym owners when ready.</p>
        </div>

        <div class="flex flex-wrap gap-3 items-center justify-end">
            <a href="{{ route('admin.reach.campaigns.index') }}" class="btn btn-secondary">Back to campaigns</a>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.reach.campaigns.update', $campaign) }}" id="reach-campaign-form" class="space-y-6">
        @csrf
        @method('PUT')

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

            <div class="flex flex-col gap-3">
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

            <input type="hidden" name="editor_state_json" id="editor_state_json" value="">
            <input type="hidden" name="html" id="html" value="{{ old('html', $campaign->html) }}">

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
                <div class="text-xs text-gray-500 dark:text-gray-400">Campaign ID: {{ $campaign->uuid }} | Status: {{ $campaign->status }}</div>
                <div class="flex flex-wrap gap-3 items-center justify-end">
                    <button type="submit" class="btn btn-primary">Save campaign</button>
                    {{-- Submits this form, so what is on screen is saved and then sent.
                         Kept after Save so Enter in a field saves and does not send. --}}
                    @if($campaign->status === 'draft')
                        <button type="submit" name="save_and_queue" value="1" class="btn btn-primary"
                                data-confirm="Save this campaign and queue it for sending to the selected gym owner segment?">Queue send</button>
                    @endif
                </div>
            </div>
        </div>
    </form>

    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-6 space-y-4">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Recipient log</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Shows the latest delivery status to gym owners. (Refresh to see updates.)</p>
            </div>

            <div class="text-xs text-gray-500 dark:text-gray-400">
                <div>Pending: {{ (int) ($recipientStats['pending'] ?? 0) }}</div>
                <div>Sent: {{ (int) ($recipientStats['sent'] ?? 0) }}</div>
                <div>Failed: {{ (int) ($recipientStats['failed'] ?? 0) }}</div>
                {{-- Owners left out at send time for a marketing campaign, so the figures add up. --}}
                @if((int) ($recipientStats['skipped'] ?? 0) > 0)
                    <div>Not sent (marketing emails off): {{ (int) $recipientStats['skipped'] }}</div>
                @endif
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900/40">
                    <tr>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Email</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Status</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Sent at</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wider">Error</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @forelse($recentRecipients as $recipient)
                        <tr class="hover:bg-gray-50/70 dark:hover:bg-gray-900/30">
                            <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $recipient->email }}</td>
                            <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $recipient->status }}</td>
                            <td class="px-4 py-3 text-sm text-gray-700 dark:text-gray-300">{{ $recipient->sent_at?->format('Y-m-d H:i') }}</td>
                            <td class="px-4 py-3 text-xs text-gray-500 dark:text-gray-400">{{ $recipient->error_message }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-6 text-center text-sm text-gray-700 dark:text-gray-300">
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

