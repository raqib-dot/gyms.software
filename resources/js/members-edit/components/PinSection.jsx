import React, { useState } from 'react';
import { Copy, KeyRound, Loader2, RefreshCw, Trash2 } from 'lucide-react';
import { SectionCard } from '../../members-create/components/fields';

export default function PinSection({ payload, pinState, onPinState, onToast }) {
    const [visible, setVisible] = useState(false);
    const [busy, setBusy] = useState(null); // 'generate' | 'remove'

    const request = async (url, method) => {
        const response = await fetch(url, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': payload.csrf,
            },
            body: method === 'POST' ? JSON.stringify({}) : null,
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || data?.success === false) {
            throw new Error(data?.message || data?.error || 'Request failed');
        }

        return data;
    };

    const generatePin = async () => {
        if (!window.confirm(pinState.hasPin
            ? 'Generate a new PIN for this member? The old PIN stops working immediately.'
            : 'Generate a PIN for this member?')) {
            return;
        }
        setBusy('generate');
        try {
            const data = await request(payload.urls.resetPin, 'POST');
            onPinState({ hasPin: true, pin: data.pin, generatedPin: data.pin });
            setVisible(false);
            onToast('success', 'New PIN generated.');
        } catch (error) {
            onToast('error', error?.message || 'Failed to generate PIN.');
        } finally {
            setBusy(null);
        }
    };

    const removePin = async () => {
        if (!window.confirm('Remove this member\'s PIN? They can no longer check in by PIN until a new one is generated.')) {
            return;
        }
        setBusy('remove');
        try {
            const data = await request(payload.urls.removePin, 'DELETE');
            onPinState({ hasPin: false, pin: null, generatedPin: null });
            setVisible(false);
            onToast('success', data.message || 'PIN removed.');
        } catch (error) {
            onToast('error', error?.message || 'Failed to remove PIN.');
        } finally {
            setBusy(null);
        }
    };

    const copyPin = async () => {
        try {
            await navigator.clipboard.writeText(pinState.pin);
            onToast('success', 'PIN copied to clipboard.');
        } catch {
            onToast('error', 'Could not copy — reveal the PIN and copy it manually.');
        }
    };

    return (
        <SectionCard id="me-section-pin" icon={KeyRound} title="5. Access Credentials" sub="Manage PIN code for kiosk check-in.">
            <div className="me-fp-row">
                <div className="me-pin-block">
                    <p className="me-panel-label">Current PIN</p>
                    {pinState.hasPin ? (
                        <div className="me-pin-line">
                            <span className="me-pin-dots">{visible && pinState.pin ? pinState.pin : '•••••'}</span>
                            {pinState.pin ? (
                                <button type="button" className="mc-link" onClick={() => setVisible((v) => !v)}>
                                    {visible ? 'Hide' : 'Show'}
                                </button>
                            ) : (
                                <span className="mc-hint">Legacy PIN — generate a new one to reveal it.</span>
                            )}
                        </div>
                    ) : (
                        <div className="me-pin-line">
                            <span className="mc-hint">No PIN currently set.</span>
                            <span className="mc-badge is-amber">Not Set</span>
                        </div>
                    )}

                    {pinState.generatedPin && (
                        <div className="me-pin-generated" role="status">
                            <p>New PIN generated — share it with the member:</p>
                            <p className="me-pin-generated-digits">{pinState.generatedPin}</p>
                        </div>
                    )}
                </div>

                <div className="me-fp-actions">
                    {pinState.hasPin && pinState.pin && (
                        <button type="button" className="mc-btn mc-btn-ghost" disabled={busy !== null} onClick={copyPin}>
                            <Copy size={14} aria-hidden="true" /> Copy PIN
                        </button>
                    )}
                    <button type="button" className="mc-btn mc-btn-primary" disabled={busy !== null} onClick={generatePin}>
                        {busy === 'generate' ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <RefreshCw size={14} aria-hidden="true" />}
                        {pinState.hasPin ? 'Generate New PIN' : 'Generate PIN'}
                    </button>
                    {pinState.hasPin && (
                        <button type="button" className="mc-btn me-btn-danger-ghost" disabled={busy !== null} onClick={removePin}>
                            {busy === 'remove' ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <Trash2 size={14} aria-hidden="true" />}
                            Remove PIN
                        </button>
                    )}
                </div>
            </div>
        </SectionCard>
    );
}
