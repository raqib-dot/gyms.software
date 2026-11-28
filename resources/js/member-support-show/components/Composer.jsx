import React, { forwardRef, useRef, useState } from 'react';
import { Lock, Paperclip, RotateCcw, Send, StickyNote, X } from 'lucide-react';

const formatSize = (bytes) => {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};

/**
 * The reply box under the thread. Send Reply messages the member and moves
 * the case to waiting-on-member; Save as internal note keeps it staff-only.
 */
const Composer = forwardRef(function Composer({ reply, busy, onSubmit, onReopen }, ref) {
    const [message, setMessage] = useState('');
    const [files, setFiles] = useState([]);
    const [error, setError] = useState(null);
    const inputRef = useRef(null);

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

    const submit = async (internal) => {
        const trimmed = message.trim();
        if (trimmed === '') {
            setError(internal ? 'Write the note before saving.' : 'Write a message before sending.');
            return;
        }

        setError(null);
        const sent = await onSubmit(trimmed, files, internal);
        if (sent) {
            setMessage('');
            setFiles([]);
            if (inputRef.current) {
                inputRef.current.value = '';
            }
        }
    };

    if (!reply.can && !reply.notes_supported) {
        return (
            <section className="sts-card" ref={ref}>
                <div className="sts-card-body">
                    <p className="sts-composer-closed">
                        <Lock size={14} aria-hidden="true" />
                        {reply.closed_note}
                    </p>
                </div>
            </section>
        );
    }

    return (
        <section className="sts-card mss-composer-card" ref={ref}>
            <div className="sts-card-head">
                <h2>{reply.can ? `Reply to ${reply.member_name}` : 'Add an internal note'}</h2>
            </div>
            <div className="sts-card-body">
                {!reply.can && (
                    <p className="sts-composer-closed mss-composer-closed-note">
                        <Lock size={14} aria-hidden="true" />
                        {reply.closed_note}
                        <button type="button" className="sts-button" disabled={busy} onClick={onReopen}>
                            <RotateCcw size={13} aria-hidden="true" />
                            Reopen case
                        </button>
                    </p>
                )}

                <form className="sts-composer" onSubmit={(event) => { event.preventDefault(); if (reply.can) { submit(false); } }}>
                    <textarea
                        value={message}
                        maxLength={reply.max_message_length}
                        onChange={(event) => setMessage(event.target.value)}
                        placeholder={reply.can ? 'Type your message…' : 'Type an internal note for the team…'}
                        disabled={busy}
                    />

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

                    <div className="sts-composer-foot mss-composer-foot">
                        <div className="mss-composer-tools">
                            {reply.notes_supported && (
                                <button
                                    type="button"
                                    className="sts-button"
                                    disabled={busy}
                                    onClick={() => submit(true)}
                                >
                                    <StickyNote size={14} aria-hidden="true" />
                                    Save as internal note
                                </button>
                            )}
                        </div>
                        <div className="mss-composer-send">
                            <button
                                type="button"
                                className="sts-button"
                                disabled={busy}
                                onClick={() => inputRef.current?.click()}
                            >
                                <Paperclip size={14} aria-hidden="true" />
                                Attach files
                            </button>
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
                            {reply.can && (
                                <button type="submit" className="sts-button sts-button-accent" disabled={busy}>
                                    <Send size={14} aria-hidden="true" />
                                    {busy ? 'Sending…' : 'Send Reply'}
                                </button>
                            )}
                        </div>
                    </div>
                </form>
            </div>
        </section>
    );
});

export default Composer;
