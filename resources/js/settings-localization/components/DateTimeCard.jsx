import React from 'react';
import { Card, Field, Note, Select } from './ui.jsx';

export default function DateTimeCard({ form, options, errors, disabled, onPreferenceChange, onChange }) {
    return (
        <Card
            id="lz-date-time"
            title="Date & time format"
            description="How dates and times are written across your gym."
        >
            <div className="lz-stack">
                <Field label="Date format" htmlFor="lz-date-format" error={errors['preferences.date_format']}>
                    <Select
                        id="lz-date-format"
                        value={form.preferences.date_format}
                        disabled={disabled}
                        error={errors['preferences.date_format']}
                        options={options.dateFormats ?? []}
                        onChange={(value) => onPreferenceChange('date_format', value)}
                    />
                </Field>

                <Field label="Time format" htmlFor="lz-time-format" error={errors['preferences.time_format']}>
                    <Select
                        id="lz-time-format"
                        value={form.preferences.time_format}
                        disabled={disabled}
                        error={errors['preferences.time_format']}
                        options={options.timeFormats ?? []}
                        onChange={(value) => onPreferenceChange('time_format', value)}
                    />
                </Field>

                <Field label="Week starts on" htmlFor="lz-week-start" error={errors['preferences.week_starts_on']}>
                    <Select
                        id="lz-week-start"
                        value={form.preferences.week_starts_on}
                        disabled={disabled}
                        error={errors['preferences.week_starts_on']}
                        options={options.weekStarts ?? []}
                        onChange={(value) => onPreferenceChange('week_starts_on', value)}
                    />
                </Field>

                <Field label="Timezone" htmlFor="lz-timezone" error={errors.timezone}>
                    <Select
                        id="lz-timezone"
                        value={form.timezone}
                        disabled={disabled}
                        error={errors.timezone}
                        options={options.timezones ?? []}
                        onChange={(value) => onChange('timezone', value)}
                    />
                </Field>

                <Note tone="blue">
                    Date, time and week-start are shared with the General page — both edit the same values.
                </Note>
            </div>
        </Card>
    );
}
