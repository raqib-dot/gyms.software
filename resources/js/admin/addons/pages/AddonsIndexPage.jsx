import React, { useMemo, useState } from 'react';
import { CheckCircle2, Plus, Search, SlidersHorizontal } from 'lucide-react';
import AddonCheckoutPreview from '../components/AddonCheckoutPreview';
import AddonEligibilityPanel from '../components/AddonEligibilityPanel';
import AddonPopularBundlesPanel from '../components/AddonPopularBundlesPanel';
import AddonRecentStripeEvents from '../components/AddonRecentStripeEvents';
import AddonStickySaveBar from '../components/AddonStickySaveBar';
import AddonStripeStatusPanel from '../components/AddonStripeStatusPanel';
import AddonSummaryCards from '../components/AddonSummaryCards';
import AddonTable from '../components/AddonTable';
import {
    buildAddonUpdatePayload,
    cloneAddons,
    gbpInputToPence,
    getDirtyKeys,
    mergeServerErrors,
    normalizeServerAddons,
    penceToGbpInput,
} from '../lib/addonPayload';

function ToastNotice({ toast, onDismiss }) {
    if (!toast) {
        return null;
    }

    return (
        <div className={`adm-addons-toast tone-${toast.tone || 'info'}`} role="status">
            <span>{toast.message}</span>
            <button type="button" onClick={onDismiss} aria-label="Dismiss notification">x</button>
        </div>
    );
}

function HeaderActions({ routes, createUrl, features }) {
    return (
        <div className="adm-addons-header-actions">
            <a className="adm-addons-stripe-pill" href={routes?.billing || '/admin/settings?tab=billing'}>
                <strong>Stripe</strong>
                <span><CheckCircle2 size={12} aria-hidden="true" /> Settings</span>
            </a>
            <a className="adm-addons-button is-primary" href={createUrl || routes?.create || '/admin/addons/create'}>
                <Plus size={16} aria-hidden="true" />
                <span>Create Add-on</span>
            </a>
            <button
                type="button"
                className="adm-addons-button"
                disabled={!features?.canSyncStripe}
                title={features?.canSyncStripe ? 'Sync Stripe' : 'Stripe sync endpoint not available yet.'}
            >
                <SlidersHorizontal size={16} aria-hidden="true" />
                <span>Sync Stripe</span>
            </button>
        </div>
    );
}

function TableToolbar({ search, category, categories, onSearchChange, onCategoryChange }) {
    return (
        <div className="adm-addons-table-toolbar">
            <div>
                <h2>Add-ons <span>({categories.total})</span></h2>
                <p>Set the Stripe price and monthly amount for each add-on.</p>
            </div>
            <div className="adm-addons-table-controls">
                <label className="adm-addons-select">
                    <select value={category} onChange={(event) => onCategoryChange(event.target.value)} aria-label="Filter add-ons by category">
                        <option value="">All Categories</option>
                        {categories.items.map((item) => <option value={item} key={item}>{item}</option>)}
                    </select>
                </label>
                <label className="adm-addons-search">
                    <Search size={17} aria-hidden="true" />
                    <input
                        type="search"
                        value={search}
                        onChange={(event) => onSearchChange(event.target.value)}
                        placeholder="Search add-ons..."
                    />
                </label>
            </div>
        </div>
    );
}

export default function AddonsIndexPage({ payload = {} }) {
    const initialAddons = useMemo(
        () => normalizeServerAddons(payload.addons, payload.validationErrors),
        [payload.addons, payload.validationErrors],
    );
    const [addons, setAddons] = useState(() => cloneAddons(initialAddons));
    const [savedAddons, setSavedAddons] = useState(() => cloneAddons(initialAddons));
    const [selectedAddonKey, setSelectedAddonKey] = useState(() => initialAddons[0]?.key || '');
    const [search, setSearch] = useState('');
    const [category, setCategory] = useState('');
    const [saving, setSaving] = useState(false);
    const [deletingKey, setDeletingKey] = useState('');
    const [toast, setToast] = useState(() => {
        if (payload.meta?.success) {
            return { tone: 'success', message: payload.meta.success };
        }

        return payload.meta?.error ? { tone: 'error', message: payload.meta.error } : null;
    });
    const [lastSavedLabel, setLastSavedLabel] = useState(payload.meta?.lastSavedLabel || 'Last saved just now');

    const savedAddonsByKey = useMemo(() => new Map(savedAddons.map((addon) => [addon.key, addon])), [savedAddons]);
    const dirtyKeys = useMemo(() => getDirtyKeys(addons, savedAddons), [addons, savedAddons]);
    const categories = useMemo(() => {
        const items = Array.from(new Set(addons.map((addon) => addon.category).filter(Boolean))).sort();

        return { items, total: addons.length };
    }, [addons]);
    const filteredAddons = useMemo(() => {
        const needle = search.trim().toLowerCase();

        return addons.filter((addon) => {
            const matchesCategory = category === '' || addon.category === category;
            const haystack = `${addon.name} ${addon.description} ${addon.key} ${addon.category}`.toLowerCase();

            return matchesCategory && (needle === '' || haystack.includes(needle));
        });
    }, [addons, category, search]);
    const selectedAddon = addons.find((addon) => addon.key === selectedAddonKey) || addons[0] || null;

    const updateAddon = (key, patch) => {
        setAddons((current) => current.map((addon) => (addon.key === key ? { ...addon, ...patch } : addon)));
    };

    const handleStripeChange = (key, value) => {
        updateAddon(key, { stripe_price_id: value, errors: {} });
    };

    const handleAnnualStripeChange = (key, value) => {
        updateAddon(key, { annual_stripe_price_id: value, errors: {} });
    };

    const handleAmountChange = (key, value) => {
        const amountPence = gbpInputToPence(value);
        updateAddon(key, {
            amount_gbp_input: value.replace(/[^\d.]/g, ''),
            amount_pence: amountPence,
            amount_gbp_display: penceToGbpInput(amountPence),
            errors: {},
        });
    };

    const handleAnnualAmountChange = (key, value) => {
        const cleaned = value.replace(/[^\d.]/g, '');
        updateAddon(key, {
            annual_amount_input: cleaned,
            annual_amount_pence: cleaned === '' ? null : gbpInputToPence(cleaned),
            errors: {},
        });
    };

    const handleResetRow = (key) => {
        const savedAddon = savedAddonsByKey.get(key);
        if (savedAddon) {
            updateAddon(key, cloneAddons([savedAddon])[0]);
        }
    };

    const handleResetAll = () => {
        setAddons(cloneAddons(savedAddons));
        setToast({ tone: 'info', message: 'Local changes were reset.' });
    };

    const handleCopy = async (addon) => {
        if (!addon.stripe_price_id) {
            return;
        }

        try {
            await globalThis.navigator?.clipboard?.writeText(addon.stripe_price_id);
            setToast({ tone: 'success', message: `${addon.name} Stripe Price ID copied.` });
        } catch (error) {
            setToast({ tone: 'error', message: 'Clipboard copy is not available in this browser.' });
        }
    };

    const handleDelete = async (addon) => {
        if (!addon?.deleteUrl || addon.is_system || deletingKey) {
            return;
        }

        const confirmed = globalThis.confirm?.(
            `Delete ${addon.name}? Gyms will no longer be able to add it.`,
        );
        if (!confirmed) {
            return;
        }

        setDeletingKey(addon.key);
        setToast(null);

        const body = new URLSearchParams();
        body.set('_token', payload.csrfToken || '');
        body.set('_method', 'DELETE');

        try {
            const response = await fetch(addon.deleteUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-TOKEN': payload.csrfToken || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok || data.success === false) {
                setToast({ tone: 'error', message: data.message || 'Unable to delete this add-on.' });
                return;
            }

            const normalized = normalizeServerAddons(data.addons || []);
            setAddons(cloneAddons(normalized));
            setSavedAddons(cloneAddons(normalized));
            setToast({ tone: 'success', message: data.message || `${addon.name} deleted.` });
        } catch (error) {
            setToast({ tone: 'error', message: error.message || 'Network error while deleting the add-on.' });
        } finally {
            setDeletingKey('');
        }
    };

    const handleSave = async () => {
        if (saving || dirtyKeys.length === 0) {
            return;
        }

        setSaving(true);
        setToast(null);

        const body = new URLSearchParams();
        body.set('_token', payload.csrfToken || '');
        body.set('_method', payload.method || 'PUT');
        Object.entries(buildAddonUpdatePayload(addons)).forEach(([name, value]) => {
            body.set(name, String(value));
        });

        try {
            const response = await fetch(payload.updateUrl || payload.routes?.update || '/admin/addons', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
                    'X-CSRF-TOKEN': payload.csrfToken || '',
                },
                body,
            });
            const data = await response.json().catch(() => ({}));

            if (response.status === 422) {
                setAddons((current) => mergeServerErrors(current, data.errors || {}));
                setToast({ tone: 'error', message: 'Please check the highlighted add-on settings.' });
                return;
            }

            if (!response.ok || data.success === false) {
                throw new Error(data.message || 'Save failed');
            }

            const normalized = normalizeServerAddons(data.addons || addons);
            setAddons(cloneAddons(normalized));
            setSavedAddons(cloneAddons(normalized));
            setLastSavedLabel('Saved just now');
            setToast({ tone: 'success', message: data.message || 'Package add-on settings saved.' });
        } catch (error) {
            setToast({ tone: 'error', message: error.message || 'Network error while saving add-ons.' });
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="admin-addons-react">
            <header className="adm-addons-page-header">
                <div>
                    <div className="adm-addons-title-row">
                        <h1>{payload.meta?.title || 'Package Add-ons'}</h1>
                        <span>{payload.meta?.count ?? addons.length}</span>
                    </div>
                    <p>{payload.meta?.subtitle || 'Manage package add-ons.'}</p>
                </div>
                <HeaderActions routes={payload.routes} createUrl={payload.createUrl} features={payload.features} />
            </header>

            {payload.meta?.hasErrors ? (
                <div className="adm-addons-alert">Please check the highlighted add-on settings.</div>
            ) : null}

            <AddonSummaryCards addons={addons} stats={payload.stats} />

            <main className="adm-addons-main">
                <section className="adm-addons-primary">
                    <TableToolbar
                        search={search}
                        category={category}
                        categories={categories}
                        onSearchChange={setSearch}
                        onCategoryChange={setCategory}
                    />
                    <AddonTable
                        addons={filteredAddons}
                        savedAddonsByKey={savedAddonsByKey}
                        selectedAddonKey={selectedAddonKey}
                        dirtyKeys={dirtyKeys}
                        onSelectAddon={setSelectedAddonKey}
                        onStripeChange={handleStripeChange}
                        onAnnualStripeChange={handleAnnualStripeChange}
                        onAmountChange={handleAmountChange}
                        onAnnualAmountChange={handleAnnualAmountChange}
                        onCopy={handleCopy}
                        onResetRow={handleResetRow}
                        onDelete={handleDelete}
                        deletingKey={deletingKey}
                    />
                </section>
                <aside className="adm-addons-side-rail" aria-label="Add-on insights">
                    <AddonStripeStatusPanel stripeStatus={payload.stripeStatus} addons={addons} features={payload.features} />
                    <AddonPopularBundlesPanel bundles={payload.sideRail?.bundles || []} />
                    <AddonCheckoutPreview selectedAddon={selectedAddon} />
                    <AddonEligibilityPanel rules={payload.sideRail?.eligibilityRules || []} features={payload.features} selectedAddon={selectedAddon} />
                    <AddonRecentStripeEvents events={payload.sideRail?.events || []} />
                </aside>
            </main>

            <AddonStickySaveBar
                dirtyCount={dirtyKeys.length}
                saving={saving}
                lastSavedLabel={lastSavedLabel}
                onSave={handleSave}
                onReset={handleResetAll}
            />
            <ToastNotice toast={toast} onDismiss={() => setToast(null)} />
        </div>
    );
}
