import React from 'react';
import { Download, FileText, StickyNote } from 'lucide-react';
import { Avatar, Chip } from './bits';

function Attachment({ file }) {
    return (
        <a
            className="sts-file"
            href={file.url ?? '#'}
            target="_blank"
            rel="noreferrer"
            data-dead={file.url ? undefined : 'true'}
        >
            <span className="sts-file-icon">
                <FileText size={14} aria-hidden="true" />
            </span>
            <span className="sts-file-name">{file.name}</span>
            {file.size && <span className="sts-file-size">{file.size}</span>}
            <Download size={13} aria-hidden="true" />
        </a>
    );
}

function Message({ message }) {
    return (
        <article
            className="sts-message mss-message"
            data-staff={message.is_staff ? 'true' : 'false'}
            data-note={message.is_internal ? 'true' : undefined}
        >
            <header className="sts-message-head">
                <div className="sts-message-author">
                    <Avatar initials={message.author.initials} />
                    <div>
                        <p className="sts-message-author-name">
                            {message.author.name}
                            {message.is_internal
                                ? <Chip tone="warn">Internal note</Chip>
                                : <Chip tone={message.is_staff ? 'info' : 'muted'}>{message.author.role}</Chip>}
                        </p>
                        <p className="sts-message-author-sub">{message.sent_relative}</p>
                    </div>
                </div>
                <span className="sts-message-time">{message.sent}</span>
            </header>

            <div className="sts-message-body">{message.body}</div>

            {message.attachments.length > 0 && (
                <div className="sts-message-files">
                    {message.attachments.map((file, index) => (
                        <Attachment key={`${message.id}-${index}`} file={file} />
                    ))}
                </div>
            )}
        </article>
    );
}

export default function Thread({ messages, emptyText, isNotes = false }) {
    if (messages.length === 0) {
        return (
            <p className="sts-thread-empty mss-panel-empty">
                {isNotes && <StickyNote size={15} aria-hidden="true" />}
                {emptyText}
            </p>
        );
    }

    return (
        <div className="sts-thread mss-thread">
            {messages.map((message) => (
                <Message key={message.id} message={message} />
            ))}
        </div>
    );
}
