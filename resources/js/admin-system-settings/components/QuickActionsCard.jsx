import React from 'react';
import { ClipboardList, Database, RefreshCw } from 'lucide-react';
import { SectionCard, Spinner } from './ui.jsx';

export function QuickActionButton({ icon: Icon, label, loading, disabled, onClick }) {
    return (
        <button
            type="button"
            className="sys-quick-action"
            onClick={onClick}
            disabled={disabled || loading}
        >
            {loading ? <Spinner size={16} /> : <Icon size={16} aria-hidden="true" />}
            <span>{label}</span>
        </button>
    );
}

export default function QuickActionsCard({ actionLoading, onClearCache, onRunMigrations, onQueueStatus }) {
    return (
        <SectionCard
            labelId="sys-quick-actions-title"
            title="Quick Actions"
            subtitle="Operational maintenance commands for this node."
        >
            <div className="sys-quick-actions">
                <QuickActionButton
                    icon={RefreshCw}
                    label="Clear Cache"
                    loading={actionLoading.cache}
                    onClick={onClearCache}
                />
                <QuickActionButton
                    icon={Database}
                    label="Run Migrations"
                    loading={actionLoading.migrations}
                    onClick={onRunMigrations}
                />
                <QuickActionButton
                    icon={ClipboardList}
                    label="Queue Status"
                    loading={actionLoading.queue}
                    onClick={onQueueStatus}
                />
            </div>
        </SectionCard>
    );
}
