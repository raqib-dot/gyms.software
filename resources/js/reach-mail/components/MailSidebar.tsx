import React, { useMemo } from 'react';
import {
    Archive,
    Edit3,
    FileText,
    Inbox,
    Mail,
    Send,
    ShieldAlert,
    Clock,
    Star,
    Trash2,
    Users,
} from 'lucide-react';
import type { ReachMailConversationSummary, ReachMailFolder, ReachMailMode } from '../types';
import { summarizeFolders } from '../utils';

interface MailSidebarProps {
    activeFolder: string;
    mode: ReachMailMode;
    conversations: ReachMailConversationSummary[];
    folders?: ReachMailFolder[];
    folderCounts?: Record<string, number>;
    loadingFolders?: boolean;
    composeHref?: string | null;
    onFolderChange: (folder: string) => void;
    onModeChange: (mode: ReachMailMode) => void;
}

export function MailSidebar({
    activeFolder,
    mode,
    conversations,
    folders = [],
    folderCounts,
    loadingFolders = false,
    composeHref,
    onFolderChange,
    onModeChange,
}: MailSidebarProps): JSX.Element {
    const localCounts = useMemo(() => summarizeFolders(conversations), [conversations]);
    const counts = folderCounts || localCounts;

    const navItems = [
        { id: 'inbox', mode: 'inbox' as const, label: 'Inbox', count: counts.inbox || 0, icon: Inbox },
        { id: 'starred', mode: 'inbox' as const, label: 'Starred', count: counts.starred || 0, icon: Star },
        { id: 'sent', mode: 'inbox' as const, label: 'Sent', count: counts.sent || 0, icon: Send },
        { id: 'drafts', mode: 'inbox' as const, label: 'Drafts', count: counts.drafts || 0, icon: FileText },
        { id: 'junk', mode: 'inbox' as const, label: 'Junk', count: counts.junk || 0, icon: ShieldAlert },
        { id: 'archive', mode: 'inbox' as const, label: 'Archive', count: counts.archive || 0, icon: Archive },
        { id: 'snoozed', mode: 'inbox' as const, label: 'Snoozed', count: counts.snoozed || 0, icon: Clock },
        { id: 'deleted', mode: 'inbox' as const, label: 'Deleted', count: counts.deleted || 0, icon: Trash2 },
    ];

    const handleFolderClick = (folder: string, nextMode: ReachMailMode = 'inbox') => {
        onModeChange(nextMode);
        onFolderChange(folder);
    };

    return (
        <aside className="reach-mail-sidebar" aria-label="Mailbox folders">
            <a
                className="reach-mail-compose-button"
                href={composeHref || '#'}
                onClick={(event) => {
                    if (!composeHref) {
                        event.preventDefault();
                        onModeChange('compose');
                    }
                }}
            >
                <Edit3 size={16} aria-hidden="true" />
                Compose
            </a>

            <nav className="reach-mail-nav" aria-label="Mail">
                {navItems.map((item) => {
                    const Icon = item.icon;
                    const isActive = mode === item.mode && activeFolder === item.id;

                    return (
                        <button
                            key={item.label}
                            type="button"
                            className={isActive ? 'is-active' : ''}
                            onClick={() => handleFolderClick(item.id, item.mode)}
                        >
                            <Icon size={16} aria-hidden="true" />
                            <span>{item.label}</span>
                            <strong>{item.count}</strong>
                        </button>
                    );
                })}
            </nav>

            <div className="reach-mail-sidebar-section">
                <div className="reach-mail-sidebar-heading">
                    <Users size={15} aria-hidden="true" />
                    Customers
                </div>
                {loadingFolders && folders.length === 0 ? (
                    Array.from({ length: 3 }).map((_, index) => (
                        <button key={`folder-skeleton-${index}`} type="button" disabled>
                            <Mail size={14} aria-hidden="true" />
                            <span className="h-3 w-20 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                            <strong className="h-3 w-5 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                        </button>
                    ))
                ) : folders.length === 0 ? (
                    <div className="reach-mail-folder-empty">No customer folders yet</div>
                ) : folders.map((item) => (
                    <button
                        key={item.id}
                        type="button"
                        className={activeFolder === `custom:${item.id}` ? 'is-active' : ''}
                        onClick={() => handleFolderClick(`custom:${item.id}`)}
                    >
                        <Mail size={14} aria-hidden="true" />
                        <span>{item.name}</span>
                        <strong>{item.count}</strong>
                    </button>
                ))}
            </div>
        </aside>
    );
}
