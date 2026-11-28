import React from 'react';
import {
    BookOpen,
    Bot,
    ExternalLink,
    FileText,
    MessageCircleReply,
    PencilLine,
    Plus,
    Send,
} from 'lucide-react';
import { AssigneeAvatar, PriorityBadge, SlaBadge, Sparkline } from './SupportAtoms';

const toolIcons = {
    purple: Plus,
    green: MessageCircleReply,
    orange: PencilLine,
    blue: FileText,
};

const compactEmptyValue = (value) => {
    if (value === 'No resolved tickets yet' || value === 'No ratings yet') {
        return '—';
    }

    return value ?? '—';
};

function MetricMini({ label, value, helper, trend, accent = 'green' }) {
    const hasTrend = Boolean(trend);

    return (
        <div className="asc-mini-stat">
            <span>{label}</span>
            <strong>{compactEmptyValue(value)}</strong>
            {helper && <small className="asc-mini-helper">{helper}</small>}
            {hasTrend && <small className={`asc-mini-trend is-${accent}`}>+ {trend}</small>}
        </div>
    );
}

export function NeedsAttentionPanel({ items = [], onOpenTicket, onViewAll }) {
    return (
        <section className="asc-panel asc-attention">
            <div className="asc-panel-head">
                <div className="asc-title-count">
                    <h2>Needs Attention</h2>
                    <span>{items.length}</span>
                </div>
                <button type="button" className="asc-link-button" onClick={onViewAll}>View all</button>
            </div>
            <div className="asc-attention-list">
                {items.length === 0 ? (
                    <div className="asc-quiet-row">No urgent tickets right now.</div>
                ) : items.map((item) => (
                    <button className="asc-attention-item" type="button" onClick={() => onOpenTicket(item)} key={item.id}>
                        <span className="asc-dot" />
                        <div>
                            <span className="asc-code-link">{item.ticketNumber}</span>
                            <strong>{item.subject}</strong>
                            <small>{item.gymName}</small>
                            <span className="asc-attention-reason">Reason: {item.reason}</span>
                            <span className="asc-attention-sla">SLA: <SlaBadge status={item.slaStatus} label={item.slaLabel ?? item.slaRemainingLabel} /></span>
                        </div>
                        <PriorityBadge label={item.priorityLabel ?? item.priority?.label} tone={item.priority?.tone} />
                    </button>
                ))}
            </div>
        </section>
    );
}

export function SupportPerformancePanel({ performance = {} }) {
    return (
        <section className="asc-panel asc-performance">
            <div className="asc-panel-head">
                <div>
                    <h2>Support Performance</h2>
                    <span className="asc-panel-kicker">{performance.sourceLabel ?? performance.source_label ?? 'Live queue · last 30 days'}</span>
                </div>
                <span className="asc-mini-button is-static">Last 30 days</span>
            </div>
            <div className="asc-performance-grid">
                <MetricMini
                    label="Resolution Rate"
                    value={performance.resolutionRate ?? performance.resolution_rate}
                    helper={performance.resolutionHelper ?? performance.resolution_helper}
                    trend={performance.resolutionTrend ?? performance.resolution_trend}
                />
                <MetricMini
                    label="CSAT"
                    value={performance.csatScore ?? performance.csat_score}
                    helper={performance.csatHelper ?? performance.csat_helper}
                    trend={performance.csatTrend ?? performance.csat_trend}
                    accent="purple"
                />
                <MetricMini
                    label="Avg Resolution"
                    value={performance.avgResolutionTime ?? performance.avg_resolution_time}
                    helper={performance.avgResolutionHelper ?? performance.avg_resolution_helper}
                    trend={performance.avgResolutionDelta ?? performance.avg_resolution_delta}
                />
                <div className="asc-mini-stat">
                    <span>Backlog</span>
                    <strong>{performance.backlog ?? performance.backlogCount ?? performance.backlog_count}</strong>
                    {(performance.backlogHelper ?? performance.backlog_helper) && <small className="asc-mini-helper">{performance.backlogHelper ?? performance.backlog_helper}</small>}
                    {(performance.backlogTrend ?? performance.backlog_trend) && <small className="asc-mini-trend is-up">+ {performance.backlogTrend ?? performance.backlog_trend}</small>}
                    {(performance.backlogTrend ?? performance.backlog_trend) && <Sparkline values={performance.sparkline} tone="blue" compact />}
                </div>
            </div>
        </section>
    );
}

export function RecentSupportActivity({ items = [], onOpenTicket, onViewAll }) {
    return (
        <section className="asc-panel asc-replies">
            <div className="asc-panel-head">
                <h2>Recent Activity</h2>
                <button type="button" className="asc-link-button" onClick={onViewAll}>View all</button>
            </div>
            <div className="asc-reply-list">
                {items.length === 0 ? (
                    <div className="asc-quiet-row">No recent activity yet.</div>
                ) : items.map((item) => (
                    <button
                        type="button"
                        onClick={() => onOpenTicket({ id: item.ticketId, ticketNumber: item.ticketNumber, apiUrl: item.apiUrl ?? `/api/super-admin/support-centre/tickets/${item.ticketId}` })}
                        className="asc-reply-row"
                        key={item.id}
                    >
                        <AssigneeAvatar name={item.person} initials={item.initials} />
                        <div>
                            <strong>{item.actionText ?? `${item.person} updated`} <span>{item.ticketNumber}</span></strong>
                            <small>{item.gymName} · {item.subject}</small>
                            <small>{[item.gymName, item.subject].filter(Boolean).join(' · ')}</small>
                        </div>
                        <time>{item.time}</time>
                    </button>
                ))}
            </div>
        </section>
    );
}

export function KnowledgeBaseToolsPanel({ tools = [], knowledgeBaseUrl, hasTicketInFocus = false, onTool }) {
    return (
        <section className="asc-panel asc-tools">
            <div className="asc-panel-head">
                <h2>Knowledge Base & Macros</h2>
                <button type="button" className="asc-link-button" onClick={() => onTool({ label: 'Edit Tools', action: 'edit_tools' })}>Edit</button>
            </div>
            <div className="asc-tool-grid">
                {tools.map((tool) => {
                    const Icon = toolIcons[tool.tone] ?? FileText;
                    const isComingSoon = tool.enabled === false;
                    const requiresOpenTicket = Boolean(tool.requiresTicket && !hasTicketInFocus);
                    const state = isComingSoon ? 'coming-soon' : requiresOpenTicket ? 'requires-ticket' : 'active';
                    const helper = isComingSoon
                        ? (tool.action === 'knowledge_base' ? (tool.disabledReason ?? 'Knowledge base unavailable') : 'Coming soon')
                        : requiresOpenTicket
                            ? 'Open a ticket first'
                            : tool.action === 'knowledge_base'
                                ? 'Open knowledge base'
                                : tool.description;

                    return (
                        <button
                            className={`asc-tool tone-${tool.tone} is-${state}`}
                            type="button"
                            onClick={() => onTool(tool)}
                            title={state === 'active' ? tool.description : helper}
                            key={tool.id ?? tool.label}
                        >
                            <span><Icon size={19} aria-hidden="true" /></span>
                            <strong>{tool.label}</strong>
                            <small>{helper}</small>
                        </button>
                    );
                })}
            </div>
            {knowledgeBaseUrl ? (
                <a className="asc-kb-link" href={knowledgeBaseUrl}>
                    <span><BookOpen size={20} aria-hidden="true" /></span>
                    <div>
                        <strong>Open Knowledge Base</strong>
                        <small>Search articles and guides</small>
                    </div>
                    <ExternalLink size={17} aria-hidden="true" />
                </a>
            ) : (
                <button
                    type="button"
                    className="asc-kb-link is-disabled"
                    onClick={() => onTool({
                        action: 'knowledge_base',
                        label: 'Open Knowledge Base',
                        enabled: false,
                        disabledReason: 'Knowledge base articles are not available.',
                    })}
                >
                    <span><BookOpen size={20} aria-hidden="true" /></span>
                    <div>
                        <strong>Open Knowledge Base</strong>
                        <small>Knowledge base unavailable</small>
                    </div>
                </button>
            )}
        </section>
    );
}

export function AIAssistCard({ aiAssist = {}, onTry }) {
    if (aiAssist.enabled === false) {
        return null;
    }

    return (
        <section className="asc-ai-panel">
            <div>
                <span className="asc-beta">Beta</span>
                <h2>{aiAssist.label ?? 'AI Assist is here'}</h2>
                <p>{aiAssist.description ?? 'Let AI draft replies, summarize tickets and suggest solutions.'}</p>
                <div className="asc-ai-chips" aria-label="AI Assist use cases">
                    {(aiAssist.useCases ?? ['Summarise thread', 'Draft customer reply', 'Suggest next action']).map((useCase) => (
                        <span key={useCase}>{useCase}</span>
                    ))}
                </div>
                <button type="button" onClick={onTry}>
                    Try AI Assist
                    <Send size={16} aria-hidden="true" />
                </button>
            </div>
            <div className="asc-orb" aria-hidden="true">
                <Bot size={54} />
            </div>
        </section>
    );
}
