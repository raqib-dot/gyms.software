import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import ConfirmDialog from './components/ConfirmDialog.jsx';
import GymInformationCard from './components/GymInformationCard.jsx';
import MemberIdCard from './components/MemberIdCard.jsx';
import OperatingHoursCard from './components/OperatingHoursCard.jsx';
import PageHeader from './components/PageHeader.jsx';
import PreferencesCard from './components/PreferencesCard.jsx';
import SettingsTabs from '../settings-tabs/index.jsx';
import SocialCard from './components/SocialCard.jsx';
import { Spinner, showToast } from './components/ui.jsx';
import { resetGeneralSettings, saveGeneralSettings } from './services/generalSettingsApi.js';
import '../../css/settings-general.css';

const readPayload = () => {
    const node = document.getElementById('settings-general-props');
    if (!node?.textContent) {
        return {};
    }

    try {
        return JSON.parse(node.textContent);
    } catch (error) {
        console.error('Unable to parse the general settings payload.', error);
        return {};
    }
};

const cloneForm = (form) => JSON.parse(JSON.stringify(form ?? {}));

// Laravel returns errors keyed by dotted field path; the cards look them up by
// the same key, so only the first message per field is kept.
const flattenErrors = (errors = {}) => Object.fromEntries(
    Object.entries(errors).map(([field, messages]) => [field, Array.isArray(messages) ? messages[0] : messages])
);

// Pending logo changes, keyed by upload field: `logo` is the dark logo for
// light backgrounds, `logo_light` the light one for dark backgrounds.
const noLogoEdits = () => ({
    logo: { file: null, remove: false },
    logo_light: { file: null, remove: false },
});

function GeneralSettingsPage({ payload }) {
    const [saved, setSaved] = useState(() => cloneForm(payload.form));
    const [form, setForm] = useState(() => cloneForm(payload.form));
    const [options, setOptions] = useState(() => payload.options ?? {});
    const [gym, setGym] = useState(() => payload.gym ?? {});
    const [errors, setErrors] = useState({});
    const [logoEdits, setLogoEdits] = useState(noLogoEdits);
    const [saving, setSaving] = useState(false);
    const [resetting, setResetting] = useState(false);
    const [confirmingReset, setConfirmingReset] = useState(false);

    const canEdit = Boolean(payload.canEdit);
    const routes = payload.routes ?? {};
    const disabled = !canEdit || saving || resetting;

    const dirty = useMemo(
        () => JSON.stringify(form) !== JSON.stringify(saved)
            || Object.values(logoEdits).some((edit) => Boolean(edit.file) || edit.remove),
        [form, saved, logoEdits]
    );

    const setLogoEdit = useCallback((field, edit) => {
        setLogoEdits((previous) => ({ ...previous, [field]: edit }));
    }, []);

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

    const setSocial = useCallback((network, value) => {
        setForm((previous) => ({ ...previous, social: { ...previous.social, [network]: value } }));
    }, []);

    const setPreference = useCallback((key, value) => {
        setForm((previous) => ({ ...previous, preferences: { ...previous.preferences, [key]: value } }));
    }, []);

    const setMemberId = useCallback((key, value) => {
        setForm((previous) => ({ ...previous, member_ids: { ...previous.member_ids, [key]: value } }));
    }, []);

    const setDay = useCallback((day, key, value) => {
        setForm((previous) => ({
            ...previous,
            opening_hours: {
                ...previous.opening_hours,
                [day]: { ...previous.opening_hours[day], [key]: value },
            },
        }));
    }, []);

    const applyPayload = useCallback((next) => {
        if (!next) {
            return;
        }

        setSaved(cloneForm(next.form));
        setForm(cloneForm(next.form));
        setOptions(next.options ?? {});
        setGym(next.gym ?? {});
        setLogoEdits(noLogoEdits());
        setErrors({});
    }, []);

    const save = useCallback(async () => {
        if (!canEdit) {
            return;
        }

        setSaving(true);
        setErrors({});

        try {
            const response = await saveGeneralSettings(routes.update, { form, logos: logoEdits });
            applyPayload(response?.settings);
            showToast(response?.message || 'Settings saved.');
        } catch (error) {
            setErrors(flattenErrors(error.errors));
            showToast(error.message, 'error');
        } finally {
            setSaving(false);
        }
    }, [applyPayload, canEdit, form, logoEdits, routes.update]);

    const reset = useCallback(async () => {
        setResetting(true);

        try {
            const response = await resetGeneralSettings(routes.reset);
            applyPayload(response?.settings);
            showToast(response?.message || 'Settings reset.');
            setConfirmingReset(false);
        } catch (error) {
            showToast(error.message, 'error');
        } finally {
            setResetting(false);
        }
    }, [applyPayload, routes.reset]);

    return (
        <div className="settings-general-react">
            <PageHeader
                overviewUrl={routes.overview}
                canEdit={canEdit}
                saving={saving}
                resetting={resetting}
                dirty={dirty}
                onSave={save}
                onReset={() => setConfirmingReset(true)}
            />

            <SettingsTabs tabs={payload.tabs ?? []} />

            {canEdit ? null : (
                <p className="gs-hint">You can see these settings but not change them. Ask your gym owner for access.</p>
            )}

            <div className="gs-columns">
                <div className="gs-column">
                    <GymInformationCard
                        gym={gym}
                        form={form}
                        options={options}
                        errors={errors}
                        disabled={disabled}
                        logoEdits={logoEdits}
                        onChange={setField}
                        onLogoEdit={setLogoEdit}
                    />

                    <OperatingHoursCard
                        hours={form.opening_hours}
                        days={options.days ?? []}
                        times={options.times ?? []}
                        open24Hours={form.open_24_hours}
                        disabled={disabled}
                        onChangeDay={setDay}
                        onChangeOpen24Hours={(value) => setField('open_24_hours', value)}
                    />
                </div>

                <div className="gs-column">
                    <SocialCard
                        social={form.social}
                        errors={errors}
                        disabled={disabled}
                        onChange={setSocial}
                    />

                    <PreferencesCard
                        form={form}
                        options={options}
                        errors={errors}
                        disabled={disabled}
                        onChange={setField}
                        onPreferenceChange={setPreference}
                    />

                    <MemberIdCard
                        memberIds={form.member_ids}
                        errors={errors}
                        disabled={disabled}
                        onChange={setMemberId}
                    />
                </div>
            </div>

            {canEdit && dirty ? (
                <div className="gs-savebar">
                    <p>You have unsaved changes.</p>
                    <div className="gs-head-actions">
                        <button
                            type="button"
                            className="gs-btn"
                            disabled={saving || resetting}
                            onClick={() => {
                                setForm(cloneForm(saved));
                                setLogoEdits(noLogoEdits());
                                setErrors({});
                            }}
                        >
                            Discard
                        </button>
                        <button type="button" className="gs-btn gs-btn-primary" onClick={save} disabled={saving || resetting}>
                            {saving ? <Spinner /> : null}
                            Save changes
                        </button>
                    </div>
                </div>
            ) : null}

            {confirmingReset ? (
                <ConfirmDialog
                    title="Reset to defaults?"
                    body="Operating hours, date and time formats, social links and member ID numbering go back to their defaults. Your gym name, contact details and address are not touched."
                    confirmLabel="Reset"
                    busy={resetting}
                    onConfirm={reset}
                    onCancel={() => setConfirmingReset(false)}
                />
            ) : null}
        </div>
    );
}

export const mountGeneralSettings = (mountNode = document.getElementById('settings-general-root')) => {
    if (!mountNode || mountNode.dataset.reactMounted === 'true') {
        return;
    }

    const payload = readPayload();
    if (!payload.form) {
        return;
    }

    mountNode.dataset.reactMounted = 'true';
    createRoot(mountNode).render(<GeneralSettingsPage payload={payload} />);
};
