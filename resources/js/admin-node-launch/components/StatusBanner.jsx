import React from 'react';
import { AlertTriangle, ArrowRight, Clock, Loader2, Mail, RotateCcw, ShieldCheck, Trash2 } from 'lucide-react';

/**
 * Bottom call-to-action, one per launch outcome. Succeeded launches keep the
 * completion prompt (with the hardware feedback email when the request asked
 * for hardware); failed launches get the retry; queued launches get the queue
 * worker hint. Nothing shows while the launch is running — the hero covers it.
 */
export default function StatusBanner({ status, launch, failedStep, queueCommand, busyAction, onRetry, onCleanup }) {
    const state = String(status.status || '');
    const server = status.server_node;

    if (state === 'succeeded') {
        const prompt = status.completion_prompt && typeof status.completion_prompt === 'object' ? status.completion_prompt : null;
        const hardwareRequired = Boolean(prompt?.hardware_required);
        const feedbackEmail = prompt?.feedback_email && typeof prompt.feedback_email === 'object' ? prompt.feedback_email : null;

        return (
            <section className="nld-cta is-success" role="status" aria-live="polite" id="launch-completion-prompt">
                <span className="nld-cta-icon"><ShieldCheck size={22} aria-hidden="true" /></span>
                <div className="nld-cta-body">
                    <h3 id="launch-completion-message">{hardwareRequired ? 'Launch complete — hardware follow-up needed' : 'Everything looks good!'}</h3>
                    <p id="launch-completion-summary">
                        {hardwareRequired
                            ? 'Deployment finished and the node answered the connectivity check. This gym asked for hardware, so a feedback email draft is ready to send.'
                            : 'Deployment finished and the node answered the connectivity check.'}
                    </p>
                    {hardwareRequired && launch?.hardwareRequirements ? (
                        <p className="nld-cta-note">Requested hardware: {launch.hardwareRequirements}</p>
                    ) : null}
                </div>
                <div className="nld-cta-actions">
                    {hardwareRequired && feedbackEmail?.mailto_url ? (
                        <a id="launch-feedback-email-link" className="nld-btn nld-btn-outline nld-btn-sm" href={feedbackEmail.mailto_url}>
                            <Mail size={15} aria-hidden="true" />
                            Email Feedback
                        </a>
                    ) : null}
                    {server ? (
                        <a className="nld-btn nld-btn-primary nld-btn-sm" href={server.show_url}>
                            View Server Details
                            <ArrowRight size={15} aria-hidden="true" />
                        </a>
                    ) : null}
                </div>
            </section>
        );
    }

    if (state === 'failed') {
        return (
            <section className="nld-cta is-error" role="alert">
                <span className="nld-cta-icon"><AlertTriangle size={22} aria-hidden="true" /></span>
                <div className="nld-cta-body">
                    <h3>Launch failed{failedStep ? ` at “${failedStep.label}”` : ''}</h3>
                    <p>{status.error_message || status.message || 'The launch stopped before the node was ready.'}</p>
                    <p className="nld-cta-note">Retry resumes from the failed step. Run cleanup first if you would rather remove what was created and start over.</p>
                </div>
                <div className="nld-cta-actions">
                    <button type="button" className="nld-btn nld-btn-outline nld-btn-sm" onClick={onCleanup} disabled={Boolean(busyAction)}>
                        <Trash2 size={15} aria-hidden="true" />
                        Run Cleanup
                    </button>
                    <button type="button" className="nld-btn nld-btn-primary nld-btn-sm" onClick={onRetry} disabled={Boolean(busyAction)}>
                        {busyAction === 'retry' ? <Loader2 size={15} className="nld-spin" aria-hidden="true" /> : <RotateCcw size={15} aria-hidden="true" />}
                        Retry Launch
                    </button>
                </div>
            </section>
        );
    }

    if (state === 'pending' && !status.started_at) {
        return (
            <section className="nld-cta is-warn" role="status">
                <span className="nld-cta-icon"><Clock size={22} aria-hidden="true" /></span>
                <div className="nld-cta-body">
                    <h3>Waiting for a queue worker</h3>
                    <p>The launch is queued and will start as soon as a worker picks it up. This page keeps checking every few seconds.</p>
                    <p className="nld-cta-note"><code>{queueCommand}</code></p>
                </div>
            </section>
        );
    }

    return null;
}
