import { useEffect, useRef, useState } from 'react';

export default function usePricingCurrency(initialPayload) {
    const [payload, setPayload] = useState(initialPayload);
    const [pendingCurrency, setPendingCurrency] = useState(null);
    const [failed, setFailed] = useState(false);
    const request = useRef(null);

    useEffect(() => () => request.current?.abort(), []);

    async function changeCurrency(event, currency) {
        // Preserve open-in-new-tab/window and the ordinary no-JavaScript links.
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (pendingCurrency === currency.code) return;

        const hadPendingRequest = request.current !== null;
        request.current?.abort();
        request.current = null;
        setFailed(false);
        setPendingCurrency(null);
        if (currency.selected && !hadPendingRequest && !failed) return;

        const controller = new AbortController();
        request.current = controller;
        setPendingCurrency(currency.code);
        const url = new URL(window.location.href);
        url.searchParams.set('currency', currency.code);

        try {
            // Reuse the server's resolved catalogue, add-ons and localized copy.
            // Parse only the inert JSON; never insert or execute the fetched HTML.
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            if (!response.ok) throw new Error('Unable to load pricing.');
            const pricingDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = JSON.parse(pricingDocument.getElementById('marketing-pricing-props')?.textContent || 'null');
            if (!next?.copy || !next.signup || !next.urls
                || !['plans', 'rows', 'addons', 'faqs', 'currencies'].every(key => Array.isArray(next[key]))) {
                throw new Error('Invalid pricing response.');
            }
            const selected = next.currencies.find(option => option.selected);
            if (!selected?.code) throw new Error('Missing pricing currency.');
            if (controller.signal.aborted || request.current !== controller) return;

            // The server may resolve to the catalogue's supported/locked currency.
            url.searchParams.set('currency', selected.code);
            window.history.replaceState(window.history.state, '', url);
            // The language selectors belong to the Blade shell outside React.
            document.querySelectorAll('[data-language-navigation] [data-locale-url]').forEach(option => {
                const languageUrl = new URL(option.dataset.localeUrl, window.location.origin);
                languageUrl.searchParams.set('currency', selected.code);
                option.dataset.localeUrl = languageUrl.href;
            });
            setPayload(next);
        } catch {
            if (!controller.signal.aborted && request.current === controller) setFailed(true);
        } finally {
            if (request.current === controller) {
                request.current = null;
                setPendingCurrency(null);
            }
        }
    }

    return { payload, pendingCurrency, failed, changeCurrency };
}
