import React, { useCallback, useEffect, useState } from 'react';
import { ExternalLink } from 'lucide-react';
import OverviewSection from './components/OverviewSection';
import PaymentMethodsSection from './components/PaymentMethodsSection';
import PrintersSection from './components/PrintersSection';
import ReceiptsSection from './components/ReceiptsSection';
import RegistersSection from './components/RegistersSection';
import { Banner } from './components/bits';

/**
 * Till settings.
 *
 * Five tabs, one payload. Every save answers with the whole payload back, so
 * the page never has to guess what the server now holds.
 */
export default function PosSettingsApp({ payload: initialPayload }) {
    const [payload, setPayload] = useState(initialPayload);
    const [toast, setToast] = useState(null);

    const showToast = useCallback((tone, message) => {
        setToast({ tone, message, at: Date.now() });
    }, []);

    useEffect(() => {
        if (!toast) {
            return undefined;
        }

        const timer = setTimeout(() => setToast(null), 4000);

        return () => clearTimeout(timer);
    }, [toast]);

    if (!payload) {
        return (
            <div className="app-card">
                <h1 className="app-page-title">Till settings</h1>
                <p className="app-page-sub">These settings could not be loaded. Reload the page.</p>
            </div>
        );
    }

    const sections = {
        index: <OverviewSection payload={payload} />,
        registers: <RegistersSection payload={payload} onPayload={setPayload} onToast={showToast} />,
        receipts: <ReceiptsSection payload={payload} onPayload={setPayload} onToast={showToast} />,
        'payment-methods': <PaymentMethodsSection payload={payload} onPayload={setPayload} onToast={showToast} />,
        printers: <PrintersSection payload={payload} onPayload={setPayload} onToast={showToast} />,
    };

    return (
        <div className="pos-settings">
            <header className="ps-head">
                <div>
                    <h1 className="ps-title">Till settings</h1>
                    <p className="ps-sub">How the till behaves at {payload.gym.name}.</p>
                </div>
                <a className="ps-btn ps-btn--plain" href={payload.urls.till}>
                    <ExternalLink size={15} aria-hidden="true" />
                    <span>Open the till</span>
                </a>
            </header>

            <nav className="ps-tabs" aria-label="Till settings">
                {payload.tabs.map((tab) => (
                    <a key={tab.key} className={`ps-tab${tab.active ? ' is-active' : ''}`} href={tab.url}>
                        {tab.label}
                    </a>
                ))}
            </nav>

            {!payload.permissions.canManage && (
                <Banner>You can see how the tills are set up, but only a manager or owner can change it.</Banner>
            )}

            <div className="ps-sections">{sections[payload.section] ?? sections.index}</div>

            {toast && (
                <div className={`ps-toast ps-toast--${toast.tone}`} role="status" aria-live="polite">
                    {toast.message}
                </div>
            )}
        </div>
    );
}
