import React, { useState } from 'react';
import { Bot, Save, X } from 'lucide-react';

export default function SupportToolModal({ tool, onClose }) {
    const [text, setText] = useState('');

    if (!tool) {
        return null;
    }

    const isAi = tool.action === 'ai';
    const isNotice = tool.mode === 'notice' || tool.action === 'ai_notice' || tool.enabled === false;

    return (
        <div className="asc-modal-backdrop" role="presentation">
            <form
                className="asc-modal is-compact"
                role="dialog"
                aria-modal="true"
                aria-label={tool.label}
                onSubmit={(event) => {
                    event.preventDefault();
                    setText('');
                    onClose();
                }}
            >
                <div className="asc-modal-head">
                    <div>
                        <span>{isAi || tool.action === 'ai_notice' ? 'Beta' : 'Support tools'}</span>
                        <h2>{tool.label}</h2>
                    </div>
                    <button type="button" className="asc-icon-only" onClick={onClose} aria-label="Close tool modal">
                        <X size={18} aria-hidden="true" />
                    </button>
                </div>
                <p className="asc-tool-modal-copy">
                    {tool.disabledReason ?? tool.description ?? 'This workspace action is ready for the support team.'}
                </p>
                {!isNotice && (
                    <label className="asc-modal-field">
                        <span>{isAi ? 'Prompt' : 'Note'}</span>
                        <textarea
                            rows={5}
                            value={text}
                            onChange={(event) => setText(event.target.value)}
                            placeholder={isAi ? 'Ask AI to summarize a ticket or draft a reply...' : 'Add a macro, saved reply, or internal note...'}
                        />
                    </label>
                )}
                <div className="asc-modal-actions">
                    <button type="button" onClick={onClose}>{isNotice ? 'Close' : 'Cancel'}</button>
                    {!isNotice && (
                        <button type="submit" className="is-primary">
                            {isAi ? <Bot size={15} aria-hidden="true" /> : <Save size={15} aria-hidden="true" />}
                            {isAi ? 'Open AI Assist' : 'Save'}
                        </button>
                    )}
                </div>
            </form>
        </div>
    );
}
