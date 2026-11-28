import React, { useState } from 'react';
import { Plus, X } from 'lucide-react';
import { Banner, Button, Field, TextInput, Toggle } from '../pos-settings/components/bits';
import { send, withId } from '../pos-settings/api';

const SWATCHES = ['#006bff', '#15803d', '#b45309', '#be123c', '#7c3aed', '#0f766e', '#6b7280'];

const blankCategory = () => ({ id: null, name: '', description: '', color: '#006bff', displayOrder: 0, isActive: true });

/**
 * Categories group the buttons on the till screen. They are only worth having
 * once there are more products than fit on one screen, so this sits behind a
 * button rather than taking up the page.
 */
export default function CategoriesDrawer({ payload, onClose, onCategories, onToast }) {
    const [categories, setCategories] = useState(payload.categories);
    const [editing, setEditing] = useState(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    const set = (key, value) => setEditing((current) => ({ ...current, [key]: value }));

    const submit = async () => {
        setSaving(true);
        setError(null);

        try {
            const url = editing.id
                ? withId(payload.urls.categoryUpdate, editing.id)
                : payload.urls.categoriesStore;

            const response = await send(url, {
                body: {
                    name: editing.name,
                    description: editing.description,
                    color: editing.color,
                    display_order: Number(editing.displayOrder || 0),
                    is_active: editing.isActive,
                },
            });

            setCategories(response.categories);
            onCategories(response.categories);
            setEditing(null);
            onToast('success', response.message ?? 'Category saved.');
        } catch (failure) {
            setError(failure.message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="ps-drawer" role="dialog" aria-modal="true" aria-label="Categories">
            <div className="ps-drawer-backdrop" onClick={onClose} />
            <div className="ps-drawer-panel">
                <header className="ps-drawer-head">
                    <h2>Categories</h2>
                    <button type="button" className="ps-icon-btn" onClick={onClose} aria-label="Close">
                        <X size={16} />
                    </button>
                </header>

                <div className="ps-drawer-body">
                    {error && <Banner tone="error">{error}</Banner>}

                    {editing ? (
                        <>
                            <div className="ps-grid">
                                <Field label="Name" htmlFor="pp-cat-name">
                                    <TextInput id="pp-cat-name" value={editing.name} onChange={(value) => set('name', value)} maxLength={80} />
                                </Field>
                                <Field label="Order" htmlFor="pp-cat-order" hint="Lower numbers come first on the till.">
                                    <TextInput
                                        id="pp-cat-order"
                                        type="number"
                                        min="0"
                                        value={editing.displayOrder}
                                        onChange={(value) => set('displayOrder', value)}
                                    />
                                </Field>
                                <Field label="Description" htmlFor="pp-cat-desc" wide>
                                    <TextInput id="pp-cat-desc" value={editing.description} onChange={(value) => set('description', value)} maxLength={255} />
                                </Field>
                            </div>

                            <div className="ps-field">
                                <span className="ps-label">Colour</span>
                                <div className="pp-swatches">
                                    {SWATCHES.map((swatch) => (
                                        <button
                                            key={swatch}
                                            type="button"
                                            className={`pp-swatch${editing.color === swatch ? ' is-on' : ''}`}
                                            style={{ background: swatch }}
                                            aria-label={`Use ${swatch}`}
                                            aria-pressed={editing.color === swatch}
                                            onClick={() => set('color', swatch)}
                                        />
                                    ))}
                                </div>
                            </div>

                            <Toggle
                                id="pp-cat-active"
                                checked={editing.isActive}
                                onChange={(value) => set('isActive', value)}
                                label="Show this category"
                                sub="Switching it off leaves its products on the till, just not grouped."
                            />

                            <div className="ps-form-foot">
                                <Button onClick={() => setEditing(null)}>Cancel</Button>
                                <Button variant="primary" busy={saving} onClick={submit}>Save category</Button>
                            </div>
                        </>
                    ) : (
                        <>
                            <Button variant="primary" icon={Plus} onClick={() => setEditing(blankCategory())}>
                                Add a category
                            </Button>

                            {categories.length === 0 ? (
                                <p className="ps-hint">No categories yet. Everything shows in one list on the till.</p>
                            ) : (
                                <ul className="ps-list">
                                    {categories.map((category) => (
                                        <li key={category.id} className={`ps-row${category.isActive ? '' : ' is-off'}`}>
                                            <div className="ps-row-main">
                                                <span className="pp-cat-dot" style={{ background: category.color }} aria-hidden="true" />
                                                <div className="ps-row-copy">
                                                    <p className="ps-row-title">{category.name}</p>
                                                    <p className="ps-row-sub">
                                                        {category.productsCount} product{category.productsCount === 1 ? '' : 's'}
                                                    </p>
                                                </div>
                                            </div>
                                            <div className="ps-row-actions">
                                                <Button onClick={() => setEditing(category)}>Edit</Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
