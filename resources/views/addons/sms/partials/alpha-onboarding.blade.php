<div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Set up alpha sender</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                @if(is_array($country) && filled($country['country_name'] ?? null))
                    {{ $country['country_name'] }} supports branded alphanumeric sender IDs, so Reach-enabled gyms can start with alpha sender setup instead of buying a phone number.
                @else
                    Your region supports branded alphanumeric sender IDs, so Reach-enabled gyms can start with alpha sender setup instead of buying a phone number.
                @endif
            </p>
        </div>
        <span class="inline-flex items-center rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300">Alpha supported</span>
    </div>

    <div class="mt-6 rounded-lg border border-primary-200 bg-primary-50/60 p-4 text-sm text-primary-800 dark:border-primary-800/60 dark:bg-primary-900/20 dark:text-primary-200">
        We will provision an SMS addon around Twilio Messaging Services first, then you can save your sender ID and request any country registrations you need.
    </div>

    <form action="{{ route('addons.sms.alpha-onboarding.store') }}" method="POST" class="mt-6">
        @csrf
        <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">
            Enable alpha sender
        </button>
    </form>
</div>
