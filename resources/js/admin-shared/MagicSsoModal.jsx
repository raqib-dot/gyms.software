import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
    ArrowRight,
    CheckCircle2,
    Clock3,
    Copy,
    ExternalLink,
    KeyRound,
    LockKeyhole,
    MapPin,
    Server,
    ShieldCheck,
    UserRound,
    X,
} from 'lucide-react';
import { generateMagicSso } from '../admin-gyms/services/adminGymsApi.js';
import '../../css/admin-magic-sso-modal.css';

const withOrigin = (url) => {
    const value = String(url || '').trim();
    if (value === '') {
        return '';
    }

    try {
        return new URL(value, window.location.origin).toString();
    } catch {
        return value;
    }
};

const stripTrailingSlash = (value) => String(value || '').replace(/\/+$/, '');

const targetDestination = (request) => {
    if (request?.targetUrl) {
        return request.targetUrl;
    }

    const tenantUrl = stripTrailingSlash(request?.tenantUrl);
    return tenantUrl ? `${tenantUrl}/auth/magic/sso` : withOrigin(request?.loginUrl);
};

const expiryDetails = (loginUrl, expiresAtValue = null) => {
    if (expiresAtValue) {
        const expiresAt = new Date(expiresAtValue);
        if (!Number.isNaN(expiresAt.getTime())) {
            const minutes = Math.max(0, Math.ceil((expiresAt.getTime() - Date.now()) / 60000));

            return {
                expired: minutes <= 0,
                duration: minutes <= 0 ? 'Expired' : `${minutes} minute${minutes === 1 ? '' : 's'}`,
                label: `Expires at ${expiresAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`,
            };
        }
    }

    try {
        const parsed = new URL(loginUrl, window.location.origin);
        const expires = Number(parsed.searchParams.get('expires') || 0);

        if (expires > 0) {
            const expiresAt = new Date(expires * 1000);
            const minutes = Math.max(1, Math.ceil((expiresAt.getTime() - Date.now()) / 60000));

            return {
                expired: expiresAt.getTime() <= Date.now(),
                duration: `${minutes} minute${minutes === 1 ? '' : 's'}`,
                label: `Expires at ${expiresAt.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}`,
            };
        }
    } catch {
        // Fall through to the default labels when the URL cannot be parsed.
    }

    return {
        expired: false,
        duration: 'Short lived',
        label: 'Valid for one secure use',
    };
};

const copyText = async (value) => {
    if (navigator.clipboard?.writeText) {
        await navigator.clipboard.writeText(value);
        return;
    }

    const textarea = document.createElement('textarea');
    textarea.value = value;
    textarea.setAttribute('readonly', 'true');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.select();
    document.execCommand('copy');
    textarea.remove();
};

export function MagicSsoModal({ request, onClose }) {
    const [copied, setCopied] = useState(false);
    const [isLoading, setIsLoading] = useState(false);
    const [opening, setOpening] = useState(false);
    const [error, setError] = useState('');
    const [generated, setGenerated] = useState(null);
    const modalRef = useRef(null);
    const details = useMemo(() => {
        const loginUrl = withOrigin(generated?.loginUrl || request?.loginUrl);
        const tenantUrl = generated?.tenantUrl || request?.tenantUrl || (request?.tenantHostname ? `https://${request.tenantHostname}` : '');
        const targetUrl = targetDestination({ ...request, ...generated, tenantUrl, loginUrl });
        const expiry = expiryDetails(loginUrl, generated?.expiresAt);

        return {
            loginUrl,
            tenantUrl,
            targetUrl,
            expiry,
        };
    }, [generated, request]);

    useEffect(() => {
        if (!request) {
            return undefined;
        }

        let active = true;
        setCopied(false);
        setError('');
        setGenerated(null);
        setIsLoading(true);

        generateMagicSso(request)
            .then((payload) => {
                if (active) {
                    setGenerated(payload);
                }
            })
            .catch((requestError) => {
                if (active) {
                    setError(requestError?.message || 'Magic SSO token could not be generated.');
                }
            })
            .finally(() => {
                if (active) {
                    setIsLoading(false);
                }
            });

        return () => {
            active = false;
        };
    }, [request]);

    useEffect(() => {
        if (!request) {
            return undefined;
        }

        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose?.();
                return;
            }

            if (event.key !== 'Tab' || !modalRef.current) {
                return;
            }

            const focusable = Array.from(modalRef.current.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
            ));

            if (focusable.length === 0) {
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', onKeyDown);
        window.setTimeout(() => {
            modalRef.current?.querySelector('button, a[href]')?.focus();
        }, 0);

        return () => {
            document.body.style.overflow = previousOverflow;
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [onClose, request]);

    if (!request) {
        return null;
    }

    const retryGeneration = () => {
        setError('');
        setGenerated(null);
        setIsLoading(true);
        generateMagicSso(request)
            .then(setGenerated)
            .catch((requestError) => setError(requestError?.message || 'Magic SSO token could not be generated.'))
            .finally(() => setIsLoading(false));
    };

    const canUseToken = !isLoading && !error && details.loginUrl && !details.expiry.expired;

    const copyUrl = async () => {
        if (!canUseToken) {
            return;
        }

        await copyText(details.loginUrl);
        setCopied(true);
        window.setTimeout(() => setCopied(false), 1500);
    };

    const continueToGym = () => {
        if (!canUseToken) {
            return;
        }

        setOpening(true);
        window.location.assign(details.loginUrl);
    };

    const openInNewTab = () => {
        if (!canUseToken) {
            return;
        }

        setOpening(true);
        window.open(details.loginUrl, '_blank', 'noopener,noreferrer');
        window.setTimeout(() => setOpening(false), 300);
    };

    return (
        <div className="amsso-backdrop" role="presentation" onMouseDown={(event) => {
            if (event.target === event.currentTarget) {
                onClose?.();
            }
        }}>
            <section
                className="amsso-modal"
                role="dialog"
                aria-modal="true"
                aria-labelledby="amsso-title"
                aria-describedby="amsso-description"
                ref={modalRef}
            >
                <header className="amsso-header">
                    <span className="amsso-shield">
                        <ShieldCheck size={24} aria-hidden="true" />
                    </span>
                    <div>
                        <h2 id="amsso-title">Magic SSO Login</h2>
                        <p id="amsso-description">
                            You are about to securely sign in to the selected gym tenant using Magic SSO.
                            This will open an authenticated session without using a password.
                        </p>
                    </div>
                    <button type="button" className="amsso-icon-button" aria-label="Close Magic SSO Login" onClick={onClose}>
                        <X size={19} aria-hidden="true" />
                    </button>
                </header>

                <div className="amsso-card amsso-tenant-card">
                    <span className="amsso-avatar">{request.gymInitials || 'GY'}</span>
                    <div>
                        <strong>{request.gymName || 'Selected Gym'}</strong>
                        <small>Owner: {request.ownerEmail || request.ownerName || 'Not assigned'}</small>
                    </div>
                    <div className="amsso-tenant-url">
                        <span>Tenant URL</span>
                        <a href={details.tenantUrl || details.targetUrl} target="_blank" rel="noreferrer">
                            {request.tenantHostname || details.tenantUrl || 'Tenant route'}
                            <ExternalLink size={14} aria-hidden="true" />
                        </a>
                    </div>
                </div>

                <div className="amsso-card amsso-target-card">
                    <div className="amsso-target-main">
                        <span className="amsso-mini-icon is-green"><LockKeyhole size={17} aria-hidden="true" /></span>
                        <div>
                            <span>Target Destination</span>
                            <strong>{details.targetUrl || 'Preparing secure route...'}</strong>
                            <small>
                                {isLoading
                                    ? 'Generating a short-lived one-time SSO token.'
                                    : 'This is the secure login endpoint for the selected gym tenant.'}
                            </small>
                        </div>
                    </div>
                    <button type="button" className="amsso-outline-button" onClick={copyUrl} disabled={!canUseToken}>
                        <Copy size={16} aria-hidden="true" />
                        <span>{copied ? 'Copied' : 'Copy URL'}</span>
                    </button>
                </div>

                {error ? (
                    <div className="amsso-error" role="alert">
                        <strong>Magic SSO could not be prepared.</strong>
                        <span>{error}</span>
                        <button type="button" className="amsso-outline-button" onClick={retryGeneration}>
                            Regenerate Token
                        </button>
                    </div>
                ) : null}

                <div className="amsso-grid is-three">
                    <div className="amsso-card amsso-fact">
                        <span>Environment / Server</span>
                        <strong><Server size={16} aria-hidden="true" /> {request.serverName || 'Admin (local)'}</strong>
                        <small className="is-good">{request.serverHealth || 'No data available'}</small>
                    </div>
                    <div className="amsso-card amsso-fact">
                        <span>Region</span>
                        <strong><MapPin size={16} aria-hidden="true" /> {request.region || 'No data available'}</strong>
                    </div>
                    <div className="amsso-card amsso-fact">
                        <span>Status</span>
                        <strong className="is-good"><CheckCircle2 size={16} aria-hidden="true" /> {request.statusLabel || 'Active'}</strong>
                    </div>
                </div>

                <div className="amsso-card amsso-login-as">
                    <span>Login as (Impersonating)</span>
                    <strong><UserRound size={17} aria-hidden="true" /> {request.loginAsName || 'Software Admin'} <em>{request.loginRoleLabel || 'Super Admin'}</em></strong>
                </div>

                <div className="amsso-grid is-three">
                    <div className="amsso-card amsso-fact">
                        <span>Session Expiry</span>
                        <strong><Clock3 size={16} aria-hidden="true" /> {generated?.expiresIn || request.expiresIn || details.expiry.duration}</strong>
                        <small>{request.expiresAt || details.expiry.label}</small>
                    </div>
                    <div className="amsso-card amsso-fact">
                        <span>One-time Token</span>
                        <strong className={canUseToken ? 'is-good' : ''}>
                            <KeyRound size={16} aria-hidden="true" /> {isLoading ? 'Generating' : (details.expiry.expired ? 'Expired' : 'Active')}
                        </strong>
                        <small>{details.expiry.expired ? 'Regenerate before continuing' : 'Valid for a single use'}</small>
                    </div>
                    <div className="amsso-card amsso-fact">
                        <span>Access &amp; Audit</span>
                        <strong><ShieldCheck size={16} aria-hidden="true" /> Logged</strong>
                        <small>IP and action will be recorded</small>
                    </div>
                </div>

                <div className="amsso-security">
                    <span><ShieldCheck size={20} aria-hidden="true" /></span>
                    <div>
                        <strong>Security Check</strong>
                        <ul>
                            <li>You will be securely redirected to the gym tenant.</li>
                            <li>No passwords are shared or stored.</li>
                            <li>This action will be logged in the audit trail.</li>
                        </ul>
                    </div>
                </div>

                <footer className="amsso-footer">
                    <button type="button" className="amsso-primary-button" onClick={continueToGym} disabled={!canUseToken || opening}>
                        <span>{opening ? 'Opening...' : 'Continue to Gym'}</span>
                        <ArrowRight size={17} aria-hidden="true" />
                    </button>
                    <button type="button" className="amsso-outline-button" onClick={openInNewTab} disabled={!canUseToken || opening}>
                        <span>Open in New Tab</span>
                        <ExternalLink size={15} aria-hidden="true" />
                    </button>
                    <button type="button" className="amsso-quiet-button" onClick={copyUrl} disabled={!canUseToken}>
                        <Copy size={15} aria-hidden="true" />
                        <span>{copied ? 'Copied' : 'Copy URL'}</span>
                    </button>
                    <button type="button" className="amsso-quiet-button" onClick={onClose}>
                        <X size={15} aria-hidden="true" />
                        <span>Cancel</span>
                    </button>
                </footer>
            </section>
        </div>
    );
}
