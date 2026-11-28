import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { updateServerNode } from './api';
import {
    buildFormState,
    focusFirstError,
    serialiseForm,
    showToast,
    toBackendPayload,
    validateForm,
} from './form';
import HeaderBar from './components/HeaderBar';
import NodeInformationCard from './components/NodeInformationCard';
import OperationalSettingsCard from './components/OperationalSettingsCard';
import SystemInformationCard from './components/SystemInformationCard';
import AdvancedConfigCard from './components/AdvancedConfigCard';
import FooterBar from './components/FooterBar';

export default function ServerNodeEditApp({ initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [form, setForm] = useState(() => buildFormState(initialPayload?.node ?? {}));
    const [savedSnapshot, setSavedSnapshot] = useState(() => serialiseForm(buildFormState(initialPayload?.node ?? {})));
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const [nowMs, setNowMs] = useState(() => Date.now());
    const [advancedOpen, setAdvancedOpen] = useState(() => {
        const node = initialPayload?.node ?? {};
        return Boolean(node.dataCenter || node.availabilityZone || node.internalIp || (node.tags?.length ?? 0) > 0);
    });

    const dirty = useMemo(() => serialiseForm(form) !== savedSnapshot, [form, savedSnapshot]);

    useEffect(() => {
        const clock = window.setInterval(() => setNowMs(Date.now()), 15000);
        return () => window.clearInterval(clock);
    }, []);

    useEffect(() => {
        if (!dirty) {
            return undefined;
        }
        const warn = (event) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, [dirty]);

    const handleChange = useCallback((name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];
            return next;
        });
    }, []);

    const handleSubmit = async (event) => {
        event?.preventDefault?.();
        if (saving || !payload) {
            return;
        }
        const clientErrors = validateForm(form, payload.limits);
        if (Object.keys(clientErrors).length > 0) {
            setErrors(clientErrors);
            focusFirstError(clientErrors, () => setAdvancedOpen(true));
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setSaving(true);
        try {
            const response = await updateServerNode(payload.urls.update, toBackendPayload(form), payload.csrf);
            const nextPayload = response?.payload ?? payload;
            const nextForm = buildFormState(nextPayload.node ?? {});
            setPayload(nextPayload);
            setForm(nextForm);
            setSavedSnapshot(serialiseForm(nextForm));
            setErrors({});
            showToast(response?.message || 'Server node saved.');
        } catch (error) {
            const serverErrors = error?.errors && typeof error.errors === 'object' ? error.errors : {};
            setErrors(serverErrors);
            if (Object.keys(serverErrors).length > 0) {
                focusFirstError(serverErrors, () => setAdvancedOpen(true));
            }
            showToast(error?.message || 'The server node could not be saved.', 'error');
        } finally {
            setSaving(false);
        }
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

    if (!payload?.node) {
        return (
            <div className="admin-server-node-edit">
                <div className="sne-card sne-card-body">
                    <p className="sne-hint">This page could not load its data. Reload to try again.</p>
                </div>
            </div>
        );
    }

    const { node, heartbeat, system, options, defaults, limits, urls, launch, timezone } = payload;

    return (
        <form className="admin-server-node-edit" onSubmit={handleSubmit} noValidate>
            <HeaderBar status={node.status} urls={urls} />

            <div className="sne-grid">
                <NodeInformationCard node={node} form={form} errors={errors} options={options} onChange={handleChange} />
                <OperationalSettingsCard
                    form={form}
                    errors={errors}
                    heartbeat={heartbeat}
                    defaults={defaults}
                    tenants={node.tenants}
                    onChange={handleChange}
                    nowMs={nowMs}
                />
                <SystemInformationCard
                    form={form}
                    errors={errors}
                    system={system}
                    timezone={timezone}
                    limits={limits}
                    onChange={handleChange}
                />
            </div>

            <AdvancedConfigCard
                form={form}
                errors={errors}
                launch={launch}
                limits={limits}
                onChange={handleChange}
                open={advancedOpen}
                onToggle={() => setAdvancedOpen((current) => !current)}
            />

            <FooterBar saving={saving} dirty={dirty} cancelHref={urls.show} />
        </form>
    );
}
