@extends('layouts.app')

@section('title', 'Login Attempt #' . $attempt->id)

@section('content')
<div class="space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-white">Login Attempt #{{ $attempt->id }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Recorded {{ $attempt->created_at?->format('Y-m-d H:i:s') }} ({{ $attempt->created_at?->diffForHumans() }})</p>
        </div>
        <a href="{{ route('admin.login-attempts.index', request()->query()) }}" class="btn-secondary">Back to Attempts</a>
    </div>

    @php
        $statusClasses = match($attempt->status) {
            'success' => 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
            'failed' => 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
            'blocked' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
            default => 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300',
        };
        $resolvedClientIp = is_string($context['resolved_client_ip'] ?? null) ? $context['resolved_client_ip'] : $attempt->ip_address;
        $proxyType = is_string($context['proxy_type'] ?? null) ? $context['proxy_type'] : 'direct';
        $ipSource = is_string($context['ip_source'] ?? null) ? $context['ip_source'] : 'unknown';
        $cfConnectingIp = is_string($context['cf_connecting_ip'] ?? null) ? $context['cf_connecting_ip'] : null;
        $cfRay = is_string($context['cf_ray'] ?? null) ? $context['cf_ray'] : null;
        $cfCountry = is_string($context['cf_ipcountry'] ?? null) ? $context['cf_ipcountry'] : null;
    @endphp

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800 lg:col-span-2">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Attempt Summary</h2>

            <dl class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</dt>
                    <dd class="mt-1">
                        <span class="inline-flex rounded-full px-2 py-1 text-xs font-semibold {{ $statusClasses }}">{{ ucfirst($attempt->status ?? 'unknown') }}</span>
                    </dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Type</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ ucfirst((string) $attempt->type) }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Method</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ ucfirst(str_replace('_', ' ', (string) $attempt->method)) }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Gym</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->gym?->name ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">User</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->user?->name ?? 'Unknown User' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Email</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->email ?? $attempt->user?->email ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">IP Address</dt>
                    <dd class="mt-1 text-sm font-medium font-mono text-gray-900 dark:text-white">{{ $resolvedClientIp ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Device</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->device_type ?? 'unknown' }}</dd>
                </div>

                <div class="sm:col-span-2">
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">User Agent</dt>
                    <dd class="mt-1 break-words text-sm text-gray-900 dark:text-white">{{ $attempt->user_agent ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Failed Attempts (window)</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->failed_attempts ?? 0 }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Blocked Until</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $attempt->blocked_until?->format('Y-m-d H:i:s') ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Proxy Type</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ str_replace('_', ' ', $proxyType) }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">IP Source</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $ipSource }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">CF-Connecting-IP</dt>
                    <dd class="mt-1 text-sm font-medium font-mono text-gray-900 dark:text-white">{{ $cfConnectingIp ?? '—' }}</dd>
                </div>

                <div>
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">CF-IPCountry</dt>
                    <dd class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $cfCountry ?? '—' }}</dd>
                </div>

                <div class="sm:col-span-2">
                    <dt class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">CF-Ray</dt>
                    <dd class="mt-1 break-words text-sm text-gray-900 dark:text-white">{{ $cfRay ?? '—' }}</dd>
                </div>
            </dl>
        </div>

        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Failure Reason</h2>
            <div class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-200">
                {{ $attempt->failure_reason ?: 'No failure reason recorded.' }}
            </div>

            @if($resolvedClientIp)
                <div class="mt-4 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">IP Security Control</h3>

                    @if($activeIpBlock)
                        <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">
                            This IP is currently disabled until {{ $activeIpBlock->blocked_until?->format('Y-m-d H:i:s') ?? 'manually re-enabled' }}.
                        </p>
                        <form method="POST" action="{{ route('admin.login-attempts.unblock-ip', array_merge(['blockedIp' => $activeIpBlock->id], request()->query())) }}" class="mt-3">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn-secondary btn-sm">Re-enable IP</button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('admin.login-attempts.block-ip', request()->query()) }}" class="mt-3 space-y-2">
                            @csrf
                            <input type="hidden" name="ip_address" value="{{ $resolvedClientIp }}">
                            <input type="hidden" name="duration_minutes" value="{{ (int) config('security.auth.ip_blocking.default_manual_block_minutes', 60) }}">
                            <input type="hidden" name="reason" value="Blocked from login attempt detail page">
                            <button type="submit" class="btn-danger btn-sm">Disable This IP</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-800">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Request Context</h2>

        @if(empty($context))
            <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">No extended request context was stored for this attempt.</p>
        @else
            <div class="mt-4 overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-700">
                        <tr>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-300">Key</th>
                            <th class="px-4 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500 dark:text-gray-300">Value</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach($context as $key => $value)
                            @php
                                $displayValue = is_array($value)
                                    ? json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                                    : (string) $value;
                            @endphp
                            <tr>
                                <td class="whitespace-nowrap px-4 py-3 align-top text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ str_replace('_', ' ', $key) }}</td>
                                <td class="px-4 py-3 align-top text-sm text-gray-900 dark:text-white">
                                    @if(is_array($value))
                                        <pre class="whitespace-pre-wrap break-words rounded bg-gray-50 p-2 text-xs dark:bg-gray-900/50">{{ $displayValue }}</pre>
                                    @else
                                        <span class="break-words">{{ $displayValue }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
