import React, { useEffect, useMemo, useRef, useState } from 'react';
import { MoreVertical, Plus } from 'lucide-react';
import { Card, Field, Note, Select } from './ui.jsx';

/**
 * The default language picker and the table of languages members can choose
 * from. Every row comes from the platform's supported locales; the gym only
 * decides which of them it offers and which one is the default.
 */
export default function LanguageRegionCard({
    form,
    options,
    errors,
    disabled,
    onDefaultChange,
    onLanguageToggle,
    onLanguageAdd,
    onLanguageRemove,
}) {
    const [openMenu, setOpenMenu] = useState(null);
    const [addOpen, setAddOpen] = useState(false);
    const menuRef = useRef(null);

    const byCode = useMemo(
        () => Object.fromEntries((options.locales ?? []).map((locale) => [locale.value, locale])),
        [options.locales]
    );

    const listed = new Set(form.languages.map((language) => language.code));
    const addable = (options.locales ?? []).filter((locale) => !listed.has(locale.value));

    useEffect(() => {
        if (openMenu === null && !addOpen) {
            return undefined;
        }

        const close = (event) => {
            if (!menuRef.current?.contains(event.target)) {
                setOpenMenu(null);
                setAddOpen(false);
            }
        };

        document.addEventListener('pointerdown', close);
        return () => document.removeEventListener('pointerdown', close);
    }, [openMenu, addOpen]);

    const localeOptions = (options.locales ?? []).map((locale) => ({
        value: locale.value,
        label: `${locale.flag} ${locale.label}`.trim(),
    }));

    return (
        <Card
            id="lz-language-region"
            title="Language & region"
            description="The default language for your gym, and the languages members can pick."
        >
            <div className="lz-region" ref={menuRef}>
                <div className="lz-region-default">
                    <Field label="Default language" htmlFor="lz-default-language" required error={errors.locale}>
                        <Select
                            id="lz-default-language"
                            value={form.locale}
                            disabled={disabled}
                            error={errors.locale}
                            options={localeOptions}
                            onChange={onDefaultChange}
                        />
                    </Field>

                    <Note tone="green">
                        Members and visitors see this language unless they choose another one themselves.
                    </Note>
                </div>

                <div className="lz-region-languages">
                    <div className="lz-languages-head">
                        <div>
                            <h3>Offered languages</h3>
                            <p>What the language picker shows to members.</p>
                        </div>

                        <div className="lz-add-wrap">
                            <button
                                type="button"
                                className="lz-btn lz-btn-sm"
                                disabled={disabled || addable.length === 0}
                                aria-expanded={addOpen ? 'true' : 'false'}
                                onClick={() => {
                                    setAddOpen((previous) => !previous);
                                    setOpenMenu(null);
                                }}
                            >
                                <Plus size={14} aria-hidden="true" />
                                Add language
                            </button>

                            {addOpen ? (
                                <div className="lz-menu" role="menu">
                                    {addable.map((locale) => (
                                        <button
                                            key={locale.value}
                                            type="button"
                                            role="menuitem"
                                            onClick={() => {
                                                onLanguageAdd(locale.value);
                                                setAddOpen(false);
                                            }}
                                        >
                                            <span aria-hidden="true">{locale.flag}</span> {locale.label}
                                        </button>
                                    ))}
                                </div>
                            ) : null}
                        </div>
                    </div>

                    {errors.languages ? <p className="lz-error">{errors.languages}</p> : null}

                    <table className="lz-table">
                        <thead>
                            <tr>
                                <th scope="col">Language</th>
                                <th scope="col">Code</th>
                                <th scope="col">Status</th>
                                <th scope="col"><span className="lz-visually-hidden">Actions</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {form.languages.map((language) => {
                                const meta = byCode[language.code] ?? { label: language.code, flag: '', tag: language.code };
                                const isDefault = language.code === form.locale;
                                const status = isDefault ? 'default' : (language.enabled ? 'enabled' : 'disabled');

                                return (
                                    <tr key={language.code}>
                                        <td>
                                            <span aria-hidden="true" className="lz-flag">{meta.flag}</span>
                                            {meta.label}
                                        </td>
                                        <td className="lz-code">{meta.tag}</td>
                                        <td>
                                            <span className={`lz-badge is-${status}`}>
                                                {isDefault ? 'Default' : (language.enabled ? 'Enabled' : 'Disabled')}
                                            </span>
                                        </td>
                                        <td className="lz-row-actions">
                                            <button
                                                type="button"
                                                className="lz-kebab"
                                                aria-label={`Actions for ${meta.label}`}
                                                aria-expanded={openMenu === language.code ? 'true' : 'false'}
                                                disabled={disabled}
                                                onClick={() => {
                                                    setOpenMenu((previous) => (previous === language.code ? null : language.code));
                                                    setAddOpen(false);
                                                }}
                                            >
                                                <MoreVertical size={15} aria-hidden="true" />
                                            </button>

                                            {openMenu === language.code ? (
                                                <div className="lz-menu" role="menu">
                                                    {!isDefault ? (
                                                        <button
                                                            type="button"
                                                            role="menuitem"
                                                            onClick={() => {
                                                                onDefaultChange(language.code);
                                                                setOpenMenu(null);
                                                            }}
                                                        >
                                                            Make default
                                                        </button>
                                                    ) : null}
                                                    {!isDefault ? (
                                                        <button
                                                            type="button"
                                                            role="menuitem"
                                                            onClick={() => {
                                                                onLanguageToggle(language.code, !language.enabled);
                                                                setOpenMenu(null);
                                                            }}
                                                        >
                                                            {language.enabled ? 'Disable' : 'Enable'}
                                                        </button>
                                                    ) : null}
                                                    {!isDefault ? (
                                                        <button
                                                            type="button"
                                                            role="menuitem"
                                                            className="is-danger"
                                                            onClick={() => {
                                                                onLanguageRemove(language.code);
                                                                setOpenMenu(null);
                                                            }}
                                                        >
                                                            Remove
                                                        </button>
                                                    ) : (
                                                        <p className="lz-menu-note">The default language is always offered.</p>
                                                    )}
                                                </div>
                                            ) : null}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>
        </Card>
    );
}
