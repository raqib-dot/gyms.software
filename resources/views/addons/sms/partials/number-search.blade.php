@php
    $countryOptions = $visibleNumberConfigs
        ->map(fn ($config) => [
            'iso' => $config->country_iso,
            'label' => $config->country_iso . ' - ' . ucfirst(str_replace('_', ' ', $config->number_type)),
        ])
        ->unique(fn ($option) => $option['iso'] . ':' . $option['label'])
        ->values();
@endphp

<div class="space-y-4" data-sms-number-search>
    <div class="grid gap-4 lg:grid-cols-2">
        <div>
            <label for="sms-country-iso" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Country</label>
            <select id="sms-country-iso" name="country_iso" class="w-full rounded-lg border border-gray-200 bg-white px-4 py-2 text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                @foreach($countryOptions as $option)
                    <option value="{{ $option['iso'] }}">{{ $option['iso'] }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="sms-number-type" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Number type</label>
            <select id="sms-number-type" name="number_type" class="w-full rounded-lg border border-gray-200 bg-white px-4 py-2 text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                <option value="local">Local</option>
                <option value="mobile">Mobile</option>
                <option value="toll_free">Toll-free</option>
            </select>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-[1fr_auto_auto]">
        <div>
            <label for="sms-search-term" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Search by digits or phrase</label>
            <input id="sms-search-term" type="text" name="search_term" class="w-full rounded-lg border border-gray-200 bg-white px-4 py-2 text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white" placeholder="Area code, prefix, or phrase">
        </div>
        <div>
            <label for="sms-match-mode" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Match mode</label>
            <select id="sms-match-mode" name="match_mode" class="w-full rounded-lg border border-gray-200 bg-white px-4 py-2 text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
                <option value="contains">Contains</option>
                <option value="starts_with">Starts with</option>
                <option value="ends_with">Ends with</option>
            </select>
        </div>
        <div class="flex items-end">
            <button type="button" data-search-button class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 font-medium text-white transition-colors hover:bg-primary-700">Search</button>
        </div>
    </div>

    <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
        <p class="text-sm font-medium text-gray-700 dark:text-gray-300">Capabilities</p>
        <div class="mt-3 flex flex-wrap gap-4 text-sm text-gray-600 dark:text-gray-300">
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="voice_enabled" class="rounded border-gray-300"> Voice</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="sms_enabled" class="rounded border-gray-300" checked disabled> SMS</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="mms_enabled" class="rounded border-gray-300"> MMS</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="fax_enabled" class="rounded border-gray-300"> Fax</label>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-3">
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Region</label>
                <input type="text" name="region" class="w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Locality</label>
                <input type="text" name="locality" class="w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Postal code</label>
                <input type="text" name="postal_code" class="w-full rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm text-gray-900 focus:border-transparent focus:ring-2 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:text-white">
            </div>
        </div>

        <div class="mt-4 flex flex-wrap gap-4 text-xs text-gray-600 dark:text-gray-300">
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="exclude_beta" class="rounded border-gray-300"> Exclude beta numbers</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="exclude_all_address_required" class="rounded border-gray-300"> Exclude address-required numbers</label>
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="emergency_enabled" class="rounded border-gray-300"> Emergency-calling capable only</label>
        </div>
    </div>

    <div data-search-feedback class="hidden rounded-lg border px-4 py-3 text-sm"></div>
    <div data-search-results class="space-y-3"></div>
</div>

@push('scripts')
<script @cspNonce>
(() => {
    const container = document.querySelector('[data-sms-number-search]');
    if (!container) {
        return;
    }

    const searchButton = container.querySelector('[data-search-button]');
    const results = container.querySelector('[data-search-results]');
    const feedback = container.querySelector('[data-search-feedback]');
    const csrf = @json(csrf_token());
    const searchUrl = @json(route('addons.sms.numbers.search'));
    const purchaseUrl = @json(route('addons.sms.numbers.purchase'));

    const readPayload = () => ({
        country_iso: container.querySelector('[name="country_iso"]').value,
        number_type: container.querySelector('[name="number_type"]').value,
        search_term: container.querySelector('[name="search_term"]').value,
        match_mode: container.querySelector('[name="match_mode"]').value,
        voice_enabled: container.querySelector('[name="voice_enabled"]').checked,
        sms_enabled: true,
        mms_enabled: container.querySelector('[name="mms_enabled"]').checked,
        fax_enabled: container.querySelector('[name="fax_enabled"]').checked,
        exclude_beta: container.querySelector('[name="exclude_beta"]').checked,
        exclude_all_address_required: container.querySelector('[name="exclude_all_address_required"]').checked,
        emergency_enabled: container.querySelector('[name="emergency_enabled"]').checked,
        region: container.querySelector('[name="region"]').value,
        locality: container.querySelector('[name="locality"]').value,
        postal_code: container.querySelector('[name="postal_code"]').value,
    });

    const showFeedback = (message, tone = 'info') => {
        feedback.classList.remove('hidden', 'border-emerald-200', 'bg-emerald-50', 'text-emerald-700', 'border-rose-200', 'bg-rose-50', 'text-rose-700');
        feedback.classList.add(tone === 'error' ? 'border-rose-200' : 'border-emerald-200');
        feedback.classList.add(tone === 'error' ? 'bg-rose-50' : 'bg-emerald-50');
        feedback.classList.add(tone === 'error' ? 'text-rose-700' : 'text-emerald-700');
        feedback.textContent = message;
    };

    const renderResults = (items, payload) => {
        if (!Array.isArray(items) || items.length === 0) {
            results.innerHTML = '<div class="rounded-lg border border-dashed border-gray-300 p-4 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-300">No numbers matched the current filters.</div>';
            return;
        }

        results.innerHTML = items.map((item) => {
            const capabilities = [];
            if (item.capabilities?.sms) capabilities.push('SMS');
            if (item.capabilities?.voice) capabilities.push('Voice');
            if (item.capabilities?.mms) capabilities.push('MMS');
            if (item.capabilities?.fax) capabilities.push('Fax');

            return `
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <p class="font-medium text-gray-900 dark:text-white">${item.phone_number}</p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">${item.locality || item.region || 'No locality metadata'}${capabilities.length ? ' - ' + capabilities.join(', ') : ''}</p>
                        </div>
                        <form method="POST" action="${purchaseUrl}">
                            <input type="hidden" name="_token" value="${csrf}">
                            <input type="hidden" name="country_iso" value="${payload.country_iso}">
                            <input type="hidden" name="number_type" value="${payload.number_type}">
                            <input type="hidden" name="phone_number" value="${item.phone_number}">
                            <button type="submit" class="inline-flex items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white transition-colors hover:bg-primary-700">Select number</button>
                        </form>
                    </div>
                </div>`;
        }).join('');
    };

    searchButton.addEventListener('click', async () => {
        searchButton.disabled = true;
        searchButton.textContent = 'Searching...';
        results.innerHTML = '';
        feedback.classList.add('hidden');

        const payload = readPayload();

        try {
            const response = await fetch(searchUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify(payload),
            });

            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.message || 'Number search failed.');
            }

            showFeedback('Search completed. Select a number to start provisioning.');
            renderResults(data.data || [], payload);
        } catch (error) {
            showFeedback(error.message || 'Number search failed.', 'error');
            results.innerHTML = '';
        } finally {
            searchButton.disabled = false;
            searchButton.textContent = 'Search';
        }
    });
})();
</script>
@endpush
