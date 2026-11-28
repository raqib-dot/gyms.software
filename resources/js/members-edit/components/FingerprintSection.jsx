import React, { useCallback, useEffect, useRef, useState } from 'react';
import { Fingerprint, Loader2, ScanLine, SearchCheck, Trash2 } from 'lucide-react';
import { SectionCard } from '../../members-create/components/fields';

const REQUIRED_CAPTURES = 3;

/**
 * Talks to the local fingerprint-service over WebSocket (same protocol the
 * old Blade page used): check_scanner for readiness, capture for templates.
 */
export default function FingerprintSection({ payload, onToast }) {
    const { fingerprint, urls, csrf } = payload;
    const [serviceOnline, setServiceOnline] = useState(false);
    const [busy, setBusy] = useState(null); // 'scan' | 'test' | 'clear'
    const [status, setStatus] = useState({ text: 'Connecting to fingerprint service…', tone: 'normal' });
    const socketRef = useRef(null);
    const pendingRef = useRef(null);

    const setStatusLine = useCallback((text, tone = 'normal') => {
        setStatus({ text, tone });
    }, []);

    const ensureSocket = useCallback(() => {
        if (socketRef.current && socketRef.current.readyState === WebSocket.OPEN) {
            return;
        }

        let socket;
        try {
            socket = new WebSocket(fingerprint.wsUrl);
        } catch {
            setServiceOnline(false);
            setStatusLine('Could not reach the fingerprint service. Is fingerprint-service running on this machine?', 'error');

            return;
        }
        socketRef.current = socket;

        socket.onopen = () => {
            setServiceOnline(true);
            setStatusLine('Connected to fingerprint service.');
            try {
                socket.send(JSON.stringify({ type: 'check_scanner' }));
            } catch {
                // Readiness ping is best-effort.
            }
        };

        socket.onmessage = (event) => {
            let msg;
            try {
                msg = JSON.parse(event.data);
            } catch {
                return;
            }

            if (msg.type === 'scanner_status') {
                if (msg.ready) {
                    setStatusLine('Scanner ready.');
                } else {
                    setStatusLine(msg.reason ? `Scanner not ready: ${msg.reason}` : 'Scanner not ready.', 'error');
                }

                return;
            }

            if (msg.type === 'capture_result' && pendingRef.current) {
                pendingRef.current.resolve(msg);
                pendingRef.current = null;

                return;
            }

            if (msg.type === 'capture_error' && pendingRef.current) {
                pendingRef.current.reject(new Error(msg.error || 'Capture failed'));
                pendingRef.current = null;
            }
        };

        socket.onerror = () => {
            setServiceOnline(false);
            setStatusLine('Fingerprint WebSocket error. Is fingerprint-service running on this machine?', 'error');
        };

        socket.onclose = () => {
            socketRef.current = null;
            setServiceOnline(false);
        };
    }, [fingerprint.wsUrl, setStatusLine]);

    useEffect(() => {
        ensureSocket();

        return () => {
            socketRef.current?.close();
            socketRef.current = null;
        };
    }, [ensureSocket]);

    const waitForOpenSocket = () => new Promise((resolve, reject) => {
        const start = Date.now();
        const timer = setInterval(() => {
            if (socketRef.current && socketRef.current.readyState === WebSocket.OPEN) {
                clearInterval(timer);
                resolve();

                return;
            }
            if (Date.now() - start > 3000) {
                clearInterval(timer);
                reject(new Error('Unable to connect to fingerprint service'));
            }
        }, 50);
    });

    const captureTemplate = async (captureIndex = null, totalCaptures = 1) => {
        ensureSocket();
        if (!socketRef.current || socketRef.current.readyState !== WebSocket.OPEN) {
            await waitForOpenSocket();
        }

        const progressText = captureIndex !== null ? ` (${captureIndex}/${totalCaptures})` : '';
        setStatusLine(`Place finger on scanner${progressText}…`);

        const result = await new Promise((resolve, reject) => {
            pendingRef.current = { resolve, reject };
            socketRef.current.send(JSON.stringify({ type: 'capture' }));
            setTimeout(() => reject(new Error('Capture timed out')), 20000);
        });

        if (!result || !result.success || !result.template) {
            throw new Error(result?.error || 'Capture failed');
        }

        return result;
    };

    const postJson = async (url, body, method = 'POST') => {
        const response = await fetch(url, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: body ? JSON.stringify(body) : null,
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || data?.success === false) {
            throw new Error(data?.error || data?.message || 'Request failed');
        }

        return data;
    };

    const scanAndSave = async () => {
        setBusy('scan');
        const templates = [];
        try {
            for (let i = 1; i <= REQUIRED_CAPTURES; i++) {
                const result = await captureTemplate(i, REQUIRED_CAPTURES);
                templates.push(result.template);
                const qualityText = result.quality ? ` (quality: ${result.quality})` : '';
                setStatusLine(`✓ Scan ${i}/${REQUIRED_CAPTURES} captured${qualityText}`, 'success');
                if (i < REQUIRED_CAPTURES) {
                    await new Promise((resolve) => setTimeout(resolve, 1500));
                    setStatusLine(`Ready for scan ${i + 1}/${REQUIRED_CAPTURES}. Remove and place finger again.`);
                    await new Promise((resolve) => setTimeout(resolve, 500));
                }
            }

            setStatusLine(`Saving ${REQUIRED_CAPTURES} fingerprints…`);
            await postJson(urls.fingerprintUpdate, { fingerprint_templates: templates });
            setStatusLine(`All ${REQUIRED_CAPTURES} fingerprints enrolled successfully.`, 'success');
            setTimeout(() => window.location.reload(), 1200);
        } catch (error) {
            setStatusLine(error?.message || 'Fingerprint enrollment failed', 'error');
        } finally {
            setBusy(null);
        }
    };

    const testMatch = async () => {
        setBusy('test');
        try {
            const result = await captureTemplate();
            setStatusLine('Checking the capture against this member…');
            const data = await postJson(urls.fingerprintVerify, { fingerprint_template: result.template });
            if (data.match) {
                setStatusLine('Match confirmed — this fingerprint belongs to the member.', 'success');
                onToast('success', 'Fingerprint match confirmed.');
            } else {
                setStatusLine('No match — that fingerprint does not match this member\'s enrollment.', 'error');
                onToast('error', 'No match for that fingerprint.');
            }
        } catch (error) {
            setStatusLine(error?.message || 'Fingerprint test failed', 'error');
        } finally {
            setBusy(null);
        }
    };

    const clearEnrollment = async () => {
        if (!window.confirm('Clear fingerprint enrollment for this member?')) {
            return;
        }
        setBusy('clear');
        try {
            setStatusLine('Clearing fingerprint enrollment…');
            await postJson(urls.fingerprintDelete, null, 'DELETE');
            setStatusLine('Fingerprint enrollment cleared.', 'success');
            window.location.reload();
        } catch (error) {
            setStatusLine(error?.message || 'Failed to clear enrollment', 'error');
        } finally {
            setBusy(null);
        }
    };

    return (
        <SectionCard
            id="fingerprint"
            icon={Fingerprint}
            title="4. Fingerprint"
            sub="Re-enroll fingerprint for kiosk check-in (requires fingerprint-service running on this machine)."
        >
            <div className="me-fp-row">
                <div className="me-fp-stats">
                    <div className="me-fp-stat">
                        <p className="me-panel-label">Status</p>
                        <span className={`mc-badge ${fingerprint.enrolled ? 'is-green' : 'is-gray'}`}>
                            {fingerprint.enrolled ? 'Enrolled' : 'Not Enrolled'}
                        </span>
                    </div>
                    <div className="me-fp-stat">
                        <p className="me-panel-label">Enrolled</p>
                        <p className="me-panel-value">
                            {fingerprint.count > 0
                                ? `${fingerprint.count} of ${fingerprint.requiredCaptures}`
                                : (fingerprint.enrolled ? 'On file' : `0 of ${fingerprint.requiredCaptures}`)}
                        </p>
                    </div>
                    <div className="me-fp-stat">
                        <p className="me-panel-label">Service</p>
                        <span className={`mc-badge ${serviceOnline ? 'is-green' : 'is-red'}`}>
                            {serviceOnline ? 'Online' : 'Offline'}
                        </span>
                    </div>
                </div>

                <div className="me-fp-actions">
                    <button type="button" className="mc-btn mc-btn-primary" disabled={busy !== null} onClick={scanAndSave}>
                        {busy === 'scan' ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <ScanLine size={14} aria-hidden="true" />}
                        Scan &amp; Save {REQUIRED_CAPTURES} Fingerprints
                    </button>
                    <button type="button" className="mc-btn mc-btn-ghost" disabled={busy !== null || !fingerprint.enrolled} onClick={testMatch}>
                        {busy === 'test' ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <SearchCheck size={14} aria-hidden="true" />}
                        Test Match
                    </button>
                    <button type="button" className="mc-btn me-btn-danger-ghost" disabled={busy !== null || !fingerprint.enrolled} onClick={clearEnrollment}>
                        {busy === 'clear' ? <Loader2 size={14} className="mc-spin" aria-hidden="true" /> : <Trash2 size={14} aria-hidden="true" />}
                        Clear Enrollment
                    </button>
                </div>
            </div>

            <p className={`me-fp-status${status.tone === 'error' ? ' is-error' : ''}${status.tone === 'success' ? ' is-success' : ''}`} role="status">
                {status.text}
            </p>
            {fingerprint.enrolledAt && <p className="mc-hint">Enrolled on {fingerprint.enrolledAt}</p>}
        </SectionCard>
    );
}
