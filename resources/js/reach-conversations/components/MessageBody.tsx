import React, { memo, useEffect, useRef, useState } from 'react';

interface MessageBodyProps {
    htmlBody?: string | null;
    body: string;
}

const wrapHtmlForIframe = (html: string): string => {
    const baseTag = '<base target="_blank" rel="noopener noreferrer">';
    const resetStyle = '<style>html,body{margin:0;padding:12px 14px;background:#ffffff;color:#1f2937;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.55;word-wrap:break-word;}img{max-width:100%;height:auto;}a{color:#2563eb;}</style>';

    if (/<html[\s>]/i.test(html)) {
        if (/<head[\s>]/i.test(html)) {
            return html.replace(/<head([^>]*)>/i, `<head$1>${baseTag}${resetStyle}`);
        }
        return html.replace(/<html([^>]*)>/i, `<html$1><head>${baseTag}${resetStyle}</head>`);
    }

    return `<!doctype html><html><head><meta charset="utf-8">${baseTag}${resetStyle}</head><body>${html}</body></html>`;
};

export const MessageBody = memo(function MessageBody({ htmlBody, body }: MessageBodyProps): JSX.Element {
    const iframeRef = useRef<HTMLIFrameElement | null>(null);
    const [height, setHeight] = useState<number>(120);

    const trimmedHtml = typeof htmlBody === 'string' ? htmlBody.trim() : '';
    const srcDoc = trimmedHtml !== '' ? wrapHtmlForIframe(trimmedHtml) : null;

    useEffect(() => {
        if (srcDoc === null) {
            return;
        }

        const iframe = iframeRef.current;
        if (!iframe) {
            return;
        }

        let resizeObserver: ResizeObserver | null = null;
        let cancelled = false;

        const measure = (): void => {
            if (cancelled) {
                return;
            }
            const doc = iframe.contentDocument;
            if (!doc?.body) {
                return;
            }
            const next = Math.min(
                Math.max(doc.documentElement.scrollHeight, doc.body.scrollHeight) + 4,
                4000,
            );
            setHeight((current) => (Math.abs(current - next) < 2 ? current : next));
        };

        const handleLoad = (): void => {
            measure();
            window.setTimeout(measure, 250);
            window.setTimeout(measure, 1000);

            const doc = iframe.contentDocument;
            if (doc?.body && typeof ResizeObserver !== 'undefined') {
                resizeObserver = new ResizeObserver(() => measure());
                resizeObserver.observe(doc.body);
            }
        };

        iframe.addEventListener('load', handleLoad);
        if (iframe.contentDocument?.readyState === 'complete') {
            handleLoad();
        }

        return () => {
            cancelled = true;
            iframe.removeEventListener('load', handleLoad);
            resizeObserver?.disconnect();
        };
    }, [srcDoc]);

    if (srcDoc !== null) {
        return (
            <div className="mt-3 overflow-hidden rounded-lg border border-neutral-200 bg-white dark:border-neutral-700">
                <iframe
                    ref={iframeRef}
                    title="Email content"
                    srcDoc={srcDoc}
                    sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox"
                    referrerPolicy="no-referrer"
                    style={{
                        width: '100%',
                        height: `${height}px`,
                        border: 0,
                        display: 'block',
                        backgroundColor: '#ffffff',
                    }}
                />
            </div>
        );
    }

    return (
        <div className="mt-3 whitespace-pre-wrap text-sm leading-6 text-neutral-600 dark:text-neutral-300">
            {body || 'No body content provided.'}
        </div>
    );
});
