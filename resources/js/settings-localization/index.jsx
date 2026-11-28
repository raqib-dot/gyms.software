import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import DateTimeCard from './components/DateTimeCard.jsx';
import LanguageRegionCard from './components/LanguageRegionCard.jsx';
import NumberCurrencyCard from './components/NumberCurrencyCard.jsx';
import PageHeader from './components/PageHeader.jsx';
import PreviewCard from './components/PreviewCard.jsx';
import SettingsTabs from '../settings-tabs/index.jsx';
import { Spinner, showToast } from './components/ui.jsx';
import { saveLocalizationSettings } from './services/localizationSettingsApi.js';
import '../../css/settings-localization.css';

const readPayload = () => {
    const node = document.getElementById('settings-localization-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the localization settings payload.', error);
        return {};
    }
};

const cloneForm = (form) => JSON.parse(JSON.stringify(form ?? {}));

// Laravel returns errors keyed by dotted field path; the cards look them up by
// the same key, so only the first message per field is kept.
const flattenErrors = (errors = {}) => Object.fromEntries(
    Object.entries(errors).map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
);

function LocalizationSettingsPage({ payload }) {
    const [saved, setSaved] = useState(() => cloneForm(payload.form));
    const [form, setForm] = useState(() => cloneForm(payload.form));
    const [options, setOptions] = useState(() => payload.options ?? {});
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);

    const canEdit = Boolean(payload.canEdit);
    const routes = payload.routes ?? {};
    const disabled = !canEdit || saving;

    const dirty = useMemo(
        () => JSON.stringify(form) !== JSON.stringify(saved),
        [form, saved]
    );

    // A half-finished edit is easy to lose to a stray click on the sidebar.
    useEffect(() => {
        if (!dirty) {
            return undefined;
        }

        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    const setField = useCallback((field, value) => {
        setForm((previous) => ({ ...previous, [field]: value }));
    }, []);

    const setPreference = useCallback((key, value) => {
        setForm((previous) => ({ ...previous, preferences: { ...previous.preferences, [key]: value } }));
    }, []);

    const setNumber = useCallback((key, value) => {
        setForm((previous) => ({ ...previous, numbers: { ...previous.numbers, [key]: value } }));
    }, []);

    // Changing the default also makes sure that language is on the list and
    // enabled, and moves it to the top — same shape the server sends back.
    const setDefaultLanguage = useCallback((code) => {
        setForm((previous) => {
            const rest = previous.languages.filter((language) => language.code !== code);

            return {
                ...previous,
                locale: code,
                languages: [{ code, enabled: true }, ...rest],
            };
        });
    }, []);

    const toggleLanguage = useCallback((code, enabled) => {
        setForm((previous) => ({
            ...previous,
            languages: previous.languages.map((language) => (
                language.code === code ? { ...language, enabled } : language
            )),
        }));
    }, []);

    const addLanguage = useCallback((code) => {
        setForm((previous) => (
            previous.languages.some((language) => language.code === code)
                ? previous
                : { ...previous, languages: [...previous.languages, { code, enabled: true }] }
        ));
    }, []);

    const removeLanguage = useCallback((code) => {
        setForm((previous) => ({
            ...previous,
            languages: previous.languages.filter((language) => language.code !== code || language.code === previous.locale),
        }));
    }, []);

    const applyPayload = useCallback((next) => {
        if (!next) {
            return;
        }

        setSaved(cloneForm(next.form));
        setForm(cloneForm(next.form));
        setOptions(next.options ?? {});
        setErrors({});
    }, []);

    const save = useCallback(async () => {
        if (!canEdit) {
            return;
        }

        setSaving(true);
        setErrors({});

        try {
            const response = await saveLocalizationSettings(routes.update, form);
            applyPayload(response?.settings);
            showToast(response?.message || 'Settings saved.');
        } catch (error) {
            setErrors(flattenErrors(error.errors));
            showToast(error.message, 'error');
        } finally {
            setSaving(false);
        }
    }, [applyPayload, canEdit, form, routes.update]);

    return (
        <div className="settings-localization-react">
            <PageHeader
                overviewUrl={routes.overview}
                canEdit={canEdit}
                saving={saving}
                dirty={dirty}
                onSave={save}
            />

            <SettingsTabs tabs={payload.tabs ?? []} />

            {canEdit ? null : (
                <p className="lz-hint">You can see these settings but not change them. Ask your gym owner for access.</p>
            )}

            <LanguageRegionCard
                form={form}
                options={options}
                errors={errors}
                disabled={disabled}
                onDefaultChange={setDefaultLanguage}
                onLanguageToggle={toggleLanguage}
                onLanguageAdd={addLanguage}
                onLanguageRemove={removeLanguage}
            />

            <div className="lz-grid-cards">
                <DateTimeCard
                    form={form}
                    options={options}
                    errors={errors}
                    disabled={disabled}
                    onPreferenceChange={setPreference}
                    onChange={setField}
                />

                <NumberCurrencyCard
                    form={form}
                    options={options}
                    errors={errors}
                    disabled={disabled}
                    onChange={setField}
                    onNumberChange={setNumber}
                />

                <PreviewCard form={form} options={options} />
            </div>

            {canEdit && dirty ? (
                <div className="lz-savebar">
                    <p>You have unsaved changes.</p>
                    <div className="lz-head-actions">
                        <button
                            type="button"
                            className="lz-btn"
                            disabled={saving}
                            onClick={() => {
                                setForm(cloneForm(saved));
                                setErrors({});
                            }}
                        >
                            Discard
                        </button>
                        <button type="button" className="lz-btn lz-btn-primary" onClick={save} disabled={saving}>
                            {saving ? <Spinner /> : null}
                            Save changes
                        </button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}

export const mountLocalizationSettings = (mountNode = document.getElementById('settings-localization-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!payload.form) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<LocalizationSettingsPage payload={payload} />);
};
