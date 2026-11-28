import React, { useRef, useState } from 'react';
import { Lock, Paperclip, Send, X } from 'lucide-react';
import { Card } from './bits';

const formatSize = (bytes) => {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

export default function ReplyComposer({ reply, busy, onSubmit }) {
    const [message, setMessage] = useState('');
    const [files, setFiles] = useState([]);
    const [dragOver, setDragOver] = useState(false);
    const [error, setError] = useState(null);
    const inputRef = useRef(null);

    if (!reply.can) {
        return (
            <Card title="Reply">
                <p className="sts-composer-closed">
                    <Lock size={14} aria-hidden="true" />
                    {reply.closed_note}
                </p>
            </Card>
        );
    }

    const addFiles = (incoming) => {
        const accepted = [];
        let rejected = null;

        Array.from(incoming ?? []).forEach((file) => {
            if (file.size > reply.max_file_mb * 1024 * 1024) {
                rejected = `"${file.name}" is over the ${reply.max_file_mb} MB limit.`;
                return;
            }
            accepted.push(file);
        });

        setError(rejected);
        if (accepted.length > 0) {
            setFiles((current) => [...current, ...accepted]);
        }
    };

    const submit = async (event) => {
        event.preventDefault();

        const trimmed = message.trim();
        if (trimmed === '') {
            setError('Write a message before sending.');
            return;
        }

        setError(null);
        const sent = await onSubmit(trimmed, files);
        if (sent) {
            setMessage('');
            setFiles([]);
            if (inputRef.current) {
                inputRef.current.value = '';
            }
        }
    };

    return (
        <Card title="Reply">
            <form className="sts-composer" onSubmit={submit}>
                <textarea
                    value={message}
                    maxLength={reply.max_message_length}
                    onChange={(event) => setMessage(event.target.value)}
                    placeholder="Write your reply — include steps you've tried, screenshots, or anything that helps us help you."
                    disabled={busy}
                />

                <div
                    className="sts-dropzone"
                    data-active={dragOver ? 'true' : undefined}
                    role="button"
                    tabIndex={0}
                    onClick={() => inputRef.current?.click()}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            inputRef.current?.click();
                        }
                    }}
                    onDragOver={(event) => {
                        event.preventDefault();
                        setDragOver(true);
                    }}
                    onDragLeave={() => setDragOver(false)}
                    onDrop={(event) => {
                        event.preventDefault();
                        setDragOver(false);
                        addFiles(event.dataTransfer?.files);
                    }}
                >
                    <p>
                        <Paperclip size={13} aria-hidden="true" style={{ display: 'inline', verticalAlign: '-2px', marginRight: 5 }} />
                        Drop files here, or click to attach
                    </p>
                    <p className="sts-dropzone-hint">Screenshots, logs, or exports — up to {reply.max_file_mb} MB each</p>
                    <input
                        ref={inputRef}
                        type="file"
                        multiple
                        hidden
                        onChange={(event) => {
                            addFiles(event.target.files);
                            event.target.value = '';
                        }}
                    />
                </div>

                {files.length > 0 && (
                    <div className="sts-picked-files">
                        {files.map((file, index) => (
                            <div className="sts-picked-file" key={`${file.name}-${index}`}>
                                <span className="sts-file-name">{file.name}</span>
                                <span className="sts-file-size">{formatSize(file.size)}</span>
                                <button
                                    type="button"
                                    onClick={() => setFiles((current) => current.filter((_, i) => i !== index))}
                                    title={`Remove ${file.name}`}
                                >
                                    <X size={13} aria-hidden="true" />
                                    <span className="sts-sr-only">Remove {file.name}</span>
                                </button>
                            </div>
                        ))}
                    </div>
                )}

                {error && <p className="sts-composer-error">{error}</p>}

                <div className="sts-composer-foot">
                    <span className="sts-composer-note">
                        The support team is emailed as soon as you send.
                    </span>
                    <button type="submit" className="sts-button sts-button-accent" disabled={busy}>
                        <Send size={14} aria-hidden="true" />
                        {busy ? 'Sending…' : 'Send reply'}
                    </button>
                </div>
            </form>
        </Card>
    );
}
