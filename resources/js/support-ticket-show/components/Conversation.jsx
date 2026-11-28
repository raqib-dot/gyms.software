import React from 'react';
import { Download, FileText } from 'lucide-react';
import { Card, Chip } from './bits';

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
        <article className="sts-message" data-staff={message.is_staff ? 'true' : 'false'}>
            <header className="sts-message-head">
                <div className="sts-message-author">
                    <span className="sts-avatar">{message.author.initials}</span>
                    <div>
                        <p className="sts-message-author-name">
                            {message.author.name}
                            <Chip tone={message.is_staff ? 'info' : 'muted'}>{message.author.role}</Chip>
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

export default function Conversation({ messages }) {
    return (
        <Card
            title="Conversation"
            count={messages.length === 1 ? '1 message' : `${messages.length} messages`}
            flush
        >
            <div className="sts-thread">
                {messages.length === 0 && (
                    <p className="sts-thread-empty">No messages on this ticket yet.</p>
                )}
                {messages.map((message) => (
                    <Message key={message.id} message={message} />
                ))}
            </div>
        </Card>
    );
}
