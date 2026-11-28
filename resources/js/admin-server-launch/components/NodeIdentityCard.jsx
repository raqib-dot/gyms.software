import React from 'react';
import { Globe, Users } from 'lucide-react';
import { Field, NumberInput, SectionCard, SelectInput, TextInput } from '../../admin-server-node-edit/components/fields';
import { NAME_MAX, sanitizeName, sanitizeSubdomain } from '../form';

export default function NodeIdentityCard({ form, errors, baseDomain, regionOptions, regionSuggested, onChange }) {
    const regions = [{ value: '', label: 'Not set' }, ...regionOptions];
    const nameLength = form.name.length;

    return (
        <SectionCard step="1" title="Node Identity" subtitle="Name, address and tenancy for the new node">
            <Field
                label={<span className="sne-label-row">Node Name <small>{nameLength} / {NAME_MAX}</small></span>}
                name="name"
                required
                errors={errors}
                hint="Letters, numbers and spaces. Used as the server label everywhere in the admin."
            >
                {({ hintId, errorId }) => (
                    <TextInput
                        name="name"
                        value={form.name}
                        onChange={(field, value) => onChange(field, sanitizeName(value))}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                        placeholder="e.g. UK London Node 1"
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <Field
                label="Node Subdomain"
                name="node_subdomain"
                required
                errors={errors}
                hint={form.node_subdomain ? `The node will answer at https://${form.node_subdomain}.${baseDomain}` : `Lowercase letters, numbers and hyphens. Becomes <subdomain>.${baseDomain}`}
            >
                {({ hintId, errorId }) => (
                    <>
                        <TextInput
                            name="node_subdomain"
                            value={form.node_subdomain}
                            onChange={(field, value) => onChange(field, sanitizeSubdomain(value))}
                            maxLength={80}
                            autoComplete="off"
                            spellCheck={false}
                            placeholder="uk-london-1"
                            aria-describedby={errorId || hintId}
                        />
                        <span className="sne-control-suffix" aria-hidden="true">.{baseDomain}</span>
                    </>
                )}
            </Field>

            <div className="sne-two-col">
                <Field
                    label="Cluster Region"
                    name="region"
                    errors={errors}
                    icon={Globe}
                    hint={regionSuggested ? 'Filled from the Vultr region. Change it if needed.' : 'Used to place gyms near their members.'}
                >
                    {({ hintId, errorId }) => (
                        <SelectInput
                            name="region"
                            value={form.region}
                            onChange={onChange}
                            options={regions}
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>

                <Field
                    label="Max Tenants"
                    name="max_tenants"
                    errors={errors}
                    icon={Users}
                    hint="Leave empty for unlimited."
                >
                    {({ hintId, errorId }) => (
                        <NumberInput
                            name="max_tenants"
                            value={form.max_tenants}
                            onChange={onChange}
                            min={1}
                            max={100000}
                            placeholder="Unlimited"
                            aria-describedby={errorId || hintId}
                        />
                    )}
                </Field>
            </div>

            <label className="sne-check">
                <input
                    type="checkbox"
                    name="is_default_assignment"
                    checked={Boolean(form.is_default_assignment)}
                    onChange={(event) => onChange('is_default_assignment', event.target.checked)}
                />
                <span className="sne-check-copy">
                    <span className="sne-check-title">Eligible for default tenant assignment</span>
                    <span className="sne-check-hint">New gyms without a chosen server can be placed on this node once it is healthy.</span>
                </span>
            </label>
        </SectionCard>
    );
}
