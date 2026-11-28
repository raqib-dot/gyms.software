import React from 'react';
import { Folder, MoreHorizontal, Plus, X } from 'lucide-react';
import type { ReachMailFolder } from '../types';

interface CustomerFoldersPanelProps {
    folders?: ReachMailFolder[];
    loading?: boolean;
    onClose?: () => void;
    onCreateFolder?: (payload: { name: string; color?: string; description?: string }) => Promise<void>;
    onUpdateFolder?: (folder: ReachMailFolder, payload: { name?: string; color?: string; description?: string }) => Promise<void>;
    onDeleteFolder?: (folder: ReachMailFolder) => Promise<void>;
}

export function CustomerFoldersPanel({
    folders = [],
    loading = false,
    onClose,
    onCreateFolder,
    onUpdateFolder,
    onDeleteFolder,
}: CustomerFoldersPanelProps): JSX.Element {
    const handleCreate = async () => {
        const name = window.prompt('Folder name');
        if (!name?.trim() || !onCreateFolder) {
            return;
        }

        await onCreateFolder({ name: name.trim(), color: 'blue', description: '' });
    };

    const handleOptions = async (folder: ReachMailFolder) => {
        const action = window.prompt('Type rename or delete');
        if (action === 'rename' && onUpdateFolder) {
            const name = window.prompt('Folder name', folder.name);
            if (name?.trim()) {
                await onUpdateFolder(folder, { name: name.trim() });
            }
        }

        if (action === 'delete' && onDeleteFolder && window.confirm(`Delete ${folder.name}?`)) {
            await onDeleteFolder(folder);
        }
    };

    return (
        <aside className="reach-mail-folders" aria-label="Customer Folders">
            <header>
                <div>
                    <h2>Customer Folders</h2>
                    <p>Organize customer communications with smart folders and rules.</p>
                </div>
                <button type="button" className="reach-mail-icon-button" aria-label="Close customer folders" onClick={onClose}>
                    <X size={17} aria-hidden="true" />
                </button>
            </header>
            <div className="reach-mail-folder-tabs">
                <button type="button" className="is-active">My Folders</button>
                <button type="button">Folder Rules</button>
            </div>
            <button type="button" className="reach-mail-create-folder" onClick={() => void handleCreate()}>
                <Plus size={16} aria-hidden="true" />
                Create Folder
            </button>
            <div className="reach-mail-folder-list">
                {loading && folders.length === 0 ? (
                    Array.from({ length: 5 }).map((_, index) => (
                        <article key={`folder-loading-${index}`} className="reach-mail-folder-card">
                            <Folder size={20} aria-hidden="true" />
                            <div>
                                <strong className="h-4 w-28 animate-pulse rounded-full bg-neutral-200 dark:bg-neutral-800" />
                                <span className="h-3 w-44 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                            </div>
                            <em className="h-3 w-6 animate-pulse rounded-full bg-neutral-100 dark:bg-neutral-800" />
                        </article>
                    ))
                ) : folders.length === 0 ? (
                    <div className="reach-mail-empty">
                        <strong>No folders yet</strong>
                        <span>Create a customer folder to organize conversations.</span>
                    </div>
                ) : folders.map((folder) => (
                    <article key={folder.id} className="reach-mail-folder-card" data-color={folder.color || 'blue'}>
                        <Folder size={20} aria-hidden="true" />
                        <div>
                            <strong>{folder.name}</strong>
                            <span>{folder.description || 'Custom customer folder'}</span>
                        </div>
                        <em>{folder.count}</em>
                        <button type="button" aria-label={`${folder.name} options`} onClick={() => void handleOptions(folder)}>
                            <MoreHorizontal size={17} aria-hidden="true" />
                        </button>
                    </article>
                ))}
            </div>
            <footer>
                <span>Cannot find a folder?</span>
                <button type="button">Manage Rules</button>
            </footer>
        </aside>
    );
}
