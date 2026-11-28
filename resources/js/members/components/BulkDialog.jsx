import React, { useEffect, useMemo, useState } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';

const SMS_LIMIT = 1000;

const TITLES = {
    email: 'Email selected members',
    sms: 'Text selected members',
    change_plan: 'Move selected members to another plan',
    delete: 'Delete selected members',
};

function Shell({ title, count, busy, submitLabel, danger, onClose, onSubmit, children }) {
    useEffect(() => {
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, [onClose]);

    return createPortal(
        <div className="members-react mbr-modal-layer">
            <div className="mbr-modal-backdrop" onMouseDown={onClose} />
            <form
                className="mbr-modal"
                role="dialog"
                aria-modal="true"
                aria-label={title}
                onSubmit={(event) => {
                    event.preventDefault();
                    onSubmit();
                }}
            >
                <header className="mbr-modal-head">
                    <div>
                        <h2>{title}</h2>
                        <p>{count.toLocaleString()} {count === 1 ? 'member' : 'members'} selected</p>
                    </div>
                    <button type="button" className="mbr-modal-close" aria-label="Close" onClick={onClose}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </header>

                <div className="mbr-modal-body">{children}</div>

                <footer className="mbr-modal-foot">
                    <button type="button" className="mbr-button mbr-button-secondary" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="submit"
                        className={`mbr-button ${danger ? 'mbr-button-danger' : 'mbr-button-primary'}`}
                        disabled={busy}
                    >
                        {busy ? 'Working…' : submitLabel}
                    </button>
                </footer>
            </form>
        </div>,
        document.body,
    );
}

export default function BulkDialog({ action, count, plans, busy, onClose, onSubmit }) {
    const [subject, setSubject] = useState('');
    const [message, setMessage] = useState('');
    const [body, setBody] = useState('');
    const [planId, setPlanId] = useState('');
    const [immediate, setImmediate] = useState(true);

    const title = TITLES[action] ?? '';
    const planOptions = useMemo(() => plans ?? [], [plans]);

    if (!action) {
        return null;
    }

    if (action === 'email') {
        return (
            <Shell
                title={title}
                count={count}
                busy={busy}
                submitLabel="Send email"
                onClose={onClose}
                onSubmit={() => onSubmit({ subject: subject.trim(), message: message.trim() })}
            >
                <label className="mbr-input-group">
                    <span>Subject</span>
                    <input
                        type="text"
                        value={subject}
                        maxLength={150}
                        required
                        onChange={(event) => setSubject(event.target.value)}
                    />
                </label>
                <label className="mbr-input-group">
                    <span>Message</span>
                    <textarea
                        rows={7}
                        value={message}
                        maxLength={5000}
                        required
                        onChange={(event) => setMessage(event.target.value)}
                    />
                </label>
                <p className="mbr-modal-note">
                    Each member gets their own copy from this gym's sending address. Members without an
                    email address are skipped.
                </p>
            </Shell>
        );
    }

    if (action === 'sms') {
        return (
            <Shell
                title={title}
                count={count}
                busy={busy}
                submitLabel="Send text"
                onClose={onClose}
                onSubmit={() => onSubmit({ body: body.trim() })}
            >
                <label className="mbr-input-group">
                    <span>Message</span>
                    <textarea
                        rows={5}
                        value={body}
                        maxLength={SMS_LIMIT}
                        required
                        onChange={(event) => setBody(event.target.value)}
                    />
                    <small>{body.length} / {SMS_LIMIT}</small>
                </label>
                <p className="mbr-modal-note">
                    Texts come out of this gym's SMS credit. Members who have not verified a number or
                    who opted out are skipped.
                </p>
            </Shell>
        );
    }

    if (action === 'change_plan') {
        return (
            <Shell
                title={title}
                count={count}
                busy={busy}
                submitLabel="Change plan"
                onClose={onClose}
                onSubmit={() => onSubmit({ plan_id: Number(planId), immediate })}
            >
                <label className="mbr-input-group">
                    <span>New plan</span>
                    <select value={planId} required onChange={(event) => setPlanId(event.target.value)}>
                        <option value="" disabled>Choose a plan</option>
                        {planOptions.map((plan) => (
                            <option key={plan.value} value={plan.value}>{plan.label}</option>
                        ))}
                    </select>
                </label>
                <fieldset className="mbr-radio-group">
                    <legend>When</legend>
                    <label>
                        <input
                            type="radio"
                            name="timing"
                            checked={immediate}
                            onChange={() => setImmediate(true)}
                        />
                        <span>Now — a cheaper plan turns the unused value into extra days</span>
                    </label>
                    <label>
                        <input
                            type="radio"
                            name="timing"
                            checked={!immediate}
                            onChange={() => setImmediate(false)}
                        />
                        <span>At the next billing date</span>
                    </label>
                </fieldset>
                <p className="mbr-modal-note">
                    Members without an active membership are skipped.
                </p>
            </Shell>
        );
    }

    return (
        <Shell
            title={title}
            count={count}
            busy={busy}
            danger
            submitLabel="Delete members"
            onClose={onClose}
            onSubmit={() => onSubmit({})}
        >
            <p className="mbr-modal-warning">
                This removes {count.toLocaleString()} {count === 1 ? 'member' : 'members'} and their
                memberships from the staff views. Any Direct Debit or card payments they set up are
                cancelled. Check-in history stays in your reports.
            </p>
        </Shell>
    );
}
