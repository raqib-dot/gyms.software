import React from 'react';
import { Field, Form, Switch } from './ui';

export default function PayPalPanel({ form, errors, csrf }) {
    const labels = form.labels;

    return (
        <div className="si-stack">
            <Form action={form.action} method="PUT" csrf={csrf} className="si-stack">
                <div className="si-panel">
                    <div className="si-toggle-row">
                        <div>
                            <p className="si-panel-title">{labels.enableTitle}</p>
                            <p className="si-panel-sub">{labels.enableHelp}</p>
                        </div>
                        <Switch name="enabled" defaultChecked={form.values.enabled} label={labels.enableTitle} />
                    </div>
                </div>

                <div className="si-grid2">
                    <Field label={labels.clientId} error={errors.client_id}>
                        <input
                            name="client_id"
                            defaultValue={form.values.client_id}
                            className="form-input"
                            placeholder={labels.clientId}
                        />
                    </Field>
                    <Field label={labels.secret} error={errors.secret}>
                        <input
                            name="secret"
                            defaultValue={form.values.secret}
                            className="form-input"
                            placeholder={labels.secret}
                            autoComplete="off"
                        />
                    </Field>
                    <Field label={labels.environment} error={errors.environment}>
                        <select name="environment" defaultValue={form.values.environment} className="form-input">
                            <option value="sandbox">{labels.sandbox}</option>
                            <option value="live">{labels.live}</option>
                        </select>
                    </Field>
                </div>

                <div className="si-actions-row" style={{ justifyContent: 'flex-end' }}>
                    <button type="submit" className="btn btn-primary">{labels.save}</button>
                </div>
            </Form>

            <Form action={form.testAction} method="POST" csrf={csrf} className="si-actions-row" style={{ justifyContent: 'flex-end' }}>
                <button type="submit" className="btn-secondary">{labels.test}</button>
            </Form>
        </div>
    );
}
