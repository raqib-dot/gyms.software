// @ts-check
import { getJson, postJson } from '../../services/api.js';

let searchTimer = null;
// Separate debounce for the quick-add duplicate sniffer so it doesn't
// race the modal's main search timer.
let duplicateTimer = null;

export function createCustomerSlice(set, get, _store) {
    return {
        open: false,
        search: '',
        results: [],
        searching: false,
        searchError: null,
        quick: { name: '', phone: '', email: '' },
        quickBusy: false,
        quickError: null,
        // Live duplicate-detection state for the quick-add form. Populated
        // as the cashier types phone / email / name so they see "this
        // member already exists" BEFORE clicking Save, not as a surprise
        // toast after. The backend match-by-phone is still the
        // authoritative dedup; this is just the visual nudge.
        quickDuplicates: [],
        quickDuplicatesLoading: false,
        quickDuplicatesQuery: '',
        detail: null,           // { id, name, phone, email, recent_orders, popular_items, ... }
        detailLoading: false,
        // Members who must not pay for their plan at the till, by member id:
        // { membership_plan_id, message }. Their Direct Debit or saved card
        // takes the next payment. Filled by loadDetail and read by checkout
        // before it opens payment. Kept apart from `detail` because closing
        // the member card clears that, and the sale carries on afterwards.
        tillPaymentRefusals: {},

        openModal() {
            set((s) => {
                s.customer.open = true;
                s.customer.searchError = null;
                s.customer.quickError = null;
                s.ui.openModals = Array.from(new Set([...s.ui.openModals, 'customer']));
            });
            // Auto-load recent members so the cashier sees tappable tiles
            // without typing. Critical UX for touch-screen registers, where a
            // member who was just in should be 1 tap away.
            try { get().customer.loadRecent(); } catch (_e) { /* ignore */ }
        },

        closeModal() {
            if (duplicateTimer) { clearTimeout(duplicateTimer); duplicateTimer = null; }
            set((s) => {
                s.customer.open = false;
                s.customer.results = [];
                s.customer.scanQrError = null;
                s.customer.quickDuplicates = [];
                s.customer.quickDuplicatesLoading = false;
                s.customer.quickDuplicatesQuery = '';
                s.ui.openModals = s.ui.openModals.filter((m) => m !== 'customer');
            });
        },

        // True when the visible result list came from the "recent members"
        // endpoint rather than a search term. Lets the UI label the section
        // ("Recent members" vs "Search results") and avoid showing an
        // empty-state for a touch tile list the cashier never typed against.
        resultsMode: 'empty',         // 'empty' | 'recent' | 'search'

        setSearch(value) {
            const term = String(value || '');
            set((s) => {
                s.customer.search = term;
            });
            const registerId = get().bootstrap.config?.registerId;
            if (searchTimer) clearTimeout(searchTimer);
            if (!registerId) return;
            if (term.trim().length < 2) {
                // Term cleared (or too short) — go back to recent members
                // instead of an empty list so the modal stays useful on a
                // touch screen.
                set((s) => { s.customer.results = []; s.customer.searching = false; });
                if (term.trim().length === 0) {
                    get().customer.loadRecent();
                }
                return;
            }
            searchTimer = setTimeout(async () => {
                set((s) => { s.customer.searching = true; s.customer.searchError = null; });
                try {
                    const res = await getJson(`/pos/register/${registerId}/customers/search?q=${encodeURIComponent(term)}`);
                    set((s) => {
                        s.customer.results = Array.isArray(res?.results) ? res.results : [];
                        s.customer.resultsMode = 'search';
                        s.customer.searching = false;
                    });
                } catch (err) {
                    set((s) => {
                        s.customer.searching = false;
                        s.customer.searchError = err?.message || 'Search failed.';
                    });
                }
            }, 300);
        },

        /**
         * Hydrate the results list with members who bought recently so the
         * cashier can tap a regular without typing. Used on modal open and
         * whenever the search input clears. Falls back silently — if the
         * endpoint isn't reachable (offline, server hiccup) the modal still
         * works for typing-based search.
         */
        async loadRecent() {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            set((s) => { s.customer.searching = true; s.customer.searchError = null; });
            try {
                const res = await getJson(`/pos/register/${registerId}/customers/search?recent=1`);
                set((s) => {
                    s.customer.results = Array.isArray(res?.results) ? res.results : [];
                    s.customer.resultsMode = 'recent';
                    s.customer.searching = false;
                });
            } catch (_e) {
                set((s) => {
                    s.customer.results = [];
                    s.customer.resultsMode = 'empty';
                    s.customer.searching = false;
                });
            }
        },

        select(customer) {
            get().cart.setCustomer(customer);
            get().customer.closeModal();
            get().ui.toast('info', `Attached ${customer.name}.`, 2500);

            // Seed customer.detail synchronously from the search-result row
            // so the attached-member card has a name, phone and email to
            // show on the very next paint. loadDetail still runs to
            // back-fill recent_orders / popular_items for the history view.
            set((s) => {
                s.customer.detail = {
                    id: Number(customer?.id) || null,
                    name: customer?.name || customer?.display_name || '',
                    display_name: customer?.display_name || customer?.name || '',
                    phone: customer?.phone || customer?.primary_phone || '',
                    primary_phone: customer?.primary_phone || customer?.phone || '',
                    mobile_phone: customer?.mobile_phone || '',
                    email: customer?.email || customer?.primary_email || '',
                    primary_email: customer?.primary_email || customer?.email || '',
                };
            });

            // Pull the full detail payload (recent_orders, popular_items) so
            // the attached-member card has its history widget. Fire-and-
            // forget — the seed above already covers the first paint.
            const id = customer?.id;
            if (id) {
                get().customer.loadDetail(id);
            }
        },

        detailsBusy: false,
        detailsError: null,

        /**
         * Persist name + contact details straight onto the attached member
         * record (POST …/save-details). This is how the cashier corrects a
         * member's name, phone or email without leaving the sale.
         *
         * On success we reseed cart.customerSummary + customer.detail from
         * the server's payload, so the chip and the card show the corrected
         * details straight away.
         *
         * @param {{ name?: string, phone?: string, email?: string }} fields
         */
        async saveDetails(fields = {}) {
            const registerId = get().bootstrap.config?.registerId;
            const customerId = get().cart?.customerId;
            if (!registerId || !customerId) return;
            if (get().customer.detailsBusy) return;
            set((s) => { s.customer.detailsBusy = true; s.customer.detailsError = null; });
            try {
                const res = await postJson(
                    `/pos/register/${registerId}/customers/${customerId}/save-details`,
                    {
                        name: String(fields.name || '').slice(0, 191),
                        phone: String(fields.phone || '').slice(0, 64),
                        email: String(fields.email || '').slice(0, 191),
                    },
                );
                if (!res?.ok || !res.customer) {
                    throw new Error(res?.message || 'Save failed.');
                }
                const c = res.customer;
                // Re-attach so the cart's customerSummary picks up the new
                // name / phone, then reseed detail so the card matches.
                get().cart.setCustomer(c);
                set((s) => {
                    s.customer.detailsBusy = false;
                    s.customer.detail = {
                        id: Number(c.id) || null,
                        name: c.name || c.display_name || '',
                        display_name: c.display_name || c.name || '',
                        phone: c.phone || c.primary_phone || '',
                        primary_phone: c.primary_phone || c.phone || '',
                        mobile_phone: c.mobile_phone || '',
                        email: c.email || c.primary_email || '',
                        primary_email: c.primary_email || c.email || '',
                    };
                });
                get().ui.toast('success', `Saved ${c.name || 'member'} details.`, 2600);
            } catch (err) {
                set((s) => {
                    s.customer.detailsBusy = false;
                    s.customer.detailsError = err?.message || 'Could not save details.';
                });
                get().ui.toast('error', err?.message || 'Could not save details.', 4000);
            }
        },

        scanQrBusy: false,
        scanQrError: null,

        /**
         * Resolve a scanned member QR and attach that member to the sale.
         *
         * Returns `{ok, message}` so a caller that isn't rendering
         * `scanQrError` — the checkout screen's wedge-scan capture, which
         * shows no scan panel of its own — can surface the reason itself.
         */
        async scanQr(token) {
            const registerId = get().bootstrap.config?.registerId;
            const trimmed = String(token || '').trim();
            if (!registerId || trimmed === '') return { ok: false, message: 'Nothing scanned.' };

            set((s) => { s.customer.scanQrBusy = true; s.customer.scanQrError = null; });
            try {
                const res = await postJson(`/pos/register/${registerId}/customers/scan-qr`, { token: trimmed });
                if (!res?.ok || !res.customer) {
                    throw new Error(res?.message || 'That QR does not match a member.');
                }
                set((s) => { s.customer.scanQrBusy = false; });
                get().customer.select(res.customer);
                return { ok: true };
            } catch (err) {
                // OFFLINE: only the server can turn a scanned QR into a
                // member — the token is verified with APP_KEY, which the
                // browser must never hold — so a disconnected till cannot
                // say who this is. Say so plainly instead of showing a
                // transport error the cashier can do nothing with.
                //
                // `err.status` is set for any answer that reached us, so its
                // absence is a transport failure — the till is offline, or the
                // node is unreachable. A real 422 ("that QR is not a member")
                // means the wrong thing was scanned, not that we are offline.
                const offline = err?.status === undefined && !get().offline.online;
                if (offline) {
                    const message = 'Offline — the till cannot look up that QR. Find the member by name instead.';
                    set((s) => {
                        s.customer.scanQrBusy = false;
                        s.customer.scanQrError = message;
                    });

                    return { ok: false, message };
                }

                const message = err?.message || 'Scan failed.';
                set((s) => {
                    s.customer.scanQrBusy = false;
                    s.customer.scanQrError = message;
                });
                return { ok: false, message };
            }
        },

        async loadDetail(customerId) {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId || !customerId) return;
            set((s) => { s.customer.detailLoading = true; });
            try {
                const res = await getJson(`/pos/register/${registerId}/customers/${customerId}/detail`);
                const customerDetail = res?.customer || null;
                const refusal = customerDetail?.till_payment_refusal;
                set((s) => {
                    s.customer.detail = customerDetail;
                    s.customer.detailLoading = false;
                    if (!customerDetail) return;
                    // The server's latest word on this member replaces the
                    // last one, so a cancelled Direct Debit stops blocking.
                    if (refusal?.message && refusal.membership_plan_id != null) {
                        s.customer.tillPaymentRefusals[String(customerId)] = {
                            membership_plan_id: Number(refusal.membership_plan_id),
                            message: String(refusal.message),
                        };
                    } else {
                        delete s.customer.tillPaymentRefusals[String(customerId)];
                    }
                });
            } catch (_e) {
                set((s) => { s.customer.detailLoading = false; });
            }
        },

        clearDetail() {
            set((s) => { s.customer.detail = null; });
        },

        reorderBusy: false,
        reorderError: null,
        lastReorderSaleId: null,

        /**
         * Fetch a past sale, drop the current cart, and rebuild it from the
         * past sale's items. Triggered by the "Buy again" button on each
         * past-sale card in CustomerModal.
         *
         * UX guarantees:
         *  - Single in-flight rebuild at a time (button disables itself).
         *  - On success, the cart drawer auto-opens so the cashier sees the
         *    rebuilt sale; toast confirms what happened, including any
         *    items that were dropped because the product was deleted.
         *  - Failures don't touch the cart — current state is preserved
         *    and the modal shows the error inline.
         */
        async reorderFromSale(saleId) {
            const registerId = get().bootstrap.config?.registerId;
            const id = Number(saleId);
            if (!registerId || !id) return;
            if (get().customer.reorderBusy) return;
            set((s) => { s.customer.reorderBusy = true; s.customer.reorderError = null; });
            try {
                const res = await postJson(`/pos/register/${registerId}/sales/${id}/reorder`, {});
                if (!res?.ok || !res.reorder) {
                    throw new Error(res?.message || 'Reorder failed.');
                }
                get().cart.replaceFromReorder(res.reorder);
                set((s) => {
                    s.customer.reorderBusy = false;
                    s.customer.lastReorderSaleId = id;
                });
                get().customer.closeModal();
                const dropped = Number(res.reorder.dropped_count || 0);
                const count = Number(res.reorder.item_count || 0);
                const msg = dropped > 0
                    ? `Loaded ${count} item${count === 1 ? '' : 's'} — ${dropped} skipped (product removed).`
                    : `Loaded ${count} item${count === 1 ? '' : 's'} from sale #${id}.`;
                get().ui.toast(dropped > 0 ? 'warning' : 'success', msg, 4000);
            } catch (err) {
                set((s) => {
                    s.customer.reorderBusy = false;
                    s.customer.reorderError = err?.message || 'Reorder failed.';
                });
                get().ui.toast('error', err?.message || 'Reorder failed.', 4000);
            }
        },

        clearSelection() {
            get().cart.setCustomer(null);
            get().ui.toast('info', 'Member removed from this sale.', 2000);
        },

        setQuickField(field, value) {
            set((s) => {
                if (field in s.customer.quick) {
                    s.customer.quick[field] = String(value || '');
                }
            });
            // Phone / email / name are the identifying fields — a typed
            // change in any of them triggers a debounced duplicate sniff
            // so the cashier sees "John Smith already exists — use this
            // record?" before the new-customer button gets a chance.
            if (field === 'phone' || field === 'email' || field === 'name') {
                get().customer.lookupQuickAddDuplicates();
            }
        },

        /**
         * Debounced look-up against the search endpoint using whichever
         * identifying field the cashier filled in most recently. Phone is
         * the best disambiguator (server normalises across formats), then
         * email, then name. Results land in `quickDuplicates` for the
         * modal to render a "use existing" banner. Idempotent — same
         * query won't re-fetch.
         */
        lookupQuickAddDuplicates() {
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            const { quick } = get().customer;

            // Pick the most specific term — phone > email > name. Need at
            // least 4 chars on phone (avoids matching every "07" customer),
            // an "@" on email, 3 chars on name.
            const phone = String(quick.phone || '').trim();
            const email = String(quick.email || '').trim();
            const name = String(quick.name || '').trim();
            let term = '';
            if (phone.replace(/\D+/g, '').length >= 4) term = phone;
            else if (email.includes('@') && email.length >= 5) term = email;
            else if (name.length >= 3) term = name;

            if (!term) {
                set((s) => {
                    s.customer.quickDuplicates = [];
                    s.customer.quickDuplicatesLoading = false;
                    s.customer.quickDuplicatesQuery = '';
                });
                return;
            }

            // Dedupe: if we already have results for this term, skip the
            // round-trip. Lets a cashier tab between fields without
            // burning requests.
            if (term === get().customer.quickDuplicatesQuery) return;

            if (duplicateTimer) clearTimeout(duplicateTimer);
            duplicateTimer = setTimeout(async () => {
                set((s) => {
                    s.customer.quickDuplicatesLoading = true;
                    s.customer.quickDuplicatesQuery = term;
                });
                try {
                    const res = await getJson(`/pos/register/${registerId}/customers/search?q=${encodeURIComponent(term)}`);
                    set((s) => {
                        // Cap at 3 — banner is a quick "is this them?" not
                        // a full result list. The main Search section
                        // already covers the long tail.
                        s.customer.quickDuplicates = Array.isArray(res?.results) ? res.results.slice(0, 3) : [];
                        s.customer.quickDuplicatesLoading = false;
                    });
                } catch (_e) {
                    set((s) => {
                        s.customer.quickDuplicates = [];
                        s.customer.quickDuplicatesLoading = false;
                    });
                }
            }, 350);
        },

        clearQuickDuplicates() {
            if (duplicateTimer) { clearTimeout(duplicateTimer); duplicateTimer = null; }
            set((s) => {
                s.customer.quickDuplicates = [];
                s.customer.quickDuplicatesLoading = false;
                s.customer.quickDuplicatesQuery = '';
            });
        },

        async submitQuickCreate() {
            const { quick } = get().customer;
            const registerId = get().bootstrap.config?.registerId;
            if (!registerId) return;
            if (!quick.name || quick.name.trim().length === 0) {
                set((s) => { s.customer.quickError = 'Name is required.'; });
                return;
            }
            set((s) => { s.customer.quickBusy = true; s.customer.quickError = null; });
            try {
                const res = await postJson(`/pos/register/${registerId}/customers/quick-create`, quick);
                if (res?.customer) {
                    get().cart.setCustomer(res.customer);
                    // Seed customer.detail directly from the response so the
                    // attached-member card shows the record we just created
                    // without waiting for a separate loadDetail round-trip.
                    set((s) => {
                        s.customer.detail = {
                            id: Number(res.customer.id) || null,
                            name: res.customer.name,
                            display_name: res.customer.display_name || res.customer.name,
                            phone: res.customer.phone || res.customer.primary_phone || '',
                            primary_phone: res.customer.primary_phone || res.customer.phone || '',
                            mobile_phone: res.customer.mobile_phone || '',
                            email: res.customer.email || res.customer.primary_email || '',
                            primary_email: res.customer.primary_email || res.customer.email || '',
                        };
                        s.customer.quickBusy = false;
                        s.customer.quick = { name: '', phone: '', email: '' };
                        s.customer.quickDuplicates = [];
                        s.customer.quickDuplicatesLoading = false;
                        s.customer.quickDuplicatesQuery = '';
                    });
                    get().customer.closeModal();
                    // The record may be an existing member whose Direct Debit
                    // or saved card pays for their plan. Only the detail call
                    // says so, and the cart chip will not make it because the
                    // detail seeded above already carries this member's id.
                    get().customer.loadDetail(res.customer.id);
                    // Be explicit about what happened — the cashier should
                    // never wonder whether they just created a duplicate.
                    // "Matched" means we found an existing record and
                    // attached it instead of writing a second copy.
                    get().ui.toast(
                        res.matched_existing ? 'info' : 'success',
                        res.matched_existing
                            ? `${res.customer.name} already exists — attached that record instead of creating a second one.`
                            : `Created ${res.customer.name}.`,
                        res.matched_existing ? 4500 : 3000,
                    );
                }
            } catch (err) {
                set((s) => {
                    s.customer.quickBusy = false;
                    s.customer.quickError = err?.message || 'Could not create this member.';
                });
            }
        },
    };
}
