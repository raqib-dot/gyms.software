import React from 'react';
import { Cloud, Cpu, Globe, MonitorCog, Settings2 } from 'lucide-react';
import { Field, SectionCard, SelectInput, TextInput } from '../../admin-server-node-edit/components/fields';

const formatCost = (cost) => {
    if (cost === null || cost === undefined || cost === '') {
        return null;
    }
    const number = Number(cost);
    return Number.isFinite(number) ? `$${number}/mo` : null;
};

/**
 * Select when the Vultr catalogue loaded, plain text input when it did not, so a
 * launch is still possible with manual ids.
 */
function CatalogField({ name, label, hint, icon, errors, value, options, placeholder, emptyLabel, onChange, valueLabel }) {
    const hasOptions = options.length > 0;
    const known = hasOptions && options.some((option) => option.value === value);
    const selectOptions = [{ value: '', label: emptyLabel }, ...options];
    if (hasOptions && value && !known) {
        selectOptions.push({ value, label: `${value} (not in catalogue)` });
    }

    return (
        <Field label={label} name={name} required errors={errors} icon={icon} hint={hint}>
            {({ hintId, errorId }) => (hasOptions ? (
                <SelectInput
                    name={name}
                    value={value}
                    onChange={onChange}
                    options={selectOptions}
                    aria-describedby={errorId || hintId}
                />
            ) : (
                <TextInput
                    name={name}
                    value={value}
                    onChange={onChange}
                    placeholder={placeholder}
                    autoComplete="off"
                    spellCheck={false}
                    aria-describedby={errorId || hintId}
                />
            ))}
        </Field>
    );
}

export default function VultrProvisioningCard({ form, errors, catalog, accounts, onChange, settingsHint }) {
    const regions = (catalog.regions || []).map((region) => ({
        value: region.id,
        label: region.city ? `${region.id} — ${region.city}` : region.id,
    }));
    const plans = (catalog.plans || []).map((plan) => {
        const cost = formatCost(plan.monthly_cost);
        return { value: plan.id, label: cost ? `${plan.id} — ${cost}` : plan.id };
    });
    const operatingSystems = (catalog.operatingSystems || []).map((os) => ({
        value: os.id,
        label: os.name ? `${os.id} — ${os.name}` : os.id,
    }));
    const accountOptions = [
        { value: '', label: accounts.length ? 'Select account' : 'No Vultr accounts configured' },
        ...accounts.map((account) => ({ value: account.id, label: account.label ? `${account.label} (${account.id})` : account.id })),
    ];

    return (
        <SectionCard step="2" title="Vultr Provisioning" subtitle="Account, location, size and image for the new server">
            <Field
                label="Vultr Account"
                name="vultr_account_id"
                required
                errors={errors}
                icon={Cloud}
                hint={settingsHint}
            >
                {({ hintId, errorId }) => (
                    <SelectInput
                        name="vultr_account_id"
                        value={form.vultr_account_id}
                        onChange={onChange}
                        options={accountOptions}
                        disabled={accounts.length === 0}
                        aria-describedby={errorId || hintId}
                    />
                )}
            </Field>

            <CatalogField
                name="vultr_region"
                label="Vultr Region"
                icon={Globe}
                errors={errors}
                value={form.vultr_region}
                options={regions}
                onChange={onChange}
                emptyLabel="Select region"
                placeholder="e.g. lhr"
                hint={regions.length ? `${regions.length} locations from the Vultr API.` : 'Vultr location id, e.g. lhr for London.'}
            />

            <CatalogField
                name="vultr_plan"
                label="Vultr Plan"
                icon={Cpu}
                errors={errors}
                value={form.vultr_plan}
                options={plans}
                onChange={onChange}
                emptyLabel="Select plan"
                placeholder="e.g. vc2-1c-1gb"
                hint="Start small; the node can be resized in Vultr later."
            />

            <CatalogField
                name="vultr_os_id"
                label="Operating System"
                icon={MonitorCog}
                errors={errors}
                value={form.vultr_os_id}
                options={operatingSystems}
                onChange={onChange}
                emptyLabel="Select OS"
                placeholder="e.g. 2284"
                hint="Vultr image id. Ubuntu 24.04 is 2284."
            />

            {catalog.loadError ? (
                <p className="sne-inline-note is-warn">
                    <Settings2 size={13} aria-hidden="true" />
                    {catalog.loadError}
                </p>
            ) : null}
        </SectionCard>
    );
}
