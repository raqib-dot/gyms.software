import React, { useMemo, useRef, useState } from 'react';
import { ArrowLeft, Image as ImageIcon, Trash2, Upload } from 'lucide-react';
import { Banner, Button, Card, Field, Select, TextArea, TextInput, Toggle } from '../pos-settings/components/bits';
import { csrfToken, send } from '../pos-settings/api';

const blankForm = () => ({
    name: '',
    description: '',
    sku: '',
    barcode: '',
    categoryId: null,
    price: '',
    costPrice: '',
    memberPrice: '',
    taxRate: '20',
    priceIncludesTax: true,
    eligibleForMemberDiscount: false,
    memberDiscountPercentage: '',
    tracksStock: false,
    stockQuantity: '0',
    lowStockThreshold: '5',
    allowBackorder: false,
    showOnPos: true,
    isActive: true,
    displayOrder: '0',
});

const formFromProduct = (product) => ({
    name: product.name ?? '',
    description: product.description ?? '',
    sku: product.sku ?? '',
    barcode: product.barcode ?? '',
    categoryId: product.categoryId ?? null,
    price: product.price ?? '',
    costPrice: product.costPrice ?? '',
    memberPrice: product.memberPrice ?? '',
    taxRate: product.taxRate ?? 20,
    priceIncludesTax: Boolean(product.priceIncludesTax),
    eligibleForMemberDiscount: Boolean(product.eligibleForMemberDiscount),
    memberDiscountPercentage: product.memberDiscountPercentage ?? '',
    tracksStock: Boolean(product.tracksStock),
    stockQuantity: product.stockQuantity ?? 0,
    lowStockThreshold: product.lowStockThreshold ?? 5,
    allowBackorder: Boolean(product.allowBackorder),
    showOnPos: Boolean(product.showOnPos),
    isActive: Boolean(product.isActive),
    displayOrder: product.displayOrder ?? 0,
});

const numberOrNull = (value) => (value === '' || value === null || value === undefined ? null : Number(value));

/**
 * One product.
 *
 * Stock is not edited here — it is counted, added to or corrected in the panel
 * below, so every change is written down with a reason against whoever made it.
 */
export default function ProductForm({ payload, onPayload, onToast }) {
    const product = payload.product;
    const [form, setForm] = useState(() => (product ? formFromProduct(product) : blankForm()));
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [fieldErrors, setFieldErrors] = useState({});

    const set = (key, value) => setForm((current) => ({ ...current, [key]: value }));

    const body = useMemo(() => ({
        name: form.name,
        description: form.description,
        sku: form.sku,
        barcode: form.barcode,
        product_category_id: form.categoryId ?? null,
        price: numberOrNull(form.price),
        cost_price: numberOrNull(form.costPrice),
        member_price: numberOrNull(form.memberPrice),
        tax_rate: numberOrNull(form.taxRate),
        price_includes_tax: form.priceIncludesTax,
        eligible_for_member_discount: form.eligibleForMemberDiscount,
        member_discount_percentage: numberOrNull(form.memberDiscountPercentage),
        track_inventory: form.tracksStock,
        stock_quantity: numberOrNull(form.stockQuantity) ?? 0,
        low_stock_threshold: numberOrNull(form.lowStockThreshold) ?? 5,
        allow_backorder: form.allowBackorder,
        show_on_pos: form.showOnPos,
        is_active: form.isActive,
        display_order: numberOrNull(form.displayOrder) ?? 0,
    }), [form]);

    const submit = async () => {
        setSaving(true);
        setError(null);
        setFieldErrors({});

        try {
            const response = await send(product ? payload.urls.update : payload.urls.store, { body });

            if (!product && response.redirect) {
                window.location.assign(response.redirect);
                return;
            }

            onToast('success', response.message ?? 'Product saved.');
        } catch (failure) {
            setError(failure.message);
            setFieldErrors(failure.fieldErrors ?? {});
        } finally {
            setSaving(false);
        }
    };

    const fieldError = (key) => {
        const messages = fieldErrors[key];

        return Array.isArray(messages) ? messages[0] : messages;
    };

    return (
        <>
            <header className="ps-head">
                <div>
                    <a className="pp-back" href={payload.urls.index}>
                        <ArrowLeft size={14} aria-hidden="true" />
                        <span>All products</span>
                    </a>
                    <h1 className="ps-title">{product ? product.name : 'New product'}</h1>
                    <p className="ps-sub">
                        {product
                            ? 'Changes show on the till the next time it loads its catalogue.'
                            : 'Anything you put on the till here shows up on the screen at the desk.'}
                    </p>
                </div>
                <Button variant="primary" busy={saving} onClick={submit}>
                    {product ? 'Save product' : 'Add product'}
                </Button>
            </header>

            {error && <Banner tone="error">{error}</Banner>}

            <div className="pp-form-grid">
                <div className="pp-form-main">
                    <Card title="What it is">
                        <div className="ps-grid">
                            <Field label="Name" htmlFor="pp-name" error={fieldError('name')} wide>
                                <TextInput id="pp-name" value={form.name} onChange={(value) => set('name', value)} maxLength={120} error={fieldError('name')} />
                            </Field>
                            <Field label="Category" htmlFor="pp-category" hint="Groups the buttons on the till.">
                                <Select
                                    id="pp-category"
                                    value={form.categoryId ?? ''}
                                    onChange={(value) => set('categoryId', value === '' ? null : Number(value))}
                                    placeholder="No category"
                                    options={payload.categories.map((category) => ({ value: category.id, label: category.name }))}
                                />
                            </Field>
                            <Field label="Order on the till" htmlFor="pp-order" hint="Lower numbers come first.">
                                <TextInput id="pp-order" type="number" min="0" value={form.displayOrder} onChange={(value) => set('displayOrder', value)} />
                            </Field>
                            <Field label="Product code" htmlFor="pp-sku" error={fieldError('sku')} hint="Left blank, one is made for you.">
                                <TextInput id="pp-sku" value={form.sku} onChange={(value) => set('sku', value)} maxLength={64} />
                            </Field>
                            <Field label="Barcode" htmlFor="pp-barcode" hint="Scan the packet into this box to fill it.">
                                <TextInput id="pp-barcode" value={form.barcode} onChange={(value) => set('barcode', value)} maxLength={64} />
                            </Field>
                            <Field label="Description" htmlFor="pp-desc" wide hint="Only staff see this.">
                                <TextArea id="pp-desc" value={form.description} onChange={(value) => set('description', value)} maxLength={2000} />
                            </Field>
                        </div>
                    </Card>

                    <Card title="Price" sub={`Money is in ${payload.gym.currency}.`}>
                        <div className="ps-grid">
                            <Field label="Price" htmlFor="pp-price" error={fieldError('price')}>
                                <TextInput id="pp-price" type="number" min="0" step="0.01" value={form.price} onChange={(value) => set('price', value)} error={fieldError('price')} />
                            </Field>
                            <Field label="Tax rate %" htmlFor="pp-tax" error={fieldError('tax_rate')} hint="Use 0 if there is no tax on it.">
                                <TextInput id="pp-tax" type="number" min="0" max="100" step="0.01" value={form.taxRate} onChange={(value) => set('taxRate', value)} />
                            </Field>
                            <Field label="What it cost you" htmlFor="pp-cost" hint="Optional. Only used for your own figures.">
                                <TextInput id="pp-cost" type="number" min="0" step="0.01" value={form.costPrice} onChange={(value) => set('costPrice', value)} />
                            </Field>
                            <Field label="Member price" htmlFor="pp-member-price" hint="Optional. Overrides any member discount.">
                                <TextInput id="pp-member-price" type="number" min="0" step="0.01" value={form.memberPrice} onChange={(value) => set('memberPrice', value)} />
                            </Field>
                        </div>

                        <Toggle
                            id="pp-inclusive"
                            checked={form.priceIncludesTax}
                            onChange={(value) => set('priceIncludesTax', value)}
                            label="The price already includes tax"
                            sub="This is the usual way to price a shop item."
                        />
                        <Toggle
                            id="pp-member-discount"
                            checked={form.eligibleForMemberDiscount}
                            onChange={(value) => set('eligibleForMemberDiscount', value)}
                            label="Members get money off this"
                            sub="Uses the member price above, or the discount below."
                        />
                        {form.eligibleForMemberDiscount && (
                            <Field label="Member discount %" htmlFor="pp-member-pct" error={fieldError('member_discount_percentage')}>
                                <TextInput
                                    id="pp-member-pct"
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.01"
                                    value={form.memberDiscountPercentage}
                                    onChange={(value) => set('memberDiscountPercentage', value)}
                                />
                            </Field>
                        )}
                    </Card>

                    <Card title="Stock" sub="Counting stock is optional — a coffee from the machine does not need it.">
                        <Toggle
                            id="pp-track"
                            checked={form.tracksStock}
                            onChange={(value) => set('tracksStock', value)}
                            label="Count how many are left"
                            sub="Every sale takes one off, and the till warns when it is running low."
                        />
                        {form.tracksStock && (
                            <div className="ps-grid">
                                {!product && (
                                    <Field label="How many now" htmlFor="pp-stock" hint="The count you are starting with.">
                                        <TextInput id="pp-stock" type="number" min="0" value={form.stockQuantity} onChange={(value) => set('stockQuantity', value)} />
                                    </Field>
                                )}
                                <Field label="Warn me at" htmlFor="pp-low" hint="The till flags it at or below this many.">
                                    <TextInput id="pp-low" type="number" min="0" value={form.lowStockThreshold} onChange={(value) => set('lowStockThreshold', value)} />
                                </Field>
                            </div>
                        )}
                        {form.tracksStock && (
                            <Toggle
                                id="pp-backorder"
                                checked={form.allowBackorder}
                                onChange={(value) => set('allowBackorder', value)}
                                label="Let staff sell it when there are none left"
                                sub="The count goes negative and has to be corrected later."
                            />
                        )}
                    </Card>
                </div>

                <div className="pp-form-side">
                    <Card title="On the till">
                        <Toggle
                            id="pp-show"
                            checked={form.showOnPos}
                            onChange={(value) => set('showOnPos', value)}
                            label="Show on the till"
                            sub="Off keeps it in your list but off the screen at the desk."
                        />
                        <Toggle
                            id="pp-active"
                            checked={form.isActive}
                            onChange={(value) => set('isActive', value)}
                            label="Still sold"
                            sub="Switch off something you no longer stock."
                        />
                    </Card>

                    {product && <ImageCard payload={payload} onPayload={onPayload} onToast={onToast} />}
                    {product && <StockCard payload={payload} onPayload={onPayload} onToast={onToast} />}
                    {product && <ArchiveCard payload={payload} onToast={onToast} />}
                </div>
            </div>
        </>
    );
}

function ImageCard({ payload, onPayload, onToast }) {
    const [busy, setBusy] = useState(false);
    const [imageUrl, setImageUrl] = useState(payload.product.imageUrl);
    const fileRef = useRef(null);

    const upload = async (file) => {
        if (!file) {
            return;
        }

        setBusy(true);

        const body = new FormData();
        body.append('image', file);
        body.append('_token', csrfToken());

        try {
            const response = await send(payload.urls.imageUpload, { form: body });
            // Same URL, new bytes — the browser needs telling.
            setImageUrl(`${response.product.imageUrl}?v=${Date.now()}`);
            onPayload({ ...payload, product: { ...payload.product, ...response.product } });
            onToast('success', response.message ?? 'Picture uploaded.');
        } catch (failure) {
            onToast('error', failure.message);
        } finally {
            setBusy(false);
            if (fileRef.current) {
                fileRef.current.value = '';
            }
        }
    };

    return (
        <Card title="Picture" sub="Shows on the button at the till.">
            <div className="pp-image">
                {imageUrl ? <img src={imageUrl} alt="" /> : <span className="pp-image-none"><ImageIcon size={20} aria-hidden="true" /></span>}
            </div>
            <input
                ref={fileRef}
                id="pp-image-file"
                className="ps-file"
                type="file"
                accept="image/png,image/jpeg,image/webp"
                onChange={(event) => upload(event.target.files?.[0])}
            />
            <label className="ps-btn ps-btn--plain" htmlFor="pp-image-file">
                <Upload size={15} aria-hidden="true" />
                <span>{busy ? 'Uploading…' : 'Choose a picture'}</span>
            </label>
        </Card>
    );
}

function StockCard({ payload, onPayload, onToast }) {
    const [mode, setMode] = useState('add');
    const [quantity, setQuantity] = useState('');
    const [reason, setReason] = useState(payload.stockReasons[0]?.value ?? 'delivery');
    const [notes, setNotes] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const product = payload.product;

    const submit = async () => {
        setBusy(true);
        setError(null);

        try {
            const response = await send(payload.urls.stock, {
                body: { mode, quantity: Number(quantity || 0), reason, notes },
            });
            setQuantity('');
            setNotes('');
            onPayload({ ...payload, product: { ...payload.product, ...response.product } });
            onToast('success', response.message ?? 'Stock updated.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    };

    if (!product.tracksStock) {
        return (
            <Card title="Stock">
                <p className="ps-hint">This product is not counted. Turn on “Count how many are left” and save to start.</p>
            </Card>
        );
    }

    return (
        <Card title="Stock" sub={`${product.stockQuantity} on the shelf.`}>
            {error && <Banner tone="error">{error}</Banner>}

            <div className="pp-stock-modes" role="group" aria-label="What are you doing">
                {[
                    { value: 'add', label: 'Add' },
                    { value: 'remove', label: 'Take off' },
                    { value: 'set', label: 'Set count' },
                ].map((option) => (
                    <button
                        key={option.value}
                        type="button"
                        className={`pp-mode${mode === option.value ? ' is-on' : ''}`}
                        aria-pressed={mode === option.value}
                        onClick={() => setMode(option.value)}
                    >
                        {option.label}
                    </button>
                ))}
            </div>

            <Field label={mode === 'set' ? 'New count' : 'How many'} htmlFor="pp-stock-qty">
                <TextInput id="pp-stock-qty" type="number" min="0" value={quantity} onChange={setQuantity} />
            </Field>
            <Field label="Why" htmlFor="pp-stock-reason">
                <Select id="pp-stock-reason" value={reason} onChange={setReason} options={payload.stockReasons} />
            </Field>
            <Field label="Note" htmlFor="pp-stock-notes" hint="Optional — a delivery number, or who took it.">
                <TextInput id="pp-stock-notes" value={notes} onChange={setNotes} maxLength={255} />
            </Field>

            <Button variant="primary" busy={busy} disabled={quantity === ''} onClick={submit}>Save stock change</Button>

            {product.stockHistory?.length > 0 && (
                <ul className="pp-history">
                    {product.stockHistory.map((entry, index) => (
                        <li key={index}>
                            <span className={`pp-history-change${entry.change < 0 ? ' is-down' : ''}`}>
                                {entry.change > 0 ? `+${entry.change}` : entry.change}
                            </span>
                            <span className="pp-history-copy">
                                <strong>{entry.reasonLabel}</strong>
                                {entry.byName ? ` · ${entry.byName}` : ''}
                                {entry.notes ? ` · ${entry.notes}` : ''}
                            </span>
                            <span className="pp-history-total">{entry.newQuantity}</span>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

function ArchiveCard({ payload, onToast }) {
    const [confirming, setConfirming] = useState(false);
    const [busy, setBusy] = useState(false);

    const remove = async () => {
        setBusy(true);

        try {
            const response = await send(payload.urls.destroy, { body: {} });
            window.location.assign(response.redirect ?? payload.urls.index);
        } catch (failure) {
            onToast('error', failure.message);
            setBusy(false);
            setConfirming(false);
        }
    };

    return (
        <Card title="Remove" tone="danger">
            {confirming ? (
                <>
                    <p className="ps-hint">
                        A product that has been sold is kept and switched off instead, so old receipts still read back.
                    </p>
                    <div className="ps-form-foot">
                        <Button onClick={() => setConfirming(false)}>Keep it</Button>
                        <Button variant="danger" busy={busy} onClick={remove}>Yes, remove it</Button>
                    </div>
                </>
            ) : (
                <Button icon={Trash2} onClick={() => setConfirming(true)}>Remove this product</Button>
            )}
        </Card>
    );
}
