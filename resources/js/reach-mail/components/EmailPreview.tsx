import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ExternalLink, X } from 'lucide-react';
import { buildEmailPreviewSrcDoc, firstNonEmpty, plainTextFromHtml, sanitizeEmailHtml } from '../utils';

interface EmailPreviewProps {
    messageId?: string | number;
    html?: string | null;
    text?: string | null;
    subject?: string;
}

const escapeEmailText = (value: string): string => value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');

export function EmailPreview({ messageId, html, text, subject = 'Email message' }: EmailPreviewProps): JSX.Element {
    const [isFullOpen, setIsFullOpen] = useState(false);
    const previewScrollRef = useRef<HTMLDivElement | null>(null);
    const safeHtml = useMemo(() => sanitizeEmailHtml(html || ''), [html]);
    const fallbackBody = firstNonEmpty(text, plainTextFromHtml(html), 'No message body was captured for this conversation yet.');
    const fallbackHtml = useMemo(() => (
        `<div class="reach-mail-iframe-text">${escapeEmailText(fallbackBody).replace(/\r?\n/g, '<br>')}</div>`
    ), [fallbackBody]);
    const previewBody = safeHtml || fallbackHtml;
    const previewSrcDoc = useMemo(() => buildEmailPreviewSrcDoc(previewBody, subject), [previewBody, subject]);
    const iframeKey = `${messageId || subject || 'email'}-${safeHtml ? 'html' : 'text'}`;
    const isLong = safeHtml.length > 3200 || fallbackBody.length > 900 || /<(table|img)\b/i.test(safeHtml);

    useEffect(() => {
        previewScrollRef.current?.scrollTo({ top: 0, left: 0 });
        setIsFullOpen(false);
    }, [messageId, previewSrcDoc]);

    const renderFrame = (variant: 'preview' | 'full' = 'preview') => (
        <iframe
            key={`${iframeKey}-${variant}`}
            className={`reach-mail-email-frame reach-mail-email-frame-${variant}`}
            title={subject}
            srcDoc={previewSrcDoc}
            sandbox="allow-popups allow-popups-to-escape-sandbox"
            referrerPolicy="no-referrer"
        />
    );

    return (
        <div className="reach-mail-email-preview-card">
            <div className="reach-mail-email-preview-toolbar">
                <span>{isLong ? 'Email preview' : 'Message preview'}</span>
                <button type="button" onClick={() => setIsFullOpen(true)}>
                    <ExternalLink size={14} aria-hidden="true" />
                    Open full email
                </button>
            </div>
            <div className="reach-mail-email-preview-scroll" ref={previewScrollRef}>
                {renderFrame()}
            </div>

            {isFullOpen && (
                <div className="reach-mail-email-modal" role="dialog" aria-modal="true" aria-label="Full email message">
                    <button
                        type="button"
                        className="reach-mail-email-modal-scrim"
                        aria-label="Close full email message"
                        onClick={() => setIsFullOpen(false)}
                    />
                    <article className="reach-mail-email-modal-card">
                        <header>
                            <h3 title={subject}>{subject}</h3>
                            <button type="button" aria-label="Close full email message" onClick={() => setIsFullOpen(false)}>
                                <X size={17} aria-hidden="true" />
                            </button>
                        </header>
                        <div className="reach-mail-email-modal-body">
                            {renderFrame('full')}
                        </div>
                    </article>
                </div>
            )}
        </div>
    );
}
