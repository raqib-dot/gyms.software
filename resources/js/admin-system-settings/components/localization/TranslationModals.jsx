import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Search, X } from 'lucide-react';
import { Spinner, showToast } from '../ui.jsx';
import { fetchTranslations, saveTranslations } from '../../services/localizationApi.js';

/**
 * Full translation editor: pick a language + namespace, edit values inline
 * against the English source. Clearing a value removes the key.
 */
export function TranslationEditorModal({ open, languages, namespaces, routes, initialLocale, onClose, onSaved }) {
    const editableLanguages = useMemo(
        () => languages.filter((language) => language.code !== 'en'),
        [languages],
    );

    const [locale, setLocale] = useState(initialLocale || editableLanguages[0]?.code || '');
    const [namespace, setNamespace] = useState(namespaces[0] || '');
    const [rows, setRows] = useState([]);
    const [edited, setEdited] = useState({});
    const [filter, setFilter] = useState('');
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const abortRef = useRef(null);

    useEffect(() => {
        if (open) {
            setLocale(initialLocale || editableLanguages[0]?.code || '');
            setEdited({});
            setFilter('');
        }
    }, [open, initialLocale, editableLanguages]);

    useEffect(() => {
        if (!open || !locale || !namespace) {
            return undefined;
        }

        const controller = new AbortController();
        abortRef.current?.abort();
        abortRef.current = controller;

        setLoading(true);
        setRows([]);
        setEdited({});

        fetchTranslations(routes.translations, locale, namespace, controller.signal)
            .then((response) => setRows(Array.isArray(response?.keys) ? response.keys : []))
            .catch((error) => {
                if (error?.name !== 'AbortError') {
                    showToast(error?.message || 'Translations could not be loaded.', 'error');
                }
            })
            .finally(() => setLoading(false));

        return () => controller.abort();
    }, [open, locale, namespace, routes.translations]);

    if (!open) {
        return null;
    }

    const dirtyCount = Object.keys(edited).length;
    const visibleRows = filter.trim() === ''
        ? rows
        : rows.filter((row) => (row.key + ' ' + row.source + ' ' + (edited[row.key] ?? row.value))
            .toLowerCase()
            .includes(filter.trim().toLowerCase()));

    const handleSave = async () => {
        if (saving || dirtyCount === 0) {
            return;
        }

        setSaving(true);
        try {
            const response = await saveTranslations(routes.saveTranslations, locale, namespace, edited);
            showToast(response?.message || 'Translations saved.');
            onSaved(response);
            setEdited({});
            setRows((current) => current.map((row) => (
                edited[row.key] !== undefined ? { ...row, value: edited[row.key] } : row
            )));
        } catch (error) {
            showToast(error?.message || 'Translations could not be saved.', 'error');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div
            className="sys-dialog-backdrop"
            role="presentation"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget && dirtyCount === 0) {
                    onClose();
                }
            }}
        >
            <section className="sys-dialog sys-loc-editor" role="dialog" aria-modal="true" aria-labelledby="sys-loc-editor-title">
                <header>
                    <h2 id="sys-loc-editor-title">Translation Editor</h2>
                    <button type="button" aria-label="Close editor" onClick={onClose}>
                        <X size={17} aria-hidden="true" />
                    </button>
                </header>

                <div className="sys-loc-editor-toolbar">
                    <select
                        aria-label="Language"
                        value={locale}
                        onChange={(event) => setLocale(event.target.value)}
                    >
                        {editableLanguages.map((language) => (
                            <option key={language.code} value={language.code}>
                                {language.flag} {language.label}
                            </option>
                        ))}
                    </select>
                    <select
                        aria-label="Namespace"
                        value={namespace}
                        onChange={(event) => setNamespace(event.target.value)}
                    >
                        {namespaces.map((option) => (
                            <option key={option} value={option}>{option}</option>
                        ))}
                    </select>
                    <span className="sys-loc-editor-search">
                        <Search size={13} aria-hidden="true" />
                        <input
                            type="search"
                            placeholder="Filter keys…"
                            aria-label="Filter translation keys"
                            value={filter}
                            onChange={(event) => setFilter(event.target.value)}
                        />
                    </span>
                </div>

                <div className="sys-dialog-body sys-loc-editor-body">
                    {loading ? (
                        <p className="sys-loc-editor-status"><Spinner size={14} /> Loading translations…</p>
                    ) : (
                        <>
                            {visibleRows.length === 0 ? (
                                <p className="sys-loc-editor-status">No keys match.</p>
                            ) : null}
                            <ul className="sys-loc-editor-rows">
                                {visibleRows.map((row) => (
                                    <li key={row.key}>
                                        <code>{row.key}</code>
                                        <span className="sys-loc-editor-source">{row.source}</span>
                                        <input
                                            type="text"
                                            value={edited[row.key] ?? row.value}
                                            placeholder="Not translated — clear to remove"
                                            aria-label={`Translation for ${row.key}`}
                                            onChange={(event) => {
                                                const value = event.target.value;
                                                setEdited((current) => {
                                                    if (value === row.value) {
                                                        const next = { ...current };
                                                        delete next[row.key];
                                                        return next;
                                                    }
                                                    return { ...current, [row.key]: value };
                                                });
                                            }}
                                        />
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </div>

                <footer>
                    <span className="sys-loc-editor-count" role="status">
                        {dirtyCount > 0 ? `${dirtyCount} unsaved change(s)` : ''}
                    </span>
                    <button type="button" className="sys-button" onClick={onClose} disabled={saving}>
                        Close
                    </button>
                    <button
                        type="button"
                        className="sys-button sys-button-primary"
                        onClick={handleSave}
                        disabled={saving || dirtyCount === 0}
                    >
                        {saving ? <Spinner size={14} /> : null}
                        Save Changes
                    </button>
                </footer>
            </section>
        </div>
    );
}
