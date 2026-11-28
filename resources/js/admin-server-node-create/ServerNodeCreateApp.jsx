import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { ArrowLeft, Info, Rocket, ServerCog } from 'lucide-react';
import { requestJson } from '../admin-server-node-edit/api';
import {
    buildFormState,
    focusFirstError,
    serialiseForm,
    showToast,
    toBackendPayload,
    validateForm,
} from '../admin-server-node-edit/form';
import NodeInformationCard from '../admin-server-node-edit/components/NodeInformationCard';
import OperationalSettingsCard from '../admin-server-node-edit/components/OperationalSettingsCard';
import AdvancedConfigCard from '../admin-server-node-edit/components/AdvancedConfigCard';
import FooterBar from '../admin-server-node-edit/components/FooterBar';
import SetupNotesCard from './components/SetupNotesCard';

export default function ServerNodeCreateApp({ initialPayload }) {
    const payload = initialPayload;
    const [form, setForm] = useState(() => buildFormState(payload?.node ?? {}));
    const [errors, setErrors] = useState({});
    const [saving, setSaving] = useState(false);
    const [redirecting, setRedirecting] = useState(false);
    const [advancedOpen, setAdvancedOpen] = useState(false);
    const initialSnapshot = useMemo(() => serialiseForm(buildFormState(payload?.node ?? {})), [payload]);

    const dirty = useMemo(() => serialiseForm(form) !== initialSnapshot, [form, initialSnapshot]);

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
        if (saving || redirecting || !payload) {
            return;
        }
        const clientErrors = validateForm(form, payload.limits, { requireUuid: true });
        if (Object.keys(clientErrors).length > 0) {
            setErrors(clientErrors);
            focusFirstError(clientErrors, () => setAdvancedOpen(true));
            showToast('Check the highlighted fields and try again.', 'error');
            return;
        }

        setSaving(true);
        try {
            const { status: _ignored, ...body } = toBackendPayload(form);
            const response = await requestJson(payload.urls.store, {
                method: 'POST',
                data: { uuid: form.uuid.trim(), ...body },
                csrf: payload.csrf,
            });
            setErrors({});
            setRedirecting(true);
            showToast(response?.message || 'Server node registered.', response?.pingOk === false ? 'error' : 'success');
            window.setTimeout(() => {
                window.location.assign(response?.redirect || payload.urls.index);
            }, 400);
        } catch (error) {
            const serverErrors = error?.errors && typeof error.errors === 'object' ? error.errors : {};
            setErrors(serverErrors);
            if (Object.keys(serverErrors).length > 0) {
                focusFirstError(serverErrors, () => setAdvancedOpen(true));
            }
            showToast(error?.message || 'The server node could not be registered.', 'error');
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

    const { node, heartbeat, options, defaults, limits, urls } = payload;

    return (
        <form className="admin-server-node-edit admin-server-node-create" onSubmit={handleSubmit} noValidate>
            <header className="sne-header">
                <div className="sne-header-titles">
                    <div className="sne-title-row">
                        <h1>Register Server Node</h1>
                        <span className="sne-badge is-blue">
                            <ServerCog size={12} aria-hidden="true" />
                            Existing server
                        </span>
                    </div>
                    <p className="sne-subtitle">Add a server you have already set up to the cluster.</p>
                </div>
                <div className="sne-header-actions">
                    <a className="sne-btn sne-btn-outline" href={urls.index}>
                        <ArrowLeft size={15} aria-hidden="true" />
                        Server Nodes
                    </a>
                    <a className="sne-btn sne-btn-outline" href={urls.launchCreate}>
                        <Rocket size={15} aria-hidden="true" />
                        Launch New Node
                    </a>
                </div>
            </header>

            <div className="sne-banner" role="note">
                <Info size={16} aria-hidden="true" />
                <p>
                    This form registers a node that is already deployed. To create one from scratch — Vultr server, NodePanel site, Git, Cloudflare and env sync —
                    use <a href={urls.launchCreate}>Launch New Node</a>.
                </p>
            </div>

            <div className="sne-grid">
                <NodeInformationCard mode="create" node={node} form={form} errors={errors} options={options} onChange={handleChange} />
                <OperationalSettingsCard
                    mode="create"
                    form={form}
                    errors={errors}
                    heartbeat={heartbeat}
                    defaults={defaults}
                    tenants={0}
                    onChange={handleChange}
                />
                <SetupNotesCard form={form} errors={errors} limits={limits} onChange={handleChange} />
            </div>

            <AdvancedConfigCard
                form={form}
                errors={errors}
                launch={null}
                limits={limits}
                onChange={handleChange}
                open={advancedOpen}
                onToggle={() => setAdvancedOpen((current) => !current)}
            />

            <FooterBar
                saving={saving || redirecting}
                dirty={false}
                cancelHref={urls.index}
                submitLabel="Register Server Node"
                savingLabel={redirecting ? 'Opening node page…' : 'Registering…'}
                hint="The node's API token is generated on save and shown on its page. This action is logged for audit purposes."
                icon={ServerCog}
            />
        </form>
    );
}
