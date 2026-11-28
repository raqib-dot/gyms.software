import React, { useEffect, useRef } from 'react';

/**
 * Cloudflare Turnstile, rendered explicitly.
 *
 * The blade loads api.js with ?render=explicit because this widget belongs to
 * a React tree that does not exist when the script first runs, so the usual
 * auto-scan for .cf-turnstile would find nothing.
 */
export default function Turnstile({ sitekey, theme = 'auto', onToken, onExpire, resetSignal = 0 }) {
    const holderRef = useRef(null);
    const widgetIdRef = useRef(null);
    const callbacksRef = useRef({ onToken, onExpire });

    callbacksRef.current = { onToken, onExpire };

    useEffect(() => {
        if (!sitekey || !holderRef.current) {
            return undefined;
        }

        let cancelled = false;
        let pollTimer = null;

        const render = () => {
            if (cancelled || !holderRef.current || widgetIdRef.current !== null) {
                return;
            }

            widgetIdRef.current = window.turnstile.render(holderRef.current, {
                sitekey,
                theme,
                callback: (token) => callbacksRef.current.onToken?.(token),
                'expired-callback': () => callbacksRef.current.onExpire?.(),
                'error-callback': () => callbacksRef.current.onExpire?.(),
            });
        };

        // api.js is async + defer, so it may not have run yet.
        const waitForScript = () => {
            if (cancelled) {
                return;
            }

            if (window.turnstile?.render) {
                render();
                return;
            }

            pollTimer = window.setTimeout(waitForScript, 120);
        };

        waitForScript();

        return () => {
            cancelled = true;

            if (pollTimer !== null) {
                window.clearTimeout(pollTimer);
            }

            if (widgetIdRef.current !== null && window.turnstile?.remove) {
                try {
                    window.turnstile.remove(widgetIdRef.current);
                } catch {
                    // The widget is already gone; nothing to clean up.
                }
            }

            widgetIdRef.current = null;
        };
    }, [sitekey, theme]);

    // A failed submit burns the token, so the form asks for a fresh challenge.
    useEffect(() => {
        if (resetSignal === 0 || widgetIdRef.current === null || !window.turnstile?.reset) {
            return;
        }

        try {
            window.turnstile.reset(widgetIdRef.current);
        } catch {
            // Nothing to reset yet.
        }
    }, [resetSignal]);

    if (!sitekey) {
        return null;
    }

    return <div className="cp-turnstile" ref={holderRef} />;
}
