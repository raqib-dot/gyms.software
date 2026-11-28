import React, { useMemo, useState } from 'react';
import { Server } from 'lucide-react';
import { SectionCard, Switch, TextAreaField, TextField } from './ui';

let vultrRowKey = 0;

const toRow = (account = {}) => ({
    key: `vultr-${vultrRowKey += 1}`,
    id: account.id ?? '',
    label: account.label ?? '',
    default_region: account.default_region ?? '',
    default_plan: account.default_plan ?? '',
    default_os_id: account.default_os_id ?? '',
    ssh_key_id: account.ssh_key_id ?? '',
    hasStoredToken: account.has_token === true || account.has_token === 1 || account.has_token === '1'
        || (typeof account.has_token === 'string' && account.has_token.toLowerCase() === 'true'),
});

const toOptional = (value) => {
    const cleaned = String(value ?? '').trim();
    return cleaned === '' ? null : cleaned;
};

// Serialize builder rows to the same JSON contract the old blade produced for
// launch_vultr_accounts_json (keep_token flags preserved for stored tokens).
const serializeRows = (rows) => rows
    .map((row) => {
        const id = String(row.id ?? '').trim();
        const label = String(row.label ?? '').trim();
        const defaultRegion = toOptional(row.default_region);
        const defaultPlan = toOptional(row.default_plan);
        const defaultOsId = toOptional(row.default_os_id);
        const sshKeyId = toOptional(row.ssh_key_id);

        const hasAnyValue = id !== '' || label !== '' || row.hasStoredToken
            || defaultRegion !== null || defaultPlan !== null || defaultOsId !== null || sshKeyId !== null;
        if (!hasAnyValue) {
            return null;
        }

        const account = {
            id,
            label,
            default_region: defaultRegion,
            default_plan: defaultPlan,
            default_os_id: defaultOsId,
            ssh_key_id: sshKeyId,
        };

        if (row.hasStoredToken) {
            account.keep_token = true;
        }

        return account;
    })
    .filter(Boolean);

export default function LaunchAutomationCard({ section, errors, csrf }) {
    const seed = Array.isArray(section.vultrAccounts) ? section.vultrAccounts : [];
    const [rows, setRows] = useState(() => (seed.length > 0 ? seed.map(toRow) : [toRow()]));

    const serialized = useMemo(() => serializeRows(rows), [rows]);
    const serializedJson = useMemo(() => JSON.stringify(serialized), [serialized]);

    const updateRow = (key, name, value) => {
        setRows((current) => current.map((row) => (row.key === key ? { ...row, [name]: value } : row)));
    };

    const removeRow = (key) => {
        setRows((current) => current.filter((row) => row.key !== key));
    };

    return (
        <SectionCard
            section={section}
            icon={<Server size={22} aria-hidden="true" />}
            csrf={csrf}
            headerRight={null}
            footer={(
                <>
                    <span className="pi-foot-note">Used when launching new cluster server nodes.</span>
                    <div className="pi-card-foot-links">
                        {section.testActions.map((test) => (
                            <button key={test.label} type="submit" formAction={test.action} formNoValidate className="btn-secondary">
                                {test.label}
                            </button>
                        ))}
                        <button type="submit" className="btn btn-primary">Save Launch Automation Settings</button>
                    </div>
                </>
            )}
        >
            <div className="pi-grid2">
                <TextField
                    name="launch_nodepanel_base_url"
                    label="NodePanel Base URL"
                    value={section.values.launch_nodepanel_base_url}
                    error={errors.launch_nodepanel_base_url}
                />
                <TextField
                    name="launch_nodepanel_api_token"
                    label="NodePanel API Token"
                    type="password"
                    value={section.values.launch_nodepanel_api_token}
                    error={errors.launch_nodepanel_api_token}
                    clearName="launch_nodepanel_api_token_clear"
                    clearLabel="Clear stored NodePanel token"
                />
                <TextField
                    name="launch_vultr_shared_api_token"
                    label="Vultr API Token (Shared)"
                    type="password"
                    value={section.values.launch_vultr_shared_api_token}
                    error={errors.launch_vultr_shared_api_token}
                    clearName="launch_vultr_shared_api_token_clear"
                    clearLabel="Clear shared Vultr token"
                />
                <TextField
                    name="launch_github_api_token"
                    label="GitHub API Token"
                    type="password"
                    value={section.values.launch_github_api_token}
                    error={errors.launch_github_api_token}
                    clearName="launch_github_api_token_clear"
                    clearLabel="Clear stored GitHub token"
                />
                <TextField
                    name="launch_github_default_repo_owner"
                    label="Default GitHub Repo Owner"
                    value={section.values.launch_github_default_repo_owner}
                    error={errors.launch_github_default_repo_owner}
                />
                <TextField
                    name="launch_github_default_repo_name"
                    label="Default GitHub Repo"
                    value={section.values.launch_github_default_repo_name}
                    error={errors.launch_github_default_repo_name}
                />
                <TextField
                    name="launch_github_default_repo_branch"
                    label="Default Branch"
                    value={section.values.launch_github_default_repo_branch}
                    error={errors.launch_github_default_repo_branch}
                />
                <TextField
                    name="launch_bootstrap_ssh_username"
                    label="Bootstrap SSH Username"
                    value={section.values.launch_bootstrap_ssh_username}
                    error={errors.launch_bootstrap_ssh_username}
                />
                <TextAreaField
                    name="launch_bootstrap_ssh_private_key"
                    label="Bootstrap SSH Private Key"
                    value={section.values.launch_bootstrap_ssh_private_key}
                    error={errors.launch_bootstrap_ssh_private_key}
                    clearName="launch_bootstrap_ssh_private_key_clear"
                    clearLabel="Clear stored SSH private key"
                />
            </div>

            <div className="pi-panel">
                <p className="pi-panel-title">NodePanel defaults</p>
                <div className="pi-grid3" style={{ marginTop: 10 }}>
                    <TextField
                        name="launch_nodepanel_default_site_type"
                        label="Site Type"
                        value={section.values.launch_nodepanel_default_site_type}
                        error={errors.launch_nodepanel_default_site_type}
                    />
                    <TextField
                        name="launch_nodepanel_default_php_version"
                        label="PHP Version"
                        value={section.values.launch_nodepanel_default_php_version}
                        error={errors.launch_nodepanel_default_php_version}
                    />
                    <TextField
                        name="launch_nodepanel_default_database_engine"
                        label="Database Engine"
                        value={section.values.launch_nodepanel_default_database_engine}
                        error={errors.launch_nodepanel_default_database_engine}
                    />
                </div>
            </div>

            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">Launch a node for each paid signup</p>
                        <p className="pi-panel-sub">
                            When on, a gym gets its own Vultr node in the location its owner picks during onboarding,
                            once the signup payment has gone through. Needs a Vultr account with an SSH key id below.
                        </p>
                    </div>
                    <Switch name="launch_auto_enabled" defaultChecked={Boolean(section.autoLaunchEnabled)} label="Launch a node for each paid signup" />
                </div>
                <div className="pi-grid3" style={{ marginTop: 10 }}>
                    <TextField
                        name="launch_auto_vultr_account_id"
                        label="Vultr Account ID (blank = first account)"
                        value={section.values.launch_auto_vultr_account_id}
                        error={errors.launch_auto_vultr_account_id}
                    />
                    <TextField
                        name="launch_auto_plan"
                        label="Plan (vc2-1c-1gb = $5/month)"
                        value={section.values.launch_auto_plan}
                        error={errors.launch_auto_plan}
                    />
                    <TextField
                        name="launch_auto_os_id"
                        label="OS ID (blank = account default)"
                        value={section.values.launch_auto_os_id}
                        error={errors.launch_auto_os_id}
                    />
                </div>
            </div>

            <div className="pi-panel">
                <div className="pi-toggle-row">
                    <div>
                        <p className="pi-panel-title">Vultr Accounts Builder</p>
                        <p className="pi-panel-sub">
                            ID identifies the account for launches, Label is display-only, and Region/Plan/OS/SSH defaults
                            prefill the launch flow.
                        </p>
                    </div>
                    <button type="button" className="btn-secondary" onClick={() => setRows((current) => [...current, toRow()])}>
                        Add Vultr Account
                    </button>
                </div>

                <input type="hidden" name="launch_vultr_accounts_json" value={serializedJson} />

                <div className="pi-table-wrap pi-builder-table" style={{ marginTop: 12 }}>
                    <div className="pi-table-scroll">
                        <table className="pi-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Label</th>
                                    <th>Default Region</th>
                                    <th>Default Plan</th>
                                    <th>OS ID</th>
                                    <th>SSH Key ID</th>
                                    <th style={{ textAlign: 'right' }}>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((row) => (
                                    <tr key={row.key}>
                                        <td><input value={row.id} placeholder="uk-main" onChange={(e) => updateRow(row.key, 'id', e.target.value)} /></td>
                                        <td><input value={row.label} placeholder="UK Main" onChange={(e) => updateRow(row.key, 'label', e.target.value)} /></td>
                                        <td>
                                            <input
                                                value={row.default_region}
                                                placeholder="lhr"
                                                list="launch-vultr-region-options"
                                                onChange={(e) => updateRow(row.key, 'default_region', e.target.value)}
                                            />
                                        </td>
                                        <td>
                                            <input
                                                value={row.default_plan}
                                                placeholder="vc2-1c-1gb"
                                                list="launch-vultr-plan-options"
                                                onChange={(e) => updateRow(row.key, 'default_plan', e.target.value)}
                                            />
                                        </td>
                                        <td><input value={row.default_os_id} placeholder="2284" onChange={(e) => updateRow(row.key, 'default_os_id', e.target.value)} /></td>
                                        <td><input value={row.ssh_key_id} placeholder="12345" onChange={(e) => updateRow(row.key, 'ssh_key_id', e.target.value)} /></td>
                                        <td style={{ textAlign: 'right' }}>
                                            <button type="button" className="btn-secondary" onClick={() => removeRow(row.key)}>Remove</button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                <datalist id="launch-vultr-region-options">
                    {section.vultrRegionOptions.map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </datalist>
                <datalist id="launch-vultr-plan-options">
                    {section.vultrPlanOptions.map((plan) => (
                        <option key={plan} value={plan} />
                    ))}
                </datalist>

                <details style={{ marginTop: 12 }}>
                    <summary className="pi-panel-title" style={{ cursor: 'pointer' }}>Generated JSON preview</summary>
                    <textarea className="pi-json-preview" rows={7} readOnly value={JSON.stringify(serialized, null, 2)} style={{ marginTop: 8 }} />
                </details>
            </div>
        </SectionCard>
    );
}
