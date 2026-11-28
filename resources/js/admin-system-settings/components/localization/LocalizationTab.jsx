import React, { useRef, useState } from 'react';
import { AlertTriangle, Eraser, RotateCcw, Trash2 } from 'lucide-react';
import ConfirmationModal from '../ConfirmationModal.jsx';
import { Badge, Spinner, Switch, showToast } from '../ui.jsx';
import LanguagesCard from './LanguagesCard.jsx';
import { DefaultsCard, NumbersCard, SelectRow, TimezoneCard, TranslationManagementCard } from './LocalizationCards.jsx';
import { RegionalFormatsCard, RecentLocalizationEventsCard, TranslationHealthCard } from './LocalizationRail.jsx';
import { TranslationEditorModal } from './TranslationModals.jsx';
import {
    addLanguage,
    clearTranslationCache,
    deleteLanguage,
    importTranslations,
    purgeUnusedKeys,
    saveLocalizationSection,
    syncTranslations,
    updateLanguage,
} from '../../services/localizationApi.js';

const SECTION_BY_FIELD = {
    default_locale: 'defaults',
    fallback_locale: 'defaults',
    detect_ip_country: 'defaults',
    detect_browser_language: 'defaults',
    default_gym_timezone: 'timezone',
    date_format: 'formats',
    time_format: 'formats',
    first_day_of_week: 'formats',
    week_numbering: 'formats',
    currency: 'formats',
    decimal_separator: 'numbers',
    thousands_separator: 'numbers',
    measurement_system: 'numbers',
    temperature_unit: 'numbers',
};

const SECTION_FIELDS = {
    defaults: ['default_locale', 'fallback_locale', 'detect_ip_country', 'detect_browser_language'],
    timezone: ['default_gym_timezone'],
    formats: ['date_format', 'time_format', 'first_day_of_week', 'week_numbering', 'currency'],
    numbers: ['decimal_separator', 'thousands_separator', 'measurement_system', 'temperature_unit'],
};

const buildFormState = (settings = {}) => ({
    default_locale: String(settings.default_locale || 'en'),
    fallback_locale: String(settings.fallback_locale || 'en'),
    detect_ip_country: Boolean(settings.detect_ip_country),
    detect_browser_language: Boolean(settings.detect_browser_language),
    default_gym_timezone: String(settings.default_gym_timezone || 'Europe/London'),
    date_format: String(settings.date_format || 'j M Y'),
    time_format: String(settings.time_format || '24'),
    first_day_of_week: String(settings.first_day_of_week || 'monday'),
    week_numbering: String(settings.week_numbering || 'iso8601'),
    currency: String(settings.currency || 'GBP'),
    decimal_separator: String(settings.decimal_separator || '.'),
    thousands_separator: String(settings.thousands_separator || ','),
    measurement_system: String(settings.measurement_system || 'metric'),
    temperature_unit: String(settings.temperature_unit || 'celsius'),
});

const sectionPayload = (section, form) => Object.fromEntries(
    SECTION_FIELDS[section].map((field) => [field, form[field]]),
);

export default function LocalizationTab({ localization }) {
    const routes = localization.routes || {};
    const managed = localization.managed || {};
    const namespaces = Array.isArray(localization.namespaces) ? localization.namespaces : [];
    const timezones = Array.isArray(localization.timezones) ? localization.timezones : ['UTC'];
    const dateFormats = localization.dateFormats || {};
    const currencies = localization.currencies || {};

    const [languages, setLanguages] = useState(() => (Array.isArray(localization.languages) ? localization.languages : []));
    const [form, setForm] = useState(() => buildFormState(localization.settings));
    const [health, setHealth] = useState(() => localization.health || null);
    const [previews, setPreviews] = useState(() => localization.previews || {});
    const [events, setEvents] = useState(() => (Array.isArray(localization.events) ? localization.events : []));
    const [addable, setAddable] = useState(() => (Array.isArray(localization.addable) ? localization.addable : []));

    const [errors, setErrors] = useState({});
    const [savingSection, setSavingSection] = useState(null);
    const [pending, setPending] = useState({});
    const [modal, setModal] = useState(null);
    const [confirmText, setConfirmText] = useState('');
    const [addCode, setAddCode] = useState('');
    const [importLocale, setImportLocale] = useState('');
    const [importJson, setImportJson] = useState('');
    const [exportLocale, setExportLocale] = useState('en');

    const formRef = useRef(form);

    const applyFresh = (fresh) => {
        if (!fresh) {
            return;
        }

        if (Array.isArray(fresh.languages)) {
            setLanguages(fresh.languages);
        }
        if (fresh.settings) {
            const next = buildFormState(fresh.settings);
            formRef.current = next;
            setForm(next);
        }
        if (fresh.health) {
            setHealth(fresh.health);
        }
        if (fresh.previews) {
            setPreviews(fresh.previews);
        }
        if (Array.isArray(fresh.events)) {
            setEvents(fresh.events);
        }
        if (Array.isArray(fresh.addable)) {
            setAddable(fresh.addable);
        }
    };

    const setPendingFlag = (key, value) => setPending((current) => ({ ...current, [key]: value }));

    const saveSection = async (section, snapshot) => {
        setSavingSection(section);
        try {
            const response = await saveLocalizationSection(routes.update, section, sectionPayload(section, snapshot));
            applyFresh(response?.localization);
            setErrors({});
            showToast(response?.message || 'Saved.');
            return true;
        } catch (error) {
            setErrors((current) => ({ ...current, ...(error?.errors || {}) }));
            showToast(error?.message || 'The settings could not be saved.', 'error');
            return false;
        } finally {
            setSavingSection(null);
        }
    };

    const setField = (name, value, { save = false } = {}) => {
        const next = { ...formRef.current, [name]: value };
        formRef.current = next;
        setForm(next);
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const copy = { ...current };
            delete copy[name];
            return copy;
        });

        if (save) {
            void saveSection(SECTION_BY_FIELD[name], next);
        }
    };

    const runAction = async (key, action, { close = true } = {}) => {
        setPendingFlag(key, true);
        try {
            const response = await action();
            applyFresh(response?.localization);
            showToast(response?.message || 'Done.');
            if (close) {
                setModal(null);
                setConfirmText('');
            }
            return response;
        } catch (error) {
            showToast(error?.message || 'The action failed.', 'error');
            return null;
        } finally {
            setPendingFlag(key, false);
        }
    };

    const closeModal = () => {
        setModal(null);
        setConfirmText('');
    };

    const runtimeLanguages = languages.filter((language) => !language.builtin);
    const editingLanguage = modal?.language
        ? languages.find((language) => language.code === modal.language.code) || modal.language
        : null;

    return (
        <>
            <div className="sys-layout is-localization">
                <div className="sys-main-column">
                    <LanguagesCard
                        languages={languages}
                        onAdd={() => { setAddCode(addable[0]?.code || ''); setModal({ type: 'add-language' }); }}
                        onEdit={(language) => setModal({ type: 'edit-language', language })}
                        onDelete={(language) => setModal({
                            type: language.builtin ? 'delete-builtin' : 'delete-language',
                            language,
                        })}
                    />

                    <div className="sys-loc-grid">
                        <DefaultsCard
                            form={form}
                            languages={languages}
                            errors={errors}
                            saving={savingSection === 'defaults'}
                            setField={setField}
                        />
                        <TimezoneCard
                            form={form}
                            managed={managed}
                            timezones={timezones}
                            saving={savingSection === 'timezone'}
                            setField={setField}
                        />
                        <TranslationManagementCard
                            pending={{ sync: Boolean(pending.sync) }}
                            onOpenEditor={() => setModal({ type: 'editor' })}
                            onImport={() => {
                                setImportLocale(languages.find((l) => l.code !== 'en')?.code || '');
                                setImportJson('');
                                setModal({ type: 'import' });
                            }}
                            onExport={() => { setExportLocale('en'); setModal({ type: 'export' }); }}
                            onSync={() => runAction('sync', () => syncTranslations(routes.sync), { close: false })}
                        />
                        <NumbersCard
                            form={form}
                            errors={errors}
                            saving={savingSection === 'numbers'}
                            setField={setField}
                            onSave={() => saveSection('numbers', formRef.current)}
                        />
                    </div>

                    <section className="sys-panel sys-sec-dangerzone" aria-labelledby="sys-loc-danger-title">
                        <header className="sys-panel-head">
                            <div className="sys-panel-title sys-danger-title">
                                <AlertTriangle size={16} aria-hidden="true" />
                                <h2 id="sys-loc-danger-title">Danger Zone</h2>
                            </div>
                        </header>
                        <p className="sys-danger-copy">
                            These actions affect all languages and translations in your system. Please proceed with caution.
                        </p>

                        <div className="sys-sec-danger-grid sys-loc-danger-grid">
                            <div className="sys-sec-danger-panel">
                                <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                                <strong>Clear Translation Cache</strong>
                                <p>Clear cached translation coverage statistics.</p>
                                <button
                                    type="button"
                                    className="sys-button-danger is-solid sys-sec-small-button"
                                    onClick={() => setModal({ type: 'clear-cache' })}
                                    disabled={pending.clearCache}
                                >
                                    {pending.clearCache ? <Spinner size={13} /> : null}
                                    Clear Cache
                                </button>
                            </div>

                            <div className="sys-sec-danger-panel">
                                <span className="sys-sec-danger-icon"><RotateCcw size={15} aria-hidden="true" /></span>
                                <strong>Reset Translations</strong>
                                <p>Translation files ship with the app and reset from version control.</p>
                                <button type="button" className="sys-button sys-sec-small-button" onClick={() => setModal({ type: 'reset-info' })}>
                                    How to reset
                                </button>
                            </div>

                            <div className="sys-sec-danger-panel">
                                <span className="sys-sec-danger-icon"><Trash2 size={15} aria-hidden="true" /></span>
                                <strong>Delete Language</strong>
                                <p>Permanently delete an added language and its files.</p>
                                <button
                                    type="button"
                                    className="sys-button-danger is-solid sys-sec-small-button"
                                    onClick={() => setModal({
                                        type: runtimeLanguages.length > 0 ? 'delete-language' : 'delete-builtin',
                                        language: runtimeLanguages[0] || null,
                                    })}
                                >
                                    Delete
                                </button>
                            </div>

                            <div className="sys-sec-danger-panel">
                                <span className="sys-sec-danger-icon"><Eraser size={15} aria-hidden="true" /></span>
                                <strong>Purge Unused Keys</strong>
                                <p>Remove keys that no longer exist in the English source.</p>
                                <button
                                    type="button"
                                    className="sys-button-danger is-solid sys-sec-small-button"
                                    onClick={() => setModal({ type: 'purge' })}
                                    disabled={pending.purge}
                                >
                                    {pending.purge ? <Spinner size={13} /> : null}
                                    Purge
                                </button>
                            </div>
                        </div>
                    </section>
                </div>

                <aside className="sys-side-column" aria-label="Localization status">
                    <RegionalFormatsCard previews={previews} onEdit={() => setModal({ type: 'formats' })} />
                    <TranslationHealthCard health={health} onViewReport={() => setModal({ type: 'report' })} />
                    <RecentLocalizationEventsCard events={events} viewAllUrl={routes.eventsIndex} />
                </aside>
            </div>

            <TranslationEditorModal
                open={modal?.type === 'editor'}
                languages={languages}
                namespaces={namespaces}
                routes={routes}
                initialLocale={modal?.locale}
                onClose={closeModal}
                onSaved={(response) => applyFresh(response?.localization)}
            />

            <ConfirmationModal
                open={modal?.type === 'add-language'}
                title="Add Language"
                confirmLabel="Add Language"
                loading={Boolean(pending.addLanguage)}
                confirmDisabled={addCode === ''}
                onCancel={closeModal}
                onConfirm={() => runAction('addLanguage', () => addLanguage(routes.addLanguage, addCode))}
            >
                {addable.length === 0 ? (
                    <p>Every available language is already installed.</p>
                ) : (
                    <>
                        <label className="sys-field sys-sec-modal-field">
                            <span className="sys-field-label">Language</span>
                            <select value={addCode} onChange={(event) => setAddCode(event.target.value)}>
                                {addable.map((option) => (
                                    <option key={option.code} value={option.code}>
                                        {option.flag} {option.label} ({option.code}, {option.direction})
                                    </option>
                                ))}
                            </select>
                        </label>
                        <p>
                            The language appears in every language selector immediately, starting at 0%
                            translated — visitors see English until translations are imported.
                        </p>
                    </>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'edit-language'}
                title={editingLanguage ? `${editingLanguage.flag} ${editingLanguage.label}` : 'Language'}
                confirmLabel="Done"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {editingLanguage ? (
                    <div className="sys-loc-edit-language">
                        <div className="sys-sec-row">
                            <span className="sys-sec-row-label" id="sys-loc-lang-active-label">Active</span>
                            <span className="sys-toggle-control">
                                {pending.updateLanguage ? <Spinner size={13} /> : null}
                                <Switch
                                    checked={editingLanguage.active}
                                    disabled={Boolean(pending.updateLanguage) || editingLanguage.default}
                                    labelledBy="sys-loc-lang-active-label"
                                    onChange={(next) => runAction('updateLanguage', () => updateLanguage(routes.updateLanguage, {
                                        code: editingLanguage.code,
                                        active: next,
                                    }), { close: false })}
                                />
                            </span>
                        </div>
                        {editingLanguage.default ? (
                            <p>This is the default language, so it is always active.</p>
                        ) : (
                            <button
                                type="button"
                                className="sys-button sys-sec-small-button"
                                disabled={Boolean(pending.updateLanguage)}
                                onClick={() => runAction('updateLanguage', () => updateLanguage(routes.updateLanguage, {
                                    code: editingLanguage.code,
                                    make_default: true,
                                }), { close: false })}
                            >
                                Make default language
                            </button>
                        )}
                        <p>
                            {editingLanguage.builtin
                                ? 'Built-in languages ship with the application and can be deactivated but not deleted.'
                                : 'This language was added at runtime and can be deleted from the Danger Zone.'}
                        </p>
                        <button
                            type="button"
                            className="sys-sec-link"
                            onClick={() => setModal({ type: 'editor', locale: editingLanguage.code })}
                        >
                            Open in translation editor →
                        </button>
                    </div>
                ) : null}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'delete-builtin'}
                title="Delete Language"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                <p>
                    Built-in languages ship with the application and cannot be deleted from here —
                    deactivate them instead (edit the language and turn Active off). Only languages
                    added at runtime can be deleted.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'delete-language'}
                title={`Delete ${modal?.language ? modal.language.label : 'Language'}`}
                confirmLabel="Delete Permanently"
                tone="danger"
                loading={Boolean(pending.deleteLanguage)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'DELETE' || !modal?.language}
                onCancel={closeModal}
                onConfirm={() => runAction('deleteLanguage', () => deleteLanguage(
                    routes.deleteLanguage,
                    modal.language.code,
                    confirmText.trim(),
                ))}
            >
                {modal?.language ? (
                    <>
                        <p>
                            <strong>{modal.language.flag} {modal.language.label}</strong> and all of its
                            translation files are permanently deleted. Users of this language fall back
                            to English.
                        </p>
                        {runtimeLanguages.length > 1 ? (
                            <label className="sys-field sys-sec-modal-field">
                                <span className="sys-field-label">Language to delete</span>
                                <select
                                    value={modal.language.code}
                                    onChange={(event) => setModal({
                                        type: 'delete-language',
                                        language: runtimeLanguages.find((l) => l.code === event.target.value),
                                    })}
                                >
                                    {runtimeLanguages.map((language) => (
                                        <option key={language.code} value={language.code}>
                                            {language.flag} {language.label}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        ) : null}
                        <label className="sys-field sys-sec-modal-field">
                            <span className="sys-field-label">Type DELETE to confirm</span>
                            <input
                                type="text"
                                value={confirmText}
                                placeholder="DELETE"
                                autoComplete="off"
                                onChange={(event) => setConfirmText(event.target.value)}
                            />
                        </label>
                    </>
                ) : null}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'import'}
                title="Import Translations"
                confirmLabel="Import"
                loading={Boolean(pending.import)}
                confirmDisabled={importLocale === '' || importJson.trim() === ''}
                onCancel={closeModal}
                onConfirm={() => runAction('import', () => importTranslations(routes.import, importLocale, importJson))}
            >
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Language</span>
                    <select value={importLocale} onChange={(event) => setImportLocale(event.target.value)}>
                        {languages.filter((l) => l.code !== 'en').map((language) => (
                            <option key={language.code} value={language.code}>
                                {language.flag} {language.label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Translations (JSON)</span>
                    <textarea
                        className="sys-sec-textarea is-mono"
                        rows={6}
                        spellCheck="false"
                        value={importJson}
                        placeholder={'{\n  "common.save": "Guardar",\n  "nav.dashboard": "Panel"\n}'}
                        onChange={(event) => setImportJson(event.target.value)}
                    />
                </label>
                <p>
                    A JSON object of <code>"namespace.key": "value"</code> pairs — the same shape the
                    export produces. Existing keys are overwritten; other keys are kept.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'export'}
                title="Export Translations"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Language</span>
                    <select value={exportLocale} onChange={(event) => setExportLocale(event.target.value)}>
                        {languages.map((language) => (
                            <option key={language.code} value={language.code}>
                                {language.flag} {language.label}
                            </option>
                        ))}
                    </select>
                </label>
                <p>
                    Downloads every translation key of the selected language as flat JSON — ready to
                    translate and import back.
                </p>
                <a
                    className="sys-button sys-button-primary"
                    href={`${routes.export}?locale=${encodeURIComponent(exportLocale)}`}
                >
                    Download JSON
                </a>
            </ConfirmationModal>

            <RegionalFormatsModal
                open={modal?.type === 'formats'}
                form={form}
                dateFormats={dateFormats}
                currencies={currencies}
                saving={savingSection === 'formats'}
                onCancel={closeModal}
                onSave={async (values) => {
                    let snapshot = formRef.current;
                    Object.entries(values).forEach(([name, value]) => {
                        snapshot = { ...snapshot, [name]: value };
                    });
                    formRef.current = snapshot;
                    setForm(snapshot);
                    const saved = await saveSection('formats', snapshot);
                    if (saved) {
                        closeModal();
                    }
                }}
            />

            <ConfirmationModal
                open={modal?.type === 'report'}
                title="Translation Report"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                {health?.perLocale && Object.keys(health.perLocale).length > 0 ? (
                    <div className="sys-loc-report">
                        <table>
                            <thead>
                                <tr>
                                    <th scope="col">Language</th>
                                    <th scope="col">Translated</th>
                                    <th scope="col">Same as English</th>
                                    <th scope="col">Missing</th>
                                    <th scope="col">Coverage</th>
                                </tr>
                            </thead>
                            <tbody>
                                {Object.entries(health.perLocale).map(([code, row]) => {
                                    const language = languages.find((l) => l.code === code);
                                    return (
                                        <tr key={code}>
                                            <td>{language ? `${language.flag} ${language.label}` : code}</td>
                                            <td>{row.translated.toLocaleString()}</td>
                                            <td>{row.identical.toLocaleString()}</td>
                                            <td>{row.missing.toLocaleString()}</td>
                                            <td><Badge tone={row.completion >= 90 ? 'green' : (row.completion >= 50 ? 'blue' : 'amber')}>{row.completion}%</Badge></td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                        <p className="sys-helper">
                            Measured against {health.perLocale[Object.keys(health.perLocale)[0]]?.total?.toLocaleString() || '—'} English
                            keys. Scanned {health.computedAt ? new Date(health.computedAt).toLocaleString() : '—'}.
                        </p>
                    </div>
                ) : (
                    <p>No translation statistics yet — run Sync Now first.</p>
                )}
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'clear-cache'}
                title="Clear Translation Cache"
                confirmLabel="Clear Cache"
                tone="danger"
                loading={Boolean(pending.clearCache)}
                onCancel={closeModal}
                onConfirm={() => runAction('clearCache', () => clearTranslationCache(routes.clearCache))}
            >
                <p>
                    Cached translation coverage statistics are cleared and recomputed on the next scan.
                    Translation files themselves are not touched.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'reset-info'}
                title="Reset Translations"
                confirmLabel="Close"
                onCancel={closeModal}
                onConfirm={closeModal}
            >
                <p>{managed.reset_translations?.reason || 'Translation files ship with the application.'}</p>
                <p>
                    Edits made here change the files on this server, so restoring <code>lang/</code> from
                    version control (or redeploying) returns every translation to its shipped state.
                </p>
            </ConfirmationModal>

            <ConfirmationModal
                open={modal?.type === 'purge'}
                title="Purge Unused Keys"
                confirmLabel="Purge Keys"
                tone="danger"
                loading={Boolean(pending.purge)}
                confirmDisabled={confirmText.trim().toUpperCase() !== 'PURGE'}
                onCancel={closeModal}
                onConfirm={() => runAction('purge', () => purgeUnusedKeys(routes.purgeUnused, confirmText.trim()))}
            >
                <p>
                    Removes keys from every other language that no longer exist in the English source.
                    The removed values cannot be recovered from this page.
                </p>
                <label className="sys-field sys-sec-modal-field">
                    <span className="sys-field-label">Type PURGE to confirm</span>
                    <input
                        type="text"
                        value={confirmText}
                        placeholder="PURGE"
                        autoComplete="off"
                        onChange={(event) => setConfirmText(event.target.value)}
                    />
                </label>
            </ConfirmationModal>
        </>
    );
}

function RegionalFormatsModal({ open, form, dateFormats, currencies, saving, onCancel, onSave }) {
    const [values, setValues] = useState({});

    React.useEffect(() => {
        if (open) {
            setValues({
                date_format: form.date_format,
                time_format: form.time_format,
                first_day_of_week: form.first_day_of_week,
                week_numbering: form.week_numbering,
                currency: form.currency,
            });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const set = (name) => (value) => setValues((current) => ({ ...current, [name]: value }));

    return (
        <ConfirmationModal
            open={open}
            title="Edit Regional Formats"
            confirmLabel="Save Formats"
            loading={saving}
            onCancel={onCancel}
            onConfirm={() => onSave(values)}
        >
            <SelectRow
                id="sys-loc-fmt-date"
                label="Date Format"
                value={values.date_format || ''}
                options={Object.entries(dateFormats).map(([value, example]) => ({ value, label: example }))}
                onChange={set('date_format')}
            />
            <SelectRow
                id="sys-loc-fmt-time"
                label="Time Format"
                value={values.time_format || '24'}
                options={[
                    { value: '24', label: '24-hour (14:30)' },
                    { value: '12', label: '12-hour (2:30 PM)' },
                ]}
                onChange={set('time_format')}
            />
            <SelectRow
                id="sys-loc-fmt-firstday"
                label="First Day of Week"
                value={values.first_day_of_week || 'monday'}
                options={[
                    { value: 'monday', label: 'Monday' },
                    { value: 'sunday', label: 'Sunday' },
                ]}
                onChange={set('first_day_of_week')}
            />
            <SelectRow
                id="sys-loc-fmt-week"
                label="Week Numbering"
                value={values.week_numbering || 'iso8601'}
                options={[
                    { value: 'iso8601', label: 'ISO 8601' },
                    { value: 'us', label: 'US (weeks start Sunday)' },
                ]}
                onChange={set('week_numbering')}
            />
            <SelectRow
                id="sys-loc-fmt-currency"
                label="Currency"
                value={values.currency || 'GBP'}
                options={Object.entries(currencies).map(([code, symbol]) => ({ value: code, label: `${code} (${symbol})` }))}
                onChange={set('currency')}
            />
        </ConfirmationModal>
    );
}
