import React from 'react';
import { AlertTriangle } from 'lucide-react';
import { FieldError, SectionCard, Spinner, Switch, fieldErrors } from './ui.jsx';

export function SettingToggleRow({
    id,
    label,
    description,
    checked,
    disabled = false,
    pending = false,
    onChange,
    warning = null,
    children,
}) {
    return (
        <div className="sys-toggle-row">
            <div className="sys-toggle-main">
                <div className="sys-toggle-copy">
                    <span className="sys-toggle-label" id={`${id}-label`}>{label}</span>
                    <p className="sys-toggle-description" id={`${id}-description`}>{description}</p>
                </div>
                <div className="sys-toggle-control">
                    {pending ? <Spinner size={14} /> : null}
                    <Switch
                        checked={checked}
                        disabled={disabled}
                        onChange={onChange}
                        labelledBy={`${id}-label`}
                        describedBy={`${id}-description`}
                    />
                </div>
            </div>
            {warning ? (
                <p className="sys-toggle-warning" role="status">
                    <AlertTriangle size={14} aria-hidden="true" />
                    {warning}
                </p>
            ) : null}
            {children}
        </div>
    );
}

export function CountryLocaleEditor({ value, errors, onChange }) {
    const hasError = fieldErrors(errors, 'localization_country_locale_map_json').length > 0;

    return (
        <div className={`sys-field sys-json-field ${hasError ? 'has-error' : ''}`}>
            <label className="sys-field-label" htmlFor="sys-country-locale-map">
                Country to Locale Map (JSON)
            </label>
            <textarea
                id="sys-country-locale-map"
                name="localization_country_locale_map_json"
                className="sys-json-textarea"
                spellCheck="false"
                rows={10}
                value={value}
                aria-describedby={`sys-country-locale-map-helper${hasError ? ' sys-country-locale-map-error' : ''}`}
                aria-invalid={hasError || undefined}
                onChange={(event) => onChange(event.target.value)}
            />
            <FieldError errors={errors} name="localization_country_locale_map_json" id="sys-country-locale-map-error" />
            <small className="sys-helper" id="sys-country-locale-map-helper">
                Use a JSON object with 2-letter country codes as keys and supported locales as values
                (en, es, pt_BR, fr, de, it, nl, ja, ko, zh_CN, zh_TW, hi, th, vi, id, ms).
            </small>
        </div>
    );
}

export default function RuntimeBehaviorCard({
    formState,
    setField,
    errors,
    isProduction,
    debugInitiallyEnabled,
    maintenanceEnabled,
    maintenancePending,
    onMaintenanceToggle,
}) {
    const showDebugWarning = isProduction && formState.debug_mode && !debugInitiallyEnabled;

    return (
        <SectionCard
            labelId="sys-runtime-title"
            title="Runtime & Behavior"
            subtitle="Availability, debugging, and visitor locale detection."
        >
            <div className="sys-toggle-rows">
                <SettingToggleRow
                    id="sys-maintenance-mode"
                    label="Maintenance Mode"
                    description="Temporarily make the public platform unavailable while maintenance is performed. Software administrators retain access."
                    checked={maintenanceEnabled}
                    pending={maintenancePending}
                    disabled={maintenancePending}
                    onChange={onMaintenanceToggle}
                />

                <SettingToggleRow
                    id="sys-debug-mode"
                    label="Debug Mode"
                    description="Enable detailed error messages and logging. Should be disabled in production."
                    checked={formState.debug_mode}
                    onChange={(next) => setField('debug_mode', next)}
                    warning={showDebugWarning
                        ? 'This is a production environment. Debug mode exposes detailed errors to visitors — turn it off again as soon as you are done.'
                        : null}
                />

                <SettingToggleRow
                    id="sys-locale-detection"
                    label="Visitor Locale Detection (by country)"
                    description="Uses Cloudflare CF-IPCountry to map visitor country to language."
                    checked={formState.localization_ip_country_enabled}
                    onChange={(next) => setField('localization_ip_country_enabled', next)}
                />

                <SettingToggleRow
                    id="sys-accept-language"
                    label="Accept-Language Fallback"
                    description="If country mapping does not resolve a locale, use the browser Accept-Language header."
                    checked={formState.localization_accept_language_enabled}
                    onChange={(next) => setField('localization_accept_language_enabled', next)}
                />

                <CountryLocaleEditor
                    value={formState.localization_country_locale_map_json}
                    errors={errors}
                    onChange={(next) => setField('localization_country_locale_map_json', next)}
                />
            </div>
        </SectionCard>
    );
}
