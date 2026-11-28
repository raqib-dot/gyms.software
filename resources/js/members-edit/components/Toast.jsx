import React, { useEffect } from 'react';
import { CheckCircle2, XCircle } from 'lucide-react';

export default function Toast({ toast, onDone }) {
    useEffect(() => {
        const timer = setTimeout(onDone, 5000);

        return () => clearTimeout(timer);
    }, [toast.at, onDone]);

    const Icon = toast.tone === 'success' ? CheckCircle2 : XCircle;

    return (
        <div className={`me-toast ${toast.tone === 'success' ? 'is-success' : 'is-error'}`} role="status">
            <Icon size={16} aria-hidden="true" />
            <span>{toast.message}</span>
        </div>
    );
}
