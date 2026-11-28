@extends('layouts.app')

@section('title', 'Support Ticket')

@section('content')
<div class="space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">{{ $ticket->subject }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Ticket #{{ $ticket->id }} • {{ $ticket->gym?->name }}</p>
        </div>
        <a href="{{ route('admin.support-tickets.index') }}" class="btn-secondary">Back to queue</a>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-4 space-y-3">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white uppercase tracking-wide">Ticket Details</h2>
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Gym Owner</p>
                <p class="text-sm text-gray-900 dark:text-white">{{ $ticket->creator?->full_name ?? $ticket->creator?->name ?? 'Unknown owner' }}</p>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $ticket->creator?->email }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Priority</p>
                <p class="text-sm text-gray-900 dark:text-white">{{ ucfirst($ticket->priority) }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Created</p>
                <p class="text-sm text-gray-900 dark:text-white">{{ $ticket->created_at->format('F j, Y g:i A') }}</p>
            </div>
            <div>
                <p class="text-xs text-gray-500 dark:text-gray-400">Last Reply</p>
                <p class="text-sm text-gray-900 dark:text-white">{{ $ticket->last_reply_at?->diffForHumans() ?? '—' }}</p>
            </div>
        </div>

        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-4">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white uppercase tracking-wide mb-3">Update Status</h2>
            <form method="POST" action="{{ route('admin.support-tickets.update-status', $ticket) }}" class="space-y-3">
                @csrf
                @method('PATCH')
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Status</label>
                    <select name="status" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white focus:ring-neutral-500 focus:border-neutral-500">
                        @foreach($statuses as $status)
                            <option value="{{ $status }}" {{ $ticket->status === $status ? 'selected' : '' }}>
                                {{ str_replace('_', ' ', ucfirst($status)) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="submit" class="btn-secondary">Save Status</button>
            </form>
        </div>

        <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm p-4">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white uppercase tracking-wide mb-3">Reply to Owner</h2>
            <form method="POST" action="{{ route('admin.support-tickets.reply', $ticket) }}" enctype="multipart/form-data" class="space-y-3">
                @csrf
                <div>
                    <textarea
                        name="message"
                        rows="6"
                        class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white focus:ring-neutral-500 focus:border-neutral-500"
                        placeholder="Write a clear response for the gym owner."
                        required
                    >{{ old('message') }}</textarea>
                    @error('message')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
                <div>
                    <input
                        type="file"
                        name="attachments[]"
                        multiple
                        class="w-full text-xs text-gray-500 dark:text-gray-400 file:mr-3 file:rounded file:border-0 file:bg-neutral-600 file:px-3 file:py-1.5 file:font-semibold file:text-white hover:file:bg-neutral-500"
                    >
                    @error('attachments')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('attachments.*')
                        <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
                <button type="submit" class="btn-primary">Send Reply</button>
            </form>
        </div>
    </div>

    <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm">
        <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
            <h2 class="text-sm font-semibold text-gray-900 dark:text-white uppercase tracking-wide">Conversation</h2>
        </div>
        <div class="p-4 space-y-4">
            @forelse($ticket->messages as $message)
                @php
                    $messageAttachments = collect(data_get($message, 'attachments', []));
                @endphp
                <div class="rounded-xl border p-4 {{ $message->is_admin_reply ? 'border-green-200 dark:border-green-900/50 bg-green-50/60 dark:bg-green-900/10' : 'border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40' }}">
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-sm font-semibold text-gray-900 dark:text-white">
                            @if($message->is_admin_reply)
                                Support Admin
                            @elseif($message->user)
                                {{ $message->user->full_name ?? $message->user->name ?? $message->user->email }}
                            @else
                                Gym Owner
                            @endif
                        </p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $message->created_at->format('M j, Y g:i A') }}</p>
                    </div>
                    <p class="mt-2 text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">{{ $message->body }}</p>
                    @if($messageAttachments->isNotEmpty())
                        <div class="mt-3 border-t border-gray-200 pt-3 dark:border-gray-700">
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Attachments</p>
                            <div class="mt-2 space-y-2">
                                @foreach($messageAttachments as $attachment)
                                    @php
                                        $attachmentUrl = data_get($attachment, 'url')
                                            ?? data_get($attachment, 'download_url')
                                            ?? data_get($attachment, 'path');
                                        $attachmentName = data_get($attachment, 'original_name')
                                            ?? data_get($attachment, 'filename')
                                            ?? basename((string) data_get($attachment, 'path', 'attachment'));
                                        $attachmentSize = data_get($attachment, 'human_size')
                                            ?? data_get($attachment, 'size_readable');
                                    @endphp
                                    <a href="{{ $attachmentUrl ?: '#' }}" class="inline-flex w-full items-center justify-between rounded border border-gray-200 px-3 py-2 text-sm text-gray-700 hover:bg-gray-100 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-700/50 {{ $attachmentUrl ? '' : 'pointer-events-none opacity-70' }}">
                                        <span class="truncate pr-3">{{ $attachmentName }}</span>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $attachmentSize ?: 'File' }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">No messages yet.</p>
            @endforelse
        </div>
    </div>
</div>
@endsection
