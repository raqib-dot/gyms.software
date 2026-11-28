import React from 'react';
import { ChartColumn } from 'lucide-react';
import { Field, Form, Pill } from './ui';

export default function GoogleAnalyticsCard({ analytics, errors, csrf }) {
    if (!analytics) {
        return null;
    }

    const form = analytics.form;

    return (
        <section id="google-analytics-integration" className="si-section">
            <article className="si-card">
                <div className="si-card-head">
                    <div className="si-card-id">
                        <span className="si-card-logo">
                            <ChartColumn size={22} aria-hidden="true" />
                        </span>
                        <div className="si-card-title-wrap">
                            <div className="si-card-title-row">
                                <h3>{analytics.title}</h3>
                                <Pill tone={analytics.statusTone} dot>{analytics.statusLabel}</Pill>
                            </div>
                            <p className="si-card-sub">{analytics.subtitle}</p>
                        </div>
                    </div>
                </div>

                <div className="si-card-body">
                    {analytics.notice ? (
                        <div className="si-banner is-amber">
                            <p>
                                {analytics.notice}
                                {analytics.websiteUrl ? (
                                    <>
                                        {' '}
                                        <a href={analytics.websiteUrl}>{analytics.websiteLabel}</a>
                                    </>
                                ) : null}
                            </p>
                        </div>
                    ) : null}

                    <Form action={form.action} method="PUT" csrf={csrf} className="si-stack">
                        <Field
                            label={form.labels.measurementId}
                            help={form.labels.help}
                            error={errors.google_analytics_measurement_id}
                        >
                            <input
                                name="google_analytics_measurement_id"
                                defaultValue={form.measurementId}
                                className="form-input si-mono"
                                placeholder="G-XXXXXXXXXX"
                                autoComplete="off"
                                spellCheck={false}
                                maxLength={32}
                            />
                        </Field>

                        <p className="si-foot-note">{analytics.coverage}</p>

                        <div className="si-actions-row" style={{ justifyContent: 'flex-end' }}>
                            <button type="submit" className="btn btn-primary">{form.labels.save}</button>
                        </div>
                    </Form>
                </div>
            </article>
        </section>
    );
}
