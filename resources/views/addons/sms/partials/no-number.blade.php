<div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Buy a number</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Search Twilio numbers by country, capabilities, and number type. SMS capability is always required.</p>
        </div>
        <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">No active number</span>
    </div>

    <div class="mt-6">
        @include('addons.sms.partials.number-search', ['visibleNumberConfigs' => $visibleNumberConfigs])
    </div>
</div>
