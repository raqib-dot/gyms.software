import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Globe, MapPin, Upload } from 'lucide-react';
import { Card, Field, Select, TextInput, countryFlag } from './ui.jsx';

// Splits a stored phone number into the dial code we recognise and the rest,
// so the picker and the number field stay in step with one value in the database.
const splitPhone = (phone, dialCodes, fallbackDial) => {
    const value = (phone ?? '').trim();
    const matches = dialCodes
        .map((option) => option.value)
        .filter((dial) => value.startsWith(dial))
        .sort((a, b) => b.length - a.length);

    if (matches.length > 0) {
        return { dial: matches[0], rest: value.slice(matches[0].length).trim() };
    }

    return { dial: value === '' ? fallbackDial : '', rest: value };
};

// One logo upload. `edit` holds the picked file and the remove tick until the
// page is saved; the object URL is revoked when the picked file changes, so
// trying a few logos in a row does not leave blobs behind.
function LogoSlot({ label, hint, tone, currentUrl, edit, gym, disabled, error, onEdit }) {
    const fileInput = useRef(null);
    const [pickedUrl, setPickedUrl] = useState(null);

    useEffect(() => {
        if (!edit.file) {
            setPickedUrl(null);
            return undefined;
        }

        const url = URL.createObjectURL(edit.file);
        setPickedUrl(url);

        return () => URL.revokeObjectURL(url);
    }, [edit.file]);

    const preview = pickedUrl ?? (edit.remove ? null : currentUrl);

    return (
        <div className="gs-logo-slot">
            <p className="gs-label gs-logo-label">{label}</p>
            <div className={`gs-logo-box is-${tone}`}>
                {preview ? (
                    <img src={preview} alt={`${gym.name} ${label.toLowerCase()}`} />
                ) : (
                    <span className="gs-logo-fallback" aria-hidden="true">{gym.initials}</span>
                )}
            </div>

            <div className="gs-logo-side">
                <input
                    ref={fileInput}
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    hidden
                    onChange={(event) => {
                        onEdit({ file: event.target.files?.[0] ?? null, remove: false });
                        event.target.value = '';
                    }}
                />
                <button
                    type="button"
                    className="gs-btn gs-btn-sm"
                    disabled={disabled}
                    onClick={() => fileInput.current?.click()}
                >
                    <Upload size={14} aria-hidden="true" />
                    {currentUrl || edit.file ? 'Change' : 'Upload'}
                </button>
                <p className="gs-hint">{hint}</p>
                {edit.file ? <p className="gs-file-name">{edit.file.name}</p> : null}
                {error ? <p className="gs-error">{error}</p> : null}
                {currentUrl && !edit.file ? (
                    <label className="gs-logo-remove">
                        <input
                            type="checkbox"
                            checked={edit.remove}
                            disabled={disabled}
                            onChange={(event) => onEdit({ file: null, remove: event.target.checked })}
                        />
                        Remove this logo
                    </label>
                ) : null}
            </div>
        </div>
    );
}

export default function GymInformationCard({
    gym,
    form,
    options,
    errors,
    disabled,
    logoEdits,
    onChange,
    onLogoEdit,
}) {
    const fallbackDial = useMemo(() => {
        const match = (options.countries ?? []).find((country) => country.value === form.country);
        return match?.dial ?? '';
    }, [options.countries, form.country]);

    const phone = useMemo(
        () => splitPhone(form.phone, options.dialCodes ?? [], fallbackDial),
        [form.phone, options.dialCodes, fallbackDial]
    );

    const setPhone = (dial, rest) => {
        onChange('phone', [dial, rest].filter((part) => part !== '').join(' ').trim());
    };

    return (
        <Card
            id="gs-gym"
            title="Gym information"
            description="Basic details about your gym."
        >
            <div className="gs-identity">
                <div className="gs-logos">
                    <LogoSlot
                        label="Dark logo"
                        hint="Shown on light backgrounds."
                        tone="light"
                        currentUrl={gym.logoUrl}
                        edit={logoEdits.logo}
                        gym={gym}
                        disabled={disabled}
                        error={errors.logo}
                        onEdit={(edit) => onLogoEdit('logo', edit)}
                    />
                    <LogoSlot
                        label="Light logo"
                        hint="Shown on dark backgrounds. Without one, the dark logo is used."
                        tone="dark"
                        currentUrl={gym.lightLogoUrl}
                        edit={logoEdits.logo_light}
                        gym={gym}
                        disabled={disabled}
                        error={errors.logo_light}
                        onEdit={(edit) => onLogoEdit('logo_light', edit)}
                    />
                    <p className="gs-hint">PNG, JPG or WebP. Up to 2MB each.</p>
                </div>

                <div className="gs-grid">
                    <Field label="Gym name" htmlFor="gs-name" required error={errors.name}>
                        <TextInput
                            id="gs-name"
                            value={form.name}
                            disabled={disabled}
                            error={errors.name}
                            onChange={(value) => onChange('name', value)}
                        />
                    </Field>

                    <Field label="Gym email" htmlFor="gs-email" required error={errors.email}>
                        <TextInput
                            id="gs-email"
                            type="email"
                            value={form.email}
                            disabled={disabled}
                            error={errors.email}
                            onChange={(value) => onChange('email', value)}
                        />
                    </Field>

                    <Field label="Phone" htmlFor="gs-phone" error={errors.phone}>
                        <div className="gs-input-group">
                            <select
                                className="gs-dial"
                                aria-label="Dialling code"
                                value={phone.dial}
                                disabled={disabled}
                                onChange={(event) => setPhone(event.target.value, phone.rest)}
                            >
                                <option value="">—</option>
                                {(options.dialCodes ?? []).map((option) => (
                                    <option key={option.code} value={option.value}>
                                        {`${countryFlag(option.code)} ${option.value} ${option.label}`.trim()}
                                    </option>
                                ))}
                            </select>
                            <input
                                id="gs-phone"
                                className="gs-input"
                                type="tel"
                                value={phone.rest}
                                disabled={disabled}
                                placeholder="7700 900123"
                                onChange={(event) => setPhone(phone.dial, event.target.value)}
                            />
                        </div>
                    </Field>

                    <Field label="Website" htmlFor="gs-website" error={errors.website} hint="Include https://">
                        <div className="gs-input-group">
                            <span className="gs-input-icon"><Globe size={15} aria-hidden="true" /></span>
                            <TextInput
                                id="gs-website"
                                type="url"
                                value={form.website}
                                disabled={disabled}
                                error={errors.website}
                                placeholder="https://www.example.com"
                                onChange={(value) => onChange('website', value)}
                            />
                        </div>
                    </Field>

                    <Field
                        label="Address"
                        htmlFor="gs-address-1"
                        required
                        error={errors.address_line_1}
                        className="gs-span-2"
                    >
                        <div className="gs-input-group">
                            <span className="gs-input-icon"><MapPin size={15} aria-hidden="true" /></span>
                            <TextInput
                                id="gs-address-1"
                                value={form.address_line_1}
                                disabled={disabled}
                                error={errors.address_line_1}
                                placeholder="Street address"
                                onChange={(value) => onChange('address_line_1', value)}
                            />
                        </div>
                    </Field>

                    <Field label="Address line 2" htmlFor="gs-address-2" error={errors.address_line_2} className="gs-span-2">
                        <TextInput
                            id="gs-address-2"
                            value={form.address_line_2}
                            disabled={disabled}
                            error={errors.address_line_2}
                            onChange={(value) => onChange('address_line_2', value)}
                        />
                    </Field>

                    <Field label="City" htmlFor="gs-city" required error={errors.city}>
                        <TextInput
                            id="gs-city"
                            value={form.city}
                            disabled={disabled}
                            error={errors.city}
                            onChange={(value) => onChange('city', value)}
                        />
                    </Field>

                    <Field label="Postcode" htmlFor="gs-postcode" required error={errors.postcode}>
                        <TextInput
                            id="gs-postcode"
                            value={form.postcode}
                            disabled={disabled}
                            error={errors.postcode}
                            onChange={(value) => onChange('postcode', value)}
                        />
                    </Field>

                    <Field label="Timezone" htmlFor="gs-timezone" required error={errors.timezone}>
                        <Select
                            id="gs-timezone"
                            value={form.timezone}
                            disabled={disabled}
                            error={errors.timezone}
                            options={options.timezones ?? []}
                            onChange={(value) => onChange('timezone', value)}
                        />
                    </Field>

                    <Field
                        label="Currency"
                        htmlFor="gs-currency"
                        required
                        hint="Your membership plans switch to this currency too. If members already pay you in the current currency, the plans are not switched. Contact support to switch them."
                        error={errors.currency}
                    >
                        <Select
                            id="gs-currency"
                            value={form.currency}
                            disabled={disabled}
                            error={errors.currency}
                            options={options.currencies ?? []}
                            onChange={(value) => onChange('currency', value)}
                        />
                    </Field>
                </div>
            </div>
        </Card>
    );
}
