<div class="rounded-xl bg-white p-6 shadow-sm dark:bg-gray-800">
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Provisioning in progress</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">Stripe billing is attached, but Twilio still needs to finish activation for this number.</p>
        </div>
        <span class="inline-flex items-center rounded-full bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">{{ strtoupper((string) $addon->provisioning_status) }}</span>
    </div>

    <div class="mt-6 rounded-lg border border-dashed border-amber-300 p-4 dark:border-amber-700">
        <dl class="grid gap-4 sm:grid-cols-2 text-sm">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Selected number</dt>
                <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $addon->twilio_phone_number ?: 'Not stored yet' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Monthly charge</dt>
                <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $addon->monthly_charge_amount_pence ? 'GBP ' . number_format($addon->monthly_charge_amount_pence / 100, 2) : 'Pending config' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Country</dt>
                <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $addon->number_country_iso ?: 'Pending' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Number type</dt>
                <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $addon->number_type ?: 'Pending' }}</dd>
            </div>
        </dl>
        <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">If activation does not complete automatically, a software admin can retry it from `Admin -> SMS Packages -> Provisioning Issues`.</p>
    </div>
</div>
