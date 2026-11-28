import React from 'react';
import { Loader2 } from 'lucide-react';

export const showToast = (message, tone = 'success') => {
    const container = document.getElementById('toast-container') || document.body;
    const toast = document.createElement('div');
    toast.className = `nf-toast is-${tone}`;
    toast.setAttribute('role', tone === 'error' ? 'alert' : 'status');
    toast.textContent = message;
    container.appendChild(toast);
    window.setTimeout(() => toast.remove(), 4600);
};

export function Spinner({ size = 15 }) {
    return <Loader2 size={size} className="nf-spinner" aria-hidden="true" />;
}

export function Toggle({ checked, onChange, label, disabled = false }) {
    return (
        <button
            type="button"
            className="nf-toggle"
            role="switch"
            aria-checked={checked ? 'true' : 'false'}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
        />
    );
}
