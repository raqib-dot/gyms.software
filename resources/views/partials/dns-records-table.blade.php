@php
    /** @var array<int,array{type:string,name:string,value:string,priority?:int,weight?:int,port?:int}> $records */
    $records     ??= [];
    $title       ??= null;
    $description ??= null;
    /** @var array<int,'verified'|'pending'|'failed'|'unknown'> $statuses */
    $statuses    ??= [];

    $hasPriority = collect($records)->contains(fn ($r) => !is_null(data_get($r, 'priority')));
    $hasWeight   = collect($records)->contains(fn ($r) => !is_null(data_get($r, 'weight')));
    $hasPort     = collect($records)->contains(fn ($r) => !is_null(data_get($r, 'port')));
    $hasStatus   = !empty($statuses);
@endphp

@if (!empty($records))
<div>
    @if ($title)
    <div class="flex items-start justify-between gap-3 {{ $description ? 'mb-3' : 'mb-2' }}">
        <div>
            <h4 class="text-sm font-semibold text-neutral-900 dark:text-white">{{ $title }}</h4>
            @if ($description)
            <p class="mt-0.5 text-sm text-neutral-500 dark:text-neutral-400">{{ $description }}</p>
            @endif
        </div>
    </div>
    @endif

    <div class="overflow-hidden rounded-xl border border-neutral-200 dark:border-neutral-700">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-700">
                <thead class="bg-neutral-50 dark:bg-neutral-900/60">
                    <tr>
                        <th scope="col" class="w-20 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Type</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Host / Name</th>
                        <th scope="col" class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Value</th>
                        @if ($hasPriority)
                        <th scope="col" class="w-24 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Priority</th>
                        @endif
                        @if ($hasWeight)
                        <th scope="col" class="w-24 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Weight</th>
                        @endif
                        @if ($hasPort)
                        <th scope="col" class="w-20 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Port</th>
                        @endif
                        @if ($hasStatus)
                        <th scope="col" class="w-28 px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">Status</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-100 bg-white dark:divide-neutral-800 dark:bg-neutral-950/20">
                    @foreach ($records as $i => $record)
                    @php
                        $rType   = strtoupper(data_get($record, 'type', ''));
                        $rStatus = $statuses[$i] ?? data_get($record, 'status', 'unknown');

                        $typeCls = match ($rType) {
                            'CNAME' => 'bg-primary-50 text-primary-700 ring-primary-600/20 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20',
                            'MX'    => 'bg-secondary-50 text-secondary-700 ring-secondary-600/20 dark:bg-secondary-500/10 dark:text-secondary-300 dark:ring-secondary-500/20',
                            'SRV'   => 'bg-indigo-50 text-indigo-700 ring-indigo-600/20 dark:bg-indigo-500/10 dark:text-indigo-300 dark:ring-indigo-500/20',
                            'TLSA'  => 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-500/20',
                            'TXT'   => 'bg-neutral-100 text-neutral-700 ring-neutral-600/20 dark:bg-neutral-800 dark:text-neutral-300 dark:ring-neutral-500/20',
                            default => 'bg-neutral-100 text-neutral-600 ring-neutral-600/10 dark:bg-neutral-800 dark:text-neutral-400',
                        };

                        $statusCls = match ($rStatus) {
                            'verified' => 'bg-secondary-50 text-secondary-700 ring-secondary-700/10 dark:bg-secondary-500/10 dark:text-secondary-300 dark:ring-secondary-500/20',
                            'pending'  => 'bg-warning-50 text-warning-700 ring-warning-700/10 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20',
                            'failed'   => 'bg-error-50 text-error-700 ring-error-700/10 dark:bg-error-500/10 dark:text-error-300 dark:ring-error-500/20',
                            default    => '',
                        };

                        $statusLabel = match ($rStatus) {
                            'verified' => 'Verified',
                            'pending'  => 'Pending',
                            'failed'   => 'Failed',
                            default    => null,
                        };
                    @endphp
                    <tr class="group">
                        <td class="whitespace-nowrap px-4 py-3.5">
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $typeCls }}">{{ $rType }}</span>
                        </td>
                        <td class="px-4 py-3.5">
                            <div class="flex min-w-0 items-center gap-2">
                                <span class="min-w-0 break-all font-mono text-xs text-neutral-800 dark:text-neutral-200">{{ data_get($record, 'name') }}</span>
                                <button
                                    type="button"
                                    data-copy="{{ data_get($record, 'name') }}"
                                    title="Copy to clipboard"
                                    class="dns-copy-btn shrink-0 rounded p-0.5 text-neutral-300 opacity-0 transition-all group-hover:opacity-100 hover:text-neutral-700 dark:text-neutral-600 dark:hover:text-neutral-200"
                                >
                                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                </button>
                            </div>
                        </td>
                        <td class="px-4 py-3.5">
                            <div class="flex min-w-0 items-center gap-2">
                                <span class="min-w-0 break-all font-mono text-xs text-neutral-800 dark:text-neutral-200">{{ data_get($record, 'value') }}</span>
                                <button
                                    type="button"
                                    data-copy="{{ data_get($record, 'value') }}"
                                    title="Copy to clipboard"
                                    class="dns-copy-btn shrink-0 rounded p-0.5 text-neutral-300 opacity-0 transition-all group-hover:opacity-100 hover:text-neutral-700 dark:text-neutral-600 dark:hover:text-neutral-200"
                                >
                                    <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                </button>
                            </div>
                        </td>
                        @if ($hasPriority)
                        <td class="whitespace-nowrap px-4 py-3.5 font-mono text-xs text-neutral-500 dark:text-neutral-400">
                            {{ data_get($record, 'priority') ?? '-' }}
                        </td>
                        @endif
                        @if ($hasWeight)
                        <td class="whitespace-nowrap px-4 py-3.5 font-mono text-xs text-neutral-500 dark:text-neutral-400">
                            {{ data_get($record, 'weight') ?? '-' }}
                        </td>
                        @endif
                        @if ($hasPort)
                        <td class="whitespace-nowrap px-4 py-3.5 font-mono text-xs text-neutral-500 dark:text-neutral-400">
                            {{ data_get($record, 'port') ?? '-' }}
                        </td>
                        @endif
                        @if ($hasStatus)
                        <td class="whitespace-nowrap px-4 py-3.5">
                            @if ($statusLabel)
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium ring-1 ring-inset {{ $statusCls }}">{{ $statusLabel }}</span>
                            @else
                            <span class="text-xs text-neutral-400 dark:text-neutral-600">-</span>
                            @endif
                        </td>
                        @endif
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

@once
@push('scripts')
<script @cspNonce>
document.addEventListener('click', function (e) {
    const btn = e.target.closest('.dns-copy-btn');
    if (!btn) return;
    const text = btn.dataset.copy ?? '';
    navigator.clipboard.writeText(text).then(() => {
        const icon = btn.querySelector('svg');
        if (!icon) return;
        const original = icon.innerHTML;
        icon.innerHTML = '<path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>';
        btn.classList.add('!opacity-100', '!text-secondary-600', 'dark:!text-secondary-400');
        setTimeout(() => {
            icon.innerHTML = original;
            btn.classList.remove('!opacity-100', '!text-secondary-600', 'dark:!text-secondary-400');
        }, 1500);
    });
});
</script>
@endpush
@endonce
