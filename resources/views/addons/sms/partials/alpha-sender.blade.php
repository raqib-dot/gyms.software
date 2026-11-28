<div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Alpha Sender ID</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Use a branded sender name in supported countries while Twilio falls back to your phone number elsewhere.</p>
        </div>
        <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-slate-700/40 dark:text-slate-200">{{ strtoupper((string) $addon->alpha_sender_status) }}</span>
    </div>

    @if(trim((string) $addon->twilio_messaging_service_sid) === '')
        <p class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-700 dark:bg-amber-900/20 dark:text-amber-200">
            Alpha sender IDs become available after Twilio finishes provisioning the Messaging Service for this SMS addon.
        </p>
    @else
        <form action="{{ route('addons.sms.alpha-sender.update') }}" method="POST" class="mt-6 space-y-4">
            @csrf
            @method('PUT')
            <div>
                <label for="alpha_sender_id" class="block text-sm font-medium text-gray-700 dark:text-gray-300">Sender ID</label>
                <input
                    id="alpha_sender_id"
                    name="alpha_sender_id"
                    type="text"
                    maxlength="11"
                    value="{{ old('alpha_sender_id', $addon->alpha_sender_id ?? '') }}"
                    class="mt-2 w-full rounded-xl border-gray-300 bg-white text-gray-900 focus:border-primary-500 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                    placeholder="FITGYM">
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">Up to 11 characters. Must contain letters. Allowed: letters, numbers, spaces, <code>+</code>, <code>&amp;</code>, <code>_</code>, and <code>-</code>.</p>
            </div>
            <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Save alpha sender ID</button>
        </form>
    @endif

    <div class="mt-6 grid gap-4 sm:grid-cols-3">
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Dynamic Countries</p>
            <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $alphaSenderSummary['dynamic_supported'] }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Registration Countries</p>
            <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $alphaSenderSummary['registration_required'] }}</p>
        </div>
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Unsupported Countries</p>
            <p class="mt-2 text-lg font-semibold text-gray-900 dark:text-white">{{ $alphaSenderSummary['unsupported'] }}</p>
        </div>
    </div>

    <div class="mt-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Registration Requests</h3>
        <div class="mt-3 space-y-3 max-h-80 overflow-auto pr-1">
            @forelse($alphaSenderCountries as $country)
                @php($registration = $country['registration'] ?? null)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="font-medium text-gray-900 dark:text-white">{{ $country['country_name'] }} <span class="text-xs text-gray-500 dark:text-gray-400">({{ $country['iso_code'] }})</span></p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $country['support_summary'] }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="inline-flex items-center rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700 dark:bg-slate-700/40 dark:text-slate-200">{{ strtoupper((string) ($registration->status ?? 'not_requested')) }}</span>
                            <form action="{{ route('addons.sms.alpha-sender.registrations.store') }}" method="POST">
                                @csrf
                                <input type="hidden" name="country_iso" value="{{ $country['iso_code'] }}">
                                <button type="submit" class="inline-flex items-center rounded-lg border border-primary-200 px-3 py-2 text-sm font-medium text-primary-700 transition-colors hover:bg-primary-50 dark:border-primary-700 dark:text-primary-300 dark:hover:bg-primary-900/20">
                                    {{ $registration ? 'Resubmit' : 'Request' }}
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            @empty
                <p class="text-sm text-gray-600 dark:text-gray-300">No registration-required countries are available in the current alpha sender catalog.</p>
            @endforelse
        </div>
    </div>
</div>
