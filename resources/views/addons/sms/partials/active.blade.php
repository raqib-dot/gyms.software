<div class="space-y-6">
    <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Active SMS line</h2>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Use this gym number for one-to-one member texting.</p>
            </div>
            <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">Active</span>
        </div>

        <div class="mt-6 grid gap-4 sm:grid-cols-3">
            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Number</p>
                <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $addon->twilio_phone_number }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Monthly charge</p>
                <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $addon->monthly_charge_amount_pence ? 'GBP ' . number_format($addon->monthly_charge_amount_pence / 100, 2) : 'Not stored' }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Line type</p>
                <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ ucfirst(str_replace('_', ' ', (string) $addon->number_type)) }}</p>
            </div>
        </div>
    </div>

    <div class="grid gap-6 xl:grid-cols-2">
        <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Recent conversations</h2>
            <div class="mt-4 space-y-3">
                @forelse($recentThreads as $thread)
                    <a href="{{ route('addons.sms.thread', $thread->member) }}" class="block rounded-lg border border-gray-200 p-4 transition-colors hover:bg-gray-50 dark:border-gray-700 dark:hover:bg-gray-700/50">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="font-medium text-gray-900 dark:text-white">{{ $thread->member?->full_name ?? 'Unknown member' }}</p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Str::limit($thread->body, 110) }}</p>
                            </div>
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ optional($thread->created_at)->diffForHumans() }}</span>
                        </div>
                    </a>
                @empty
                    <p class="text-sm text-gray-600 dark:text-gray-300">No SMS threads yet.</p>
                @endforelse
            </div>
        </div>

        <div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Members</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Open a member thread to review eligibility and send a direct SMS.</p>
            <div class="mt-4 space-y-3 max-h-[28rem] overflow-auto pr-1">
                @forelse($members as $member)
                    <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <p class="font-medium text-gray-900 dark:text-white">{{ $member->full_name }}</p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $member->phone ?: 'No phone number stored' }}</p>
                            </div>
                            <a href="{{ route('addons.sms.thread', $member) }}" class="inline-flex items-center rounded-lg border border-primary-200 px-3 py-2 text-sm font-medium text-primary-700 transition-colors hover:bg-primary-50 dark:border-primary-700 dark:text-primary-300 dark:hover:bg-primary-900/20">Open thread</a>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-600 dark:text-gray-300">No members found for this gym.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
