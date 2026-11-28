import React, { useEffect, useRef, useState } from 'react';
import { AlertCircle, BarChart3, Building2, Download, Megaphone, Plus, Server, UserPlus } from 'lucide-react';
import { exportDashboard } from '../../services/superAdminDashboardApi';

const actions = [
    ['Add New Gym', '/super-admin/gyms/create', Building2],
    ['Send Announcement', '/super-admin/reach/announcements/create', Megaphone],
    ['Create Admin User', '/super-admin/users/create', UserPlus],
    ['View Failed Payments', '/super-admin/billing/payments?status=failed', AlertCircle],
    ['Open Infrastructure Status', '/super-admin/infrastructure', Server],
];

export default function HeaderQuickActions({ api, filters, canExport = true }) {
    const [isOpen, setIsOpen] = useState(false);
    const rootRef = useRef(null);

    useEffect(() => {
        const onPointerDown = (event) => {
            if (!rootRef.current?.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('pointerdown', onPointerDown);

        return () => document.removeEventListener('pointerdown', onPointerDown);
    }, []);

    return (
        <div className="ad-menu-root" ref={rootRef}>
            <button
                type="button"
                className="ad-primary-button"
                onClick={() => setIsOpen((open) => !open)}
                aria-expanded={isOpen}
                aria-haspopup="menu"
            >
                <Plus size={17} aria-hidden="true" />
                Quick Actions
            </button>
            {isOpen && (
                <div className="ad-dropdown ad-action-menu" role="menu">
                    {actions.map(([label, href, Icon]) => (
                        <a className="ad-menu-item" role="menuitem" href={href} key={label}>
                            <Icon size={16} aria-hidden="true" />
                            <span>{label}</span>
                        </a>
                    ))}
                    {canExport && (
                        <button
                            type="button"
                            role="menuitem"
                            className="ad-menu-item"
                            onClick={() => exportDashboard(api, filters)}
                        >
                            <Download size={16} aria-hidden="true" />
                            <span>Export Dashboard Report</span>
                        </button>
                    )}
                    <a className="ad-menu-item" role="menuitem" href="/super-admin/reports">
                        <BarChart3 size={16} aria-hidden="true" />
                        <span>Open Analytics Hub</span>
                    </a>
                </div>
            )}
        </div>
    );
}
