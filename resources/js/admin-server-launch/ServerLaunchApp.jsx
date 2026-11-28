import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ArrowLeft, CircleHelp, ListChecks, Rocket, ServerCog } from 'lucide-react';
import { requestJson } from '../admin-server-node-edit/api';
import { showToast } from '../admin-server-node-edit/form';
import FooterBar from '../admin-server-node-edit/components/FooterBar';
import NodeIdentityCard from './components/NodeIdentityCard';
import VultrProvisioningCard from './components/VultrProvisioningCard';
import LaunchSummaryCard from './components/LaunchSummaryCard';
import OptionsCard from './components/OptionsCard';
import HowItWorksDialog from './components/HowItWorksDialog';
import {
    asString,
    buildFormState,
    FIELD_ORDER,
    OPTIONAL_FIELDS,
    readiness as computeReadiness,
    subdomainFromName,
    toBackendPayload,
    validateLaunchForm,
} from './form';

const focusFirstError = (errorMap, openOptions) => {
    const first = FIELD_ORDER.find((name) => errorMap[name]);
    if (!first) {
        return;
    }
    if (OPTIONAL_FIELDS.includes(first)) {
        openOptions?.();
    }
    window.setTimeout(() => {
        const target = document.getElementById(first);
        target?.focus?.();
        target?.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    }, 30);
};

export default function ServerLaunchApp({ payload = {} }) {
    const routes = payload.routes || {};
    const catalog = payload.catalog || {};
    const accounts = payload.vultrAccounts || [];
    const accountDefaults = payload.vultrAccountDefaults || {};
    const repoDefaults = payload.repoDefaults || {};
    const launchDefaults = payload.launchDefaults || {};
    const regionOptions = payload.regionOptions || [];
    const vultrRegionMap = payload.vultrRegionMap || {};
    const baseDomain = asString(payload.cloudflareBaseDomain) || 'gyms.software';

    const [form, setForm] = useState(() => buildFormState(payload.form));
    const [errors, setErrors] = useState({});
    const [launching, setLaunching] = useState(false);
    const [redirecting, setRedirecting] = useState(false);
    const [optionsOpen, setOptionsOpen] = useState(false);
    const [howOpen, setHowOpen] = useState(false);
    // Track which values were auto-filled so we only overwrite what the admin has not typed.
    const autoRef = useRef({ subdomain: '', region: '' });
    const previousAccountRef = useRef(asString(payload.form?.vultr_account_id).trim());

    const clearError = useCallback((name) => {
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];
            return next;
        });
    }, []);

    const setField = useCallback((name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        clearError(name);
    }, [clearError]);

    // Node name → suggested subdomain, until the admin edits the subdomain themselves.
    const setName = (value) => {
        setForm((current) => {
            const next = { ...current, name: value };
            const suggested = subdomainFromName(value);
            if (current.node_subdomain === '' || current.node_subdomain === autoRef.current.subdomain) {
                next.node_subdomain = suggested;
                autoRef.current.subdomain = suggested;
            }
            return next;
        });
        clearError('name');
    };

    // Vultr region → cluster region suggestion, until the admin picks one themselves.
    const setVultrRegion = (value) => {
        setForm((current) => {
            const next = { ...current, vultr_region: value };
            const suggested = vultrRegionMap[String(value).toLowerCase()] || '';
            if ((current.region === '' || current.region === autoRef.current.region) && suggested) {
                next.region = suggested;
                autoRef.current.region = suggested;
            }
            return next;
        });
        clearError('vultr_region');
    };

    // Account change swaps in that account's defaults for fields still holding the previous defaults.
    const setAccount = (accountId) => {
        const normalize = (value) => asString(value).trim();
        const defaultsFor = (id) => {
            const resolved = accountDefaults[id] || {};
            return { region: normalize(resolved.region), plan: normalize(resolved.plan), osId: normalize(resolved.os_id) };
        };
        const previous = defaultsFor(previousAccountRef.current);
        const next = defaultsFor(accountId);
        previousAccountRef.current = normalize(accountId);

        setForm((current) => {
            const merged = { ...current, vultr_account_id: accountId };
            if ((normalize(current.vultr_region) === '' || normalize(current.vultr_region) === previous.region) && next.region !== '') {
                merged.vultr_region = next.region;
                const suggested = vultrRegionMap[next.region.toLowerCase()] || '';
                if ((current.region === '' || current.region === autoRef.current.region) && suggested) {
                    merged.region = suggested;
                    autoRef.current.region = suggested;
                }
            }
            if ((normalize(current.vultr_plan) === '' || normalize(current.vultr_plan) === previous.plan) && next.plan !== '') {
                merged.vultr_plan = next.plan;
            }
            if ((normalize(current.vultr_os_id) === '' || normalize(current.vultr_os_id) === previous.osId) && next.osId !== '') {
                merged.vultr_os_id = next.osId;
            }
            return merged;
        });
        clearError('vultr_account_id');
    };

    const handleChange = useCallback((name, value) => {
        if (name === 'name') {
            setName(value);
        } else if (name === 'vultr_region') {
            setVultrRegion(value);
        } else if (name === 'vultr_account_id') {
            setAccount(value);
        } else {
            if (name === 'node_subdomain') {
                autoRef.current.subdomain = '';
            }
            if (name === 'region') {
                autoRef.current.region = '';
            }
            setField(name, value);
        }
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [setField]);

    // Prefill the cluster region for the default Vultr region on first render.
    useEffect(() => {
        const suggested = vultrRegionMap[form.vultr_region.toLowerCase()] || '';
        if (form.region === '' && suggested) {
            autoRef.current.region = suggested;
            setForm((current) => ({ ...current, region: suggested }));
        }
    // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const readiness = useMemo(() => computeReadiness(form), [form]);
    const dirty = useMemo(() => form.name !== '' || form.node_subdomain !== '', [form.name, form.node_subdomain]);

    useEffect(() => {
        if (!dirty || redirecting) {
            return undefined;
        }
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty, redirecting]);

    const launch = async () => {
        if (launching || redirecting) {
            return;
        }
        const clientErrors = validateLaunchForm(form);
        if (Object.keys(clientErrors).length > 0) {
            setErrors(clientErrors);
            focusFirstError(clientErrors, () => setOptionsOpen(true));
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setLaunching(true);
        try {
            const response = await requestJson(routes.store, { method: 'POST', data: toBackendPayload(form) });
            setErrors({});
            setRedirecting(true);
            showToast(response?.message || 'Node launch queued.');
            window.setTimeout(() => {
                window.location.assign(response?.redirectUrl || routes.launches || routes.index || '/admin/servers');
            }, 300);
        } catch (error) {
            const serverErrors = error?.errors && typeof error.errors === 'object' ? error.errors : {};
            setErrors(serverErrors);
            if (Object.keys(serverErrors).length > 0) {
                focusFirstError(serverErrors, () => setOptionsOpen(true));
            }
            showToast(error?.message || 'The launch could not be queued.', 'error');
            setLaunching(false);
        }
    };

    const handleSubmit = (event) => {
        event?.preventDefault?.();
        void launch();
    };

    useEffect(() => {
        const onKey = (event) => {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
                event.preventDefault();
                handleSubmit();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    const noAccounts = accounts.length === 0;

    return (
        <form className="admin-server-node-edit admin-server-launch" onSubmit={handleSubmit} noValidate>
            <header className="sne-header">
                <div className="sne-header-titles">
                    <div className="sne-title-row">
                        <h1>{payload.meta?.title || 'Launch New Node'}</h1>
                        <span className="sne-badge is-blue">
                            <Rocket size={12} aria-hidden="true" />
                            Automated
                        </span>
                    </div>
                    <p className="sne-subtitle">
                        {payload.meta?.subtitle || 'Provision a new Vultr node, wire it to NodePanel, deploy from GitHub, and register it in the cluster.'}
                    </p>
                </div>
                <div className="sne-header-actions">
                    <a className="sne-btn sne-btn-outline" href={routes.index || '/admin/servers'}>
                        <ArrowLeft size={15} aria-hidden="true" />
                        Server Nodes
                    </a>
                    {routes.launches ? (
                        <a className="sne-btn sne-btn-outline" href={routes.launches}>
                            <ListChecks size={15} aria-hidden="true" />
                            Node Launches
                        </a>
                    ) : null}
                    <button type="button" className="sne-btn sne-btn-outline" onClick={() => setHowOpen(true)}>
                        <CircleHelp size={15} aria-hidden="true" />
                        How it works
                    </button>
                </div>
            </header>

            {noAccounts ? (
                <div className="sne-banner is-warn" role="alert">
                    <ServerCog size={16} aria-hidden="true" />
                    <p>
                        No Vultr account is configured, so a launch cannot start. Add one under Settings → Integrations → Launch automation
                        {routes.register ? <>, or <a href={routes.register}>register a server you already have</a>.</> : '.'}
                    </p>
                </div>
            ) : null}

            <div className="sne-grid">
                <NodeIdentityCard
                    form={form}
                    errors={errors}
                    baseDomain={baseDomain}
                    regionOptions={regionOptions}
                    regionSuggested={form.region !== '' && form.region === autoRef.current.region}
                    onChange={handleChange}
                />
                <VultrProvisioningCard
                    form={form}
                    errors={errors}
                    catalog={catalog}
                    accounts={accounts}
                    onChange={handleChange}
                    settingsHint="Token and defaults come from Admin Settings."
                />
                <LaunchSummaryCard
                    form={form}
                    catalog={catalog}
                    baseDomain={baseDomain}
                    launchDefaults={launchDefaults}
                    repoDefaults={repoDefaults}
                    readiness={readiness}
                />
            </div>

            <OptionsCard
                form={form}
                errors={errors}
                repoDefaults={repoDefaults}
                onChange={handleChange}
                open={optionsOpen}
                onToggle={() => setOptionsOpen((current) => !current)}
            />

            <FooterBar
                saving={launching || redirecting}
                dirty={false}
                cancelHref={routes.index || '/admin/servers'}
                submitLabel="Launch Node"
                savingLabel={redirecting ? 'Opening status page…' : 'Queueing…'}
                hint="The launch runs as a queued job. You will be taken to a status page that tracks each step; every launch is logged."
                icon={Rocket}
            />

            <HowItWorksDialog open={howOpen} launchDefaults={launchDefaults} onClose={() => setHowOpen(false)} />
        </form>
    );
}
