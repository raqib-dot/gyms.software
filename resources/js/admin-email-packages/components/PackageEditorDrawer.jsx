import React, { useEffect, useMemo, useState } from 'react';
import { FieldError, Spinner, Switch } from '../../admin-system-settings/components/ui.jsx';
import { Drawer, formatNumber } from './shared.jsx';

const EMPTY_FORM = {
    name: '',
    slug: '',
    description: '',
    quota_type: 'finite',
    monthly_email_limit: '5000',
    price: '0.00',
    currency: 'GBP',
    billing_period: 'monthly',
    status: 'draft',
    trial_days: '',
    is_default: false,
    display_order: '0',
    stripe_price_id: '',
};

const toForm = (row) => (row ? {
    name: row.name || '',
    slug: row.slug || '',
    description: row.description || '',
    quota_type: row.unlimited ? 'unlimited' : 'finite',
    monthly_email_limit: row.unlimited ? '' : String(row.monthlyEmailLimit ?? ''),
    price: String(row.price ?? '0.00'),
    currency: row.currency || 'GBP',
    billing_period: row.billingPeriod || 'monthly',
    status: row.status || 'draft',
    trial_days: row.trialDays ? String(row.trialDays) : '',
    is_default: Boolean(row.isDefault),
    display_order: String(row.displayOrder ?? 0),
    stripe_price_id: row.stripePriceId || '',
} : { ...EMPTY_FORM });

const slugify = (value) => value
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '')
    .slice(0, 64);

/**
 * Create / edit drawer. High-impact edits (price change or quota reduction
 * on a package with assigned gyms) are confirmed by the parent before the
 * request is sent.
 */
export default function PackageEditorDrawer({ open, row, errors, saving, onClose, onSubmit }) {
    const [form, setForm] = useState(() => toForm(row));
    const [initial, setInitial] = useState(() => toForm(row));
    const [slugTouched, setSlugTouched] = useState(Boolean(row));

    useEffect(() => {
        if (open) {
            const next = toForm(row);
            setForm(next);
            setInitial(next);
            setSlugTouched(Boolean(row));
        }
    }, [open, row]);

    const isDirty = useMemo(() => JSON.stringify(form) !== JSON.stringify(initial), [form, initial]);

    useEffect(() => {
        if (!open || !isDirty) return undefined;
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [open, isDirty]);

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    const requestClose = () => onClose(isDirty);

    const statusIsTrial = form.status === 'trial';

    return (
        <Drawer
            open={open}
            title={row ? `Edit ${row.name}` : 'Create Package'}
            subtitle={row
                ? `Assigned to ${formatNumber(row.assignedGyms)} gym${row.assignedGyms === 1 ? '' : 's'} right now`
                : 'New packages start as drafts until you activate them'}
            labelId="epk-editor-title"
            onClose={requestClose}
            footer={(
                <>
                    <button type="button" className="sys-button" onClick={requestClose}>Cancel</button>
                    <button
                        type="submit"
                        form="epk-editor-form"
                        className="sys-button sys-button-primary"
                        disabled={saving || !isDirty}
                    >
                        {saving ? <Spinner size={13} /> : null}
                        {row ? 'Save Changes' : 'Create Package'}
                    </button>
                </>
            )}
        >
            <form
                id="epk-editor-form"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!saving && isDirty) onSubmit(form, row);
                }}
            >
                <div className="epk-drawer-body" style={{ padding: 0 }}>
                    <section className="epk-form-section" aria-labelledby="epk-editor-details">
                        <h3 id="epk-editor-details">Package details</h3>
                        <div className="epk-field">
                            <label htmlFor="epk-field-name">Package name</label>
                            <input
                                id="epk-field-name"
                                type="text"
                                value={form.name}
                                maxLength={100}
                                required
                                aria-describedby="epk-field-name-error"
                                onChange={(event) => {
                                    set('name', event.target.value);
                                    if (!slugTouched) set('slug', slugify(event.target.value));
                                }}
                            />
                            <FieldError errors={errors} name="name" id="epk-field-name-error" />
                        </div>
                        <div className="epk-field">
                            <label htmlFor="epk-field-slug">Slug</label>
                            <input
                                id="epk-field-slug"
                                type="text"
                                value={form.slug}
                                maxLength={64}
                                required
                                pattern="[a-z0-9][a-z0-9\-]*"
                                aria-describedby="epk-field-slug-hint epk-field-slug-error"
                                onChange={(event) => {
                                    setSlugTouched(true);
                                    set('slug', slugify(event.target.value));
                                }}
                            />
                            <span className="epk-field-hint" id="epk-field-slug-hint">
                                Lowercase letters, numbers and dashes. Must be unique.
                            </span>
                            <FieldError errors={errors} name="slug" id="epk-field-slug-error" />
                        </div>
                        <div className="epk-field">
                            <label htmlFor="epk-field-description">Short description</label>
                            <input
                                id="epk-field-description"
                                type="text"
                                value={form.description}
                                maxLength={255}
                                placeholder="Shown under the package name"
                                aria-describedby="epk-field-description-error"
                                onChange={(event) => set('description', event.target.value)}
                            />
                            <FieldError errors={errors} name="description" id="epk-field-description-error" />
                        </div>
                    </section>

                    <section className="epk-form-section" aria-labelledby="epk-editor-quota">
                        <h3 id="epk-editor-quota">Monthly allowance</h3>
                        <div className="epk-field-grid">
                            <div className="epk-field">
                                <label htmlFor="epk-field-quota-type">Quota type</label>
                                <select
                                    id="epk-field-quota-type"
                                    value={form.quota_type}
                                    onChange={(event) => set('quota_type', event.target.value)}
                                >
                                    <option value="finite">Finite allowance</option>
                                    <option value="unlimited">Unlimited</option>
                                </select>
                            </div>
                            {form.quota_type === 'finite' ? (
                                <div className="epk-field">
                                    <label htmlFor="epk-field-limit">Emails per month</label>
                                    <input
                                        id="epk-field-limit"
                                        type="number"
                                        min={1}
                                        max={100000000}
                                        value={form.monthly_email_limit}
                                        required
                                        aria-describedby="epk-field-limit-error"
                                        onChange={(event) => set('monthly_email_limit', event.target.value)}
                                    />
                                    <FieldError errors={errors} name="monthly_email_limit" id="epk-field-limit-error" />
                                </div>
                            ) : (
                                <div className="epk-field">
                                    <label>Allowance</label>
                                    <span className="epk-field-hint">
                                        No monthly cap is enforced for assigned gyms.
                                    </span>
                                </div>
                            )}
                        </div>
                    </section>

                    <section className="epk-form-section" aria-labelledby="epk-editor-pricing">
                        <h3 id="epk-editor-pricing">Pricing</h3>
                        <div className="epk-field-grid">
                            <div className="epk-field">
                                <label htmlFor="epk-field-price">Price</label>
                                <input
                                    id="epk-field-price"
                                    type="number"
                                    min={0}
                                    step="0.01"
                                    value={form.price}
                                    required
                                    aria-describedby="epk-field-price-error"
                                    onChange={(event) => set('price', event.target.value)}
                                />
                                <FieldError errors={errors} name="price" id="epk-field-price-error" />
                            </div>
                            <div className="epk-field">
                                <label htmlFor="epk-field-currency">Currency</label>
                                <select
                                    id="epk-field-currency"
                                    value={form.currency}
                                    onChange={(event) => set('currency', event.target.value)}
                                >
                                    {['GBP', 'USD', 'EUR', 'AUD', 'CAD'].map((code) => (
                                        <option key={code} value={code}>{code}</option>
                                    ))}
                                </select>
                                <FieldError errors={errors} name="currency" id="epk-field-currency-error" />
                            </div>
                        </div>
                        <div className="epk-field-grid">
                            <div className="epk-field">
                                <label htmlFor="epk-field-billing">Billing period</label>
                                <select
                                    id="epk-field-billing"
                                    value={form.billing_period}
                                    onChange={(event) => set('billing_period', event.target.value)}
                                >
                                    <option value="monthly">Monthly</option>
                                    <option value="yearly">Yearly</option>
                                </select>
                            </div>
                            <div className="epk-field">
                                <label htmlFor="epk-field-stripe">Stripe price ID (optional)</label>
                                <input
                                    id="epk-field-stripe"
                                    type="text"
                                    value={form.stripe_price_id}
                                    placeholder="price_..."
                                    aria-describedby="epk-field-stripe-hint epk-field-stripe-error"
                                    onChange={(event) => set('stripe_price_id', event.target.value.trim())}
                                />
                                <span className="epk-field-hint" id="epk-field-stripe-hint">
                                    Reference only — billing itself runs through the platform Stripe setup.
                                </span>
                                <FieldError errors={errors} name="stripe_price_id" id="epk-field-stripe-error" />
                            </div>
                        </div>
                    </section>

                    <section className="epk-form-section" aria-labelledby="epk-editor-availability">
                        <h3 id="epk-editor-availability">Status &amp; availability</h3>
                        <div className="epk-field-grid">
                            <div className="epk-field">
                                <label htmlFor="epk-field-status">Status</label>
                                <select
                                    id="epk-field-status"
                                    value={form.status}
                                    aria-describedby="epk-field-status-error"
                                    onChange={(event) => set('status', event.target.value)}
                                >
                                    <option value="draft">Draft</option>
                                    <option value="active">Active</option>
                                    <option value="trial">Trial</option>
                                    <option value="inactive">Inactive</option>
                                </select>
                                <FieldError errors={errors} name="status" id="epk-field-status-error" />
                            </div>
                            <div className="epk-field">
                                <label htmlFor="epk-field-order">Display order</label>
                                <input
                                    id="epk-field-order"
                                    type="number"
                                    min={0}
                                    max={1000}
                                    value={form.display_order}
                                    onChange={(event) => set('display_order', event.target.value)}
                                />
                            </div>
                        </div>
                        {statusIsTrial ? (
                            <div className="epk-field">
                                <label htmlFor="epk-field-trial-days">Trial length (days)</label>
                                <input
                                    id="epk-field-trial-days"
                                    type="number"
                                    min={1}
                                    max={365}
                                    value={form.trial_days}
                                    required
                                    aria-describedby="epk-field-trial-hint epk-field-trial-error"
                                    onChange={(event) => set('trial_days', event.target.value)}
                                />
                                <span className="epk-field-hint" id="epk-field-trial-hint">
                                    Trial assignments expire automatically after this many days.
                                </span>
                                <FieldError errors={errors} name="trial_days" id="epk-field-trial-error" />
                            </div>
                        ) : null}
                        <div className="epk-switch-row">
                            <div>
                                <strong id="epk-field-default-label">Default package</strong>
                                <span id="epk-field-default-hint">
                                    Pre-selected when assigning a gym. Only one active package can be the default.
                                </span>
                            </div>
                            <Switch
                                checked={form.is_default}
                                disabled={form.status !== 'active'}
                                labelledBy="epk-field-default-label"
                                describedBy="epk-field-default-hint"
                                onChange={(checked) => set('is_default', checked)}
                            />
                        </div>
                    </section>
                </div>
            </form>
        </Drawer>
    );
}
