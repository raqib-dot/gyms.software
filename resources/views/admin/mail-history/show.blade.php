@extends('layouts.app')

@section('title', 'Mail History Details')

@section('content')
<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Mail Details</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Full source/destination details for this outbound message.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($entry->canBeResent())
                <form method="POST" action="{{ route('admin.mail-history.resend', ['log' => $entry->id]) }}"
                      data-confirm="{{ 'Resend this email to '.$entry->recipient_email.'?' }}">
                    @csrf
                    <button type="submit" class="btn-primary">Resend email</button>
                </form>
            @else
                <span class="text-xs text-gray-500 dark:text-gray-400" title="Only emails sent after resend was added keep their full message.">Full message not stored, so this email can't be resent</span>
            @endif
            <a href="{{ route('admin.mail-history.index', request()->query()) }}" class="btn-secondary">Back to Mail History</a>
        </div>
    </div>

    @if($entry->resent_from_id)
        <p class="text-sm text-gray-600 dark:text-gray-300">
            This is a resend of
            <a class="text-blue-600 hover:underline dark:text-blue-400" href="{{ route('admin.mail-history.show', ['log' => $entry->resent_from_id]) }}">mail #{{ $entry->resent_from_id }}</a>.
        </p>
    @endif

    <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
        <div class="rounded-xl bg-white p-4 shadow-sm dark:bg-gray-800">
            <p class="text-sm text-gray-500 dark:text-gray-400">Sent</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">{{ ($entry->sent_at ?? $entry->created_at)?->format('Y-m-d H:i:s') }}</p>
        </div>
        <div class="rounded-xl bg-white p-4 shadow-sm dark:bg-gray-800">
            <p class="text-sm text-gray-500 dark:text-gray-400">Status</p>
            <span class="mt-1 inline-flex rounded-full px-2 py-1 text-xs font-semibold {{ $entry->status_badge_class }}">
                {{ $entry->status_label }}
            </span>
        </div>
        <div class="rounded-xl bg-white p-4 shadow-sm dark:bg-gray-800">
            <p class="text-sm text-gray-500 dark:text-gray-400">Type</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">{{ ucwords(str_replace('_', ' ', $entry->email_type ?: 'transactional')) }}</p>
        </div>
        <div class="rounded-xl bg-white p-4 shadow-sm dark:bg-gray-800">
            <p class="text-sm text-gray-500 dark:text-gray-400">Source type</p>
            <p class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">{{ $entry->source_type ?: 'raw' }}</p>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Source</h2>
            <dl class="mt-4 space-y-3">
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Sender</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->sender_name ?: ($entry->sender_email ?: '—') }}</dd>
                    @if($entry->sender_name && $entry->sender_email)
                        <dd class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->sender_email }}</dd>
                    @endif
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Source class</dt>
                    <dd class="text-sm font-mono text-gray-900 dark:text-white break-all">{{ $entry->source_class ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Mailer</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->mailer ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Message ID</dt>
                    <dd class="text-sm font-mono text-gray-900 dark:text-white break-all">{{ $entry->message_id ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Gym</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->gym?->name ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">User</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->user?->name ?: ($entry->user?->email ?: '—') }}</dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Destination</h2>
            <dl class="mt-4 space-y-3">
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Recipient</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->recipient_name ?: $entry->recipient_email }}</dd>
                    @if($entry->recipient_name)
                        <dd class="text-xs text-gray-500 dark:text-gray-400">{{ $entry->recipient_email }}</dd>
                    @endif
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Recipient type</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->recipient_type ?: 'to' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Subject</dt>
                    <dd class="text-sm text-gray-900 dark:text-white break-words">{{ $entry->subject ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Status code</dt>
                    <dd class="text-sm text-gray-900 dark:text-white">{{ $entry->status_code ?: '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Error</dt>
                    <dd class="text-sm text-red-600 dark:text-red-400 break-words">{{ $entry->error_message ?: '—' }}</dd>
                </div>
            </dl>
        </div>
    </div>

    <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800">
        <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Metadata</h2>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Stored diagnostic details for this send event.</p>
        <pre class="mt-3 max-h-[480px] overflow-auto rounded-lg bg-gray-900 p-4 text-xs text-gray-100">{{ $metadata ? json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '{}' }}</pre>
    </div>
</div>
@endsection
