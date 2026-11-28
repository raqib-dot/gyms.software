import React from 'react';
import {
    Calculator,
    Clock3,
    Download,
    FileEdit,
    Globe2,
    Info,
    Languages,
    RefreshCw,
    Upload,
} from 'lucide-react';
import { FieldError, Spinner, fieldErrors } from '../ui.jsx';
import {
    InfoHint,
    LockedRow,
    SecurityCard,
    ToggleRow,
    UnavailableRow,
} from '../security/securityPrimitives.jsx';

export function SelectRow({ id, label, value, options, hint = null, helper = null, disabled = false, errors = {}, name = null, onChange }) {
    const hasError = name ? fieldErrors(errors, name).length > 0 : false;

    return (
        <div className={`sys-sec-field ${hasError ? 'has-error' : ''}`}>
            <label className="sys-sec-row-label" htmlFor={id}>
                {label}
                {hint ? <InfoHint text={hint} /> : null}
            </label>
            <select
                id={id}
                className="sys-sec-input sys-mnt-select"
                value={value}
                disabled={disabled}
                aria-invalid={hasError || undefined}
                onChange={(event) => onChange(event.target.value)}
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                ))}
            </select>
            {hasError && name ? <FieldError errors={errors} name={name} id={`${id}-error`} /> : null}
            {helper ? <small className="sys-helper">{helper}</small> : null}
        </div>
    );
}

const languageOptions = (languages, { activeOnly = false } = {}) => languages
    .filter((language) => !activeOnly || language.active)
    .map((language) => ({
        value: language.code,
        label: `${language.flag} ${language.label}`,
    }));

export function DefaultsCard({ form, languages, errors, saving, setField }) {
    const detection = form.detect_ip_country
        ? (form.detect_browser_language ? 'browser_and_ip' : 'ip_country')
        : (form.detect_browser_language ? 'browser' : 'off');

    const setDetection = (value) => {
        setField('detect_ip_country', value === 'ip_country' || value === 'browser_and_ip', { save: false });
        setField('detect_browser_language', value === 'browser' || value === 'browser_and_ip', { save: true });
    };

    return (
        <SecurityCard
            icon={Languages}
            title="Default Language & Fallbacks"
            labelId="sys-loc-defaults-title"
            action={saving ? <Spinner size={13} /> : null}
        >
            <p className="sys-loc-card-sub">Define default and fallback behavior.</p>

            <div className="sys-mnt-field-grid">
                <SelectRow
                    id="sys-loc-default-locale"
                    label="Default Application Language"
                    value={form.default_locale}
                    options={languageOptions(languages, { activeOnly: true })}
                    helper="Used when user preference is not available."
                    onChange={(next) => setField('default_locale', next, { save: true })}
                />
                <SelectRow
                    id="sys-loc-fallback-locale"
                    label="Fallback Language"
                    value={form.fallback_locale}
                    options={languageOptions(languages)}
                    helper="Used when a translation is missing."
                    onChange={(next) => setField('fallback_locale', next, { save: true })}
                />
            </div>

            <SelectRow
                id="sys-loc-detection"
                label="Auto Detect Language"
                value={detection}
                options={[
                    { value: 'browser', label: 'Browser Preference' },
                    { value: 'ip_country', label: 'IP Country' },
                    { value: 'browser_and_ip', label: 'Browser + IP Country' },
                    { value: 'off', label: 'Off' },
                ]}
                helper="How a visitor's language is detected before they choose one."
                errors={errors}
                name="detection"
                onChange={setDetection}
            />
        </SecurityCard>
    );
}

export function TimezoneCard({ form, managed, timezones, saving, setField }) {
    return (
        <SecurityCard
            icon={Clock3}
            title="Timezone Settings"
            labelId="sys-loc-timezone-title"
            action={saving ? <Spinner size={13} /> : null}
        >
            <p className="sys-loc-card-sub">Configure timezone behavior.</p>

            <div className="sys-sec-field">
                <span className="sys-sec-row-label">
                    Application Timezone
                    <InfoHint text={managed.app_timezone?.reason || ''} />
                </span>
                <div className="sys-loc-locked-value">
                    (UTC) Coordinated Universal Time
                </div>
                <small className="sys-helper">All timestamps are stored in UTC.</small>
            </div>

            <LockedRow
                id="sys-loc-gym-timezone"
                label="Gyms Use Their Own Timezone"
                state
                stateLabel="Always on"
                reason={managed.gym_timezone?.reason || ''}
            />

            <UnavailableRow
                id="sys-loc-user-timezone"
                label="Per-User Timezone"
                reason={managed.user_timezone?.reason || ''}
            />

            <SelectRow
                id="sys-loc-default-gym-tz"
                label="Default Gym Timezone"
                value={form.default_gym_timezone}
                options={timezones.map((tz) => ({ value: tz, label: tz }))}
                helper="Pre-selected for newly created gyms."
                onChange={(next) => setField('default_gym_timezone', next, { save: true })}
            />
        </SecurityCard>
    );
}

export function TranslationManagementCard({ pending, onOpenEditor, onImport, onExport, onSync }) {
    return (
        <SecurityCard icon={FileEdit} title="Translation Management" labelId="sys-loc-management-title">
            <p className="sys-loc-card-sub">Import, export and manage translation files.</p>

            <div className="sys-loc-tiles">
                <div className="sys-loc-tile">
                    <FileEdit size={16} aria-hidden="true" />
                    <strong>Edit Translations</strong>
                    <span>Edit translation values in the editor</span>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onOpenEditor}>
                        Open Editor
                    </button>
                </div>
                <div className="sys-loc-tile">
                    <Upload size={16} aria-hidden="true" />
                    <strong>Import Translations</strong>
                    <span>Import translations from JSON</span>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onImport}>
                        Import
                    </button>
                </div>
                <div className="sys-loc-tile">
                    <Download size={16} aria-hidden="true" />
                    <strong>Export Translations</strong>
                    <span>Export translations for backup or sharing</span>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onExport}>
                        Export
                    </button>
                </div>
                <div className="sys-loc-tile">
                    <RefreshCw size={16} aria-hidden="true" />
                    <strong>Sync Translations</strong>
                    <span>Rescan files and refresh coverage</span>
                    <button type="button" className="sys-button sys-sec-small-button" onClick={onSync} disabled={pending.sync}>
                        {pending.sync ? <Spinner size={12} /> : null}
                        Sync Now
                    </button>
                </div>
            </div>

            <p className="sys-loc-note">
                <Info size={13} aria-hidden="true" />
                Keep translations up to date by syncing when new features or modules are added.
            </p>
        </SecurityCard>
    );
}

export function NumbersCard({ form, errors, saving, setField, onSave }) {
    return (
        <SecurityCard icon={Calculator} title="Number & Measurement" labelId="sys-loc-numbers-title">
            <p className="sys-loc-card-sub">Configure numeric and measurement preferences.</p>

            <div className="sys-mnt-field-grid">
                <SelectRow
                    id="sys-loc-decimal"
                    label="Decimal Separator"
                    value={form.decimal_separator}
                    options={[
                        { value: '.', label: '. (point)' },
                        { value: ',', label: ', (comma)' },
                    ]}
                    errors={errors}
                    name="decimal_separator"
                    onChange={(next) => setField('decimal_separator', next, { save: false })}
                />
                <SelectRow
                    id="sys-loc-thousands"
                    label="Thousands Separator"
                    value={form.thousands_separator}
                    options={[
                        { value: ',', label: ', (comma)' },
                        { value: '.', label: '. (point)' },
                        { value: ' ', label: '(space)' },
                        { value: 'none', label: 'None' },
                    ]}
                    errors={errors}
                    name="thousands_separator"
                    onChange={(next) => setField('thousands_separator', next, { save: false })}
                />
                <SelectRow
                    id="sys-loc-measurement"
                    label="Measurement System"
                    value={form.measurement_system}
                    options={[
                        { value: 'metric', label: 'Metric (kg, cm, °C)' },
                        { value: 'imperial', label: 'Imperial (lb, in, °F)' },
                    ]}
                    onChange={(next) => setField('measurement_system', next, { save: false })}
                />
                <SelectRow
                    id="sys-loc-temperature"
                    label="Temperature Unit"
                    value={form.temperature_unit}
                    options={[
                        { value: 'celsius', label: 'Celsius (°C)' },
                        { value: 'fahrenheit', label: 'Fahrenheit (°F)' },
                    ]}
                    onChange={(next) => setField('temperature_unit', next, { save: false })}
                />
            </div>

            <div className="sys-mnt-card-buttons">
                <button
                    type="button"
                    className="sys-button sys-button-primary sys-mnt-button-full"
                    onClick={onSave}
                    disabled={saving}
                >
                    {saving ? <Spinner size={13} /> : null}
                    Save Preferences
                </button>
            </div>
        </SecurityCard>
    );
}

export function LocalizationCardIcon() {
    return <Globe2 size={15} aria-hidden="true" />;
}
