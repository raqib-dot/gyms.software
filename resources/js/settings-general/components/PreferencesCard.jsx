import React, { useMemo } from 'react';
import { Card, Field, Select, countryFlag } from './ui.jsx';

export default function PreferencesCard({ form, options, errors, disabled, onChange, onPreferenceChange }) {
    const countries = useMemo(
        () => (options.countries ?? []).map((country) => ({
            value: country.value,
            label: `${countryFlag(country.value)} ${country.label}`.trim(),
        })),
        [options.countries]
    );

    return (
        <Card
            id="gs-preferences"
            title="Default preferences"
            description="How dates, times and language are shown across your gym."
        >
            <div className="gs-grid">
                <Field label="Date format" htmlFor="gs-date-format" error={errors['preferences.date_format']}>
                    <Select
                        id="gs-date-format"
                        value={form.preferences.date_format}
                        disabled={disabled}
                        options={options.dateFormats ?? []}
                        onChange={(value) => onPreferenceChange('date_format', value)}
                    />
                </Field>

                <Field label="Time format" htmlFor="gs-time-format" error={errors['preferences.time_format']}>
                    <Select
                        id="gs-time-format"
                        value={form.preferences.time_format}
                        disabled={disabled}
                        options={options.timeFormats ?? []}
                        onChange={(value) => onPreferenceChange('time_format', value)}
                    />
                </Field>

                <Field label="Language" htmlFor="gs-locale" required error={errors.locale}>
                    <Select
                        id="gs-locale"
                        value={form.locale}
                        disabled={disabled}
                        error={errors.locale}
                        options={options.locales ?? []}
                        onChange={(value) => onChange('locale', value)}
                    />
                </Field>

                <Field
                    label="Country"
                    htmlFor="gs-country"
                    required
                    error={errors.country}
                    hint="Sets your address country and which payment providers you can use."
                >
                    <Select
                        id="gs-country"
                        value={form.country}
                        disabled={disabled}
                        error={errors.country}
                        options={countries}
                        onChange={(value) => onChange('country', value)}
                    />
                </Field>

                <Field label="Week starts on" htmlFor="gs-week-start" error={errors['preferences.week_starts_on']}>
                    <Select
                        id="gs-week-start"
                        value={form.preferences.week_starts_on}
                        disabled={disabled}
                        options={options.weekStarts ?? []}
                        onChange={(value) => onPreferenceChange('week_starts_on', value)}
                    />
                </Field>
            </div>
        </Card>
    );
}
