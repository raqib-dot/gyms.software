import React from 'react';
import { AlertTriangle } from 'lucide-react';

/**
 * Session flash (success/error/…) is rendered by the app shell layout; this
 * only surfaces client-side polling problems.
 */
export default function FlashBanners({ pollError }) {
    if (!pollError) {
        return null;
    }

    return (
        <div className="snv-flash-stack">
            <div className="snv-flash is-warn" role="alert">
                <AlertTriangle size={15} aria-hidden="true" />
                <span>{pollError}</span>
            </div>
        </div>
    );
}
