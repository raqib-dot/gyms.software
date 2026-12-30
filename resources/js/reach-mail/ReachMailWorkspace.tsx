import React, { useMemo, useState } from 'react';
import { MailShell } from './components/MailShell';
import type { ReachMailWorkspacePayload } from './types';
import {
    useConversationWorkspaceData,
    useCreateFolder,
    useDeleteFolder,
    useDeleteConversation,
    useForceDeleteConversation,
    useMoveConversation,
    useRestoreConversation,
    useSaveDraft,
    useSendEmail,
    useSendReply,
    useUpdateFolder,
} from './hooks/useConversations';

interface ReachMailWorkspaceProps {
    initialPayload: ReachMailWorkspacePayload;
}

export function ReachMailWorkspace({ initialPayload }: ReachMailWorkspaceProps): JSX.Element {
    const apiRoutes = useMemo(() => ({
        conversations: initialPayload.api?.conversations || '/api/admin/conversations',
        folders: initialPayload.api?.folders || '/api/admin/conversation-folders',
        send: initialPayload.api?.send || '/api/admin/conversations/send',
        drafts: initialPayload.api?.drafts || '/api/admin/conversations/drafts',
    }), [initialPayload.api]);
    const workspace = useConversationWorkspaceData(apiRoutes, initialPayload.conversation.folder || 'inbox');
    const [mode, setMode] = useState(initialPayload.mode || 'inbox');
    const sendReplyMutation = useSendReply(apiRoutes);
    const sendEmailMutation = useSendEmail(apiRoutes);
    const saveDraftMutation = useSaveDraft(apiRoutes);
    const createFolderMutation = useCreateFolder(apiRoutes);
    const updateFolderMutation = useUpdateFolder(apiRoutes);
    const deleteFolderMutation = useDeleteFolder(apiRoutes);
    const moveConversationMutation = useMoveConversation(apiRoutes);
    const deleteConversationMutation = useDeleteConversation(apiRoutes);
    const restoreConversationMutation = useRestoreConversation(apiRoutes);
    const forceDeleteConversationMutation = useForceDeleteConversation(apiRoutes);
    const modes = ['inbox', 'sent', 'junk', 'compose'];

    const handleSendReply = async (conversation, payload) => {
        await sendReplyMutation.mutate(conversation.id, payload);
        workspace.refreshAll();
    };

    const handleSendEmail = async (payload) => {
        const conversation = await sendEmailMutation.mutate(payload);
        setMode('inbox');
        workspace.selectFolder('sent');
        workspace.selectConversation(conversation);
        workspace.refreshAll();
    };

    const handleSaveDraft = async (payload) => {
        await saveDraftMutation.mutate(payload);
        workspace.refreshAll();
    };

    const handleMoveConversation = async (conversation, folder) => {
        await moveConversationMutation.mutate(conversation.id, folder);
        workspace.refreshAll();
    };

    const handleDeleteConversation = async (conversation) => {
        await deleteConversationMutation.mutate(conversation.id);
        workspace.clearSelectedConversation();
        workspace.refreshAll();
    };

    const handleRestoreConversation = async (conversation) => {
        await restoreConversationMutation.mutate(conversation.id);
        workspace.clearSelectedConversation();
        workspace.refreshAll();
    };

    const handleForceDeleteConversation = async (conversation) => {
        await forceDeleteConversationMutation.mutate(conversation.id);
        workspace.clearSelectedConversation();
        workspace.refreshAll();
    };

    const handleCreateFolder = async (payload) => {
        await createFolderMutation.mutate(payload);
        workspace.refreshAll();
    };

    const handleUpdateFolder = async (folder, payload) => {
        await updateFolderMutation.mutate(folder.id, payload);
        workspace.refreshAll();
    };

    const handleDeleteFolder = async (folder) => {
        await deleteFolderMutation.mutate(folder.id);
        workspace.refreshAll();
    };

    return (
        <MailShell
            availableModes={modes}
            conversations={workspace.conversations}
            mode={mode}
            payload={initialPayload}
            selectedConversation={workspace.selectedConversation}
            selectedConversationId={workspace.selectedConversationId}
            activeFolder={workspace.activeFolder}
            searchQuery={workspace.searchQuery}
            sort={workspace.sort}
            unreadOnly={workspace.unreadOnly}
            folderCounts={workspace.folderCounts}
            folders={workspace.folders}
            isListLoading={workspace.isListLoading}
            hasMoreConversations={workspace.hasMoreConversations}
            isLoadingMore={workspace.isLoadingMore}
            loadMoreError={workspace.loadMoreError}
            listKey={workspace.listKey}
            onLoadMore={workspace.loadMoreConversations}
            isDetailLoading={workspace.isDetailLoading}
            isFoldersLoading={workspace.isFoldersLoading}
            error={workspace.error}
            onModeChange={setMode}
            onSearchChange={workspace.setSearchQuery}
            onSortChange={workspace.setSort}
            onUnreadOnlyChange={workspace.setUnreadOnly}
            onFolderChange={workspace.selectFolder}
            onSelectConversation={workspace.selectConversation}
            onMarkConversationUnread={workspace.markConversationUnread}
            onRefresh={workspace.refreshAll}
            onSendReply={handleSendReply}
            onSendEmail={handleSendEmail}
            onSaveDraft={handleSaveDraft}
            isSendingReply={sendReplyMutation.isLoading}
            isSendingEmail={sendEmailMutation.isLoading}
            isSavingDraft={saveDraftMutation.isLoading}
            onMoveConversation={handleMoveConversation}
            onDeleteConversation={handleDeleteConversation}
            onRestoreConversation={handleRestoreConversation}
            onForceDeleteConversation={handleForceDeleteConversation}
            isDeletingConversation={deleteConversationMutation.isLoading}
            isRestoringConversation={restoreConversationMutation.isLoading}
            isForceDeletingConversation={forceDeleteConversationMutation.isLoading}
            onCreateFolder={handleCreateFolder}
            onUpdateFolder={handleUpdateFolder}
            onDeleteFolder={handleDeleteFolder}
        />
    );
}
