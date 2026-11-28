import React, { useEffect, useState } from 'react';
import { Plus, RefreshCw, Target } from 'lucide-react';
import { csvCell } from '../admin-shared/csvCell.js';
import AssignTicketModal from './components/AssignTicketModal';
import BulkTicketActionsBar from './components/BulkTicketActionsBar';
import CreateTicketModal from './components/CreateTicketModal';
import {
    AIAssistCard,
    KnowledgeBaseToolsPanel,
    NeedsAttentionPanel,
    RecentSupportActivity,
    SupportPerformancePanel,
} from './components/SupportPanels';
import SupportFiltersBar from './components/SupportFiltersBar';
import SupportKpiGrid from './components/SupportKpiGrid';
import { SupportErrorState, SupportSkeletonState } from './components/SupportStates';
import SupportTicketsTable from './components/SupportTicketsTable';
import SupportToolModal from './components/SupportToolModal';
import TicketDetailDrawer from './components/TicketDetailDrawer';
import { useSupportCentre } from './hooks/useSupportCentre';

const exportVisibleTickets = (tickets = []) => {
    const rows = [
        ['Ticket', 'Gym', 'Owner', 'Subject', 'Status', 'Priority', 'Assignee', 'SLA', 'Updated'],
        ...tickets.map((ticket) => [
            ticket.ticketNumber,
            ticket.gymName,
            ticket.ownerEmail,
            ticket.subject,
            ticket.statusLabel,
            ticket.priorityLabel,
            ticket.assigneeName,
            ticket.slaRemainingLabel,
            ticket.lastUpdatedAbsolute,
        ]),
    ];
    const csv = rows
        .map((row) => row.map((cell) => `"${String(csvCell(cell) ?? '').replaceAll('"', '""')}"`).join(','))
        .join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'support-tickets.csv';
    link.click();
    URL.revokeObjectURL(url);
};

export default function SupportCentrePage({ payload }) {
    const support = useSupportCentre(payload);
    const [createOpen, setCreateOpen] = useState(false);
    const [assignOpen, setAssignOpen] = useState(false);
    const [activeTool, setActiveTool] = useState(null);
    const selectedCount = support.selectedIds.size;
    const selectedTicket = support.data.tickets.find((ticket) => support.selectedIds.has(ticket.id));
    const ticketInFocus = support.activeTicketDetail?.ticket ?? selectedTicket ?? null;

    useEffect(() => {
        const openCreate = () => setCreateOpen(true);
        window.addEventListener('support-centre:create-ticket', openCreate);

        return () => window.removeEventListener('support-centre:create-ticket', openCreate);
    }, []);

    if (support.isLoading && support.data.tickets.length === 0) {
        return (
            <div className="admin-support-centre-react">
                <SupportSkeletonState />
            </div>
        );
    }

    if (support.error && support.data.tickets.length === 0) {
        return (
            <div className="admin-support-centre-react">
                <SupportErrorState error={support.error} onRetry={support.refresh} />
            </div>
        );
    }

    const resetFilters = () => support.updateFilters({
        search: '',
        status: '',
        priority: '',
        assignee: '',
        productArea: '',
        from: '',
        to: '',
        page: 1,
    });

    const openSupportTool = (tool) => {
        if (tool.action === 'knowledge_base') {
            const destination = tool.url ?? support.data.routes.knowledgeBase ?? support.data.routes.knowledge_base;
            if (destination) {
                window.location.assign(destination);
                return;
            }
        }

        if (tool.enabled === false) {
            setActiveTool({ ...tool, mode: 'notice' });
            return;
        }

        if (tool.requiresTicket && !ticketInFocus) {
            setActiveTool({
                action: tool.action,
                mode: 'notice',
                label: tool.label,
                description: 'Open a ticket to add internal notes to its conversation.',
            });
            return;
        }

        setActiveTool(tool.requiresTicket ? {
            ...tool,
            description: `${tool.description} for ${ticketInFocus.ticketNumber}.`,
        } : tool);
    };

    const openAiAssist = () => {
        if (!ticketInFocus) {
            setActiveTool({
                action: 'ai_notice',
                mode: 'notice',
                label: 'AI Assist',
                description: support.data.aiAssist.requiresTicketMessage ?? 'Open a ticket to use AI Assist on its conversation.',
            });
            return;
        }

        if (support.data.aiAssist.endpointReady === false) {
            setActiveTool({
                action: 'ai_notice',
                mode: 'notice',
                label: `AI Assist for ${ticketInFocus.ticketNumber}`,
                description: support.data.aiAssist.comingSoonMessage ?? 'AI Assist is coming soon.',
            });
            return;
        }

        setActiveTool({
            action: 'ai',
            label: `AI Assist for ${ticketInFocus.ticketNumber}`,
            description: 'Summarise the thread, draft a customer reply, or suggest the next support action.',
        });
    };

    return (
        <div className="admin-support-centre-react" data-refetching={support.isRefetching ? 'true' : 'false'}>
            <header className="asc-page-header">
                <div>
                    <h1>{support.data.meta.title ?? 'Support Centre'}</h1>
                    <p>{support.data.meta.subtitle ?? 'Central queue for all gym owner support requests.'}</p>
                </div>
                <div className="asc-header-actions">
                    <a className="asc-target-button" href={support.data.routes.dashboard ?? '/dashboard'}>
                        <Target size={16} aria-hidden="true" />
                        View Service Level Targets
                    </a>
                    <button className="asc-ghost-button" type="button" onClick={support.refresh}>
                        <RefreshCw size={16} aria-hidden="true" />
                        Refresh
                    </button>
                    <button className="asc-primary-button" type="button" onClick={() => setCreateOpen(true)}>
                        <Plus size={16} aria-hidden="true" />
                        Create Ticket
                    </button>
                </div>
            </header>

            {support.error && <SupportErrorState error={support.error} onRetry={support.refresh} />}

            <SupportKpiGrid kpis={support.data.kpis} />

            <SupportFiltersBar
                filters={support.filters}
                options={support.data.filterOptions}
                dateRange={support.data.meta.date_range}
                onApply={support.updateFilters}
                onReset={resetFilters}
                onExport={() => exportVisibleTickets(support.data.tickets)}
            />

            <BulkTicketActionsBar
                selectedCount={selectedCount}
                onMarkAnswered={() => support.bulkUpdate({ status: 'answered' })}
                onCloseTickets={() => support.bulkUpdate({ status: 'closed' })}
                onAssign={() => setAssignOpen(true)}
                onClear={support.clearSelection}
            />

            <div className="asc-dashboard-grid">
                <section className="asc-primary-stack">
                    <SupportTicketsTable
                        tickets={support.data.tickets}
                        pagination={support.data.pagination}
                        selectedIds={support.selectedIds}
                        isRefetching={support.isRefetching}
                        onToggle={support.toggleTicket}
                        onToggleAll={support.toggleAllTickets}
                        onOpenTicket={support.openTicket}
                        onPage={support.goToPage}
                        onRowsPerPage={support.setRowsPerPage}
                        onResetFilters={resetFilters}
                        onViewClosed={() => support.updateFilters({ status: 'closed', assignee: '', page: 1 })}
                        onCreateTicket={() => setCreateOpen(true)}
                        rowsPerPageOptions={support.data.filterOptions.rowsPerPage}
                    />
                    <div className="asc-under-table-grid">
                        <RecentSupportActivity
                            items={support.data.recentActivity}
                            onOpenTicket={support.openTicket}
                            onViewAll={() => support.updateFilters({ status: '', assignee: '', priority: '', page: 1 })}
                        />
                        <KnowledgeBaseToolsPanel
                            tools={support.data.knowledgeBaseTools}
                            knowledgeBaseUrl={support.data.routes.knowledgeBase ?? support.data.routes.knowledge_base}
                            hasTicketInFocus={Boolean(ticketInFocus)}
                            onTool={openSupportTool}
                        />
                    </div>
                </section>
                <aside className="asc-side-stack">
                    <NeedsAttentionPanel
                        items={support.data.needsAttention}
                        onOpenTicket={support.openTicket}
                        onViewAll={() => support.updateFilters({ status: '', assignee: 'unassigned', page: 1 })}
                    />
                    <SupportPerformancePanel performance={support.data.performance} />
                    <AIAssistCard aiAssist={support.data.aiAssist} onTry={openAiAssist} />
                </aside>
            </div>

            <TicketDetailDrawer
                detail={support.activeTicketDetail}
                loading={support.isTicketLoading}
                error={support.ticketError}
                onClose={support.closeTicket}
                onBulkUpdate={(payload, ticketIds) => support.bulkUpdate(payload, ticketIds)}
            />
            <CreateTicketModal
                open={createOpen}
                options={support.data.filterOptions}
                onClose={() => setCreateOpen(false)}
                onCreate={support.createTicket}
            />
            <AssignTicketModal
                open={assignOpen}
                assignees={support.data.filterOptions.assignees}
                selectedCount={selectedCount}
                onClose={() => setAssignOpen(false)}
                onAssign={(assigneeId) => support.bulkUpdate({ assignee_id: assigneeId })}
            />
            <SupportToolModal tool={activeTool} onClose={() => setActiveTool(null)} />
        </div>
    );
}
