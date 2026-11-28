import React, { useCallback, useEffect, useMemo, useState } from 'react';
import { ChevronLeft, Eye, Loader2, Mail, PauseCircle, PlayCircle, Save } from 'lucide-react';
import SummaryStrip from './components/SummaryStrip';
import RailPhotoCard from './components/RailPhotoCard';
import RailAccessMethods from './components/RailAccessMethods';
import RailSecurity from './components/RailSecurity';
import RailActivity from './components/RailActivity';
import PersonalSection from './components/PersonalSection';
import MembershipSection from './components/MembershipSection';
import EmergencySection from './components/EmergencySection';
import FingerprintSection from './components/FingerprintSection';
import PinSection from './components/PinSection';
import NotesSection from './components/NotesSection';
import DangerZone from './components/DangerZone';
import SendMessageModal from './components/SendMessageModal';
import SuspendModal from './components/SuspendModal';
import Toast from './components/Toast';

/** Field name -> the card to scroll to when it errors. */
const FIELD_SECTIONS = {
    emergency_contact_name: 'me-section-emergency',
    emergency_contact_phone: 'me-section-emergency',
    emergency_contact_relationship: 'me-section-emergency',
    membership_plan_id: 'me-section-membership',
    notes: 'me-section-notes',
    photo: 'me-section-personal',
};

const sectionForField = (field) => FIELD_SECTIONS[field] ?? 'me-section-personal';

const scrollToSection = (id) => {
    document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};

const isValidEmail = (value) => /.+@.+\..+/.test(value);

/**
 * Some staff actions (pause/resume membership, delete) live behind classic
 * redirect controllers, so we post a real form and let Laravel come back to
 * this page with a flash message.
 */
const postForm = (url, csrf, fields = {}, method = 'POST') => {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = url;
    const add = (name, value) => {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    };
    add('_token', csrf);
    if (method !== 'POST') {
        add('_method', method);
    }
    Object.entries(fields).forEach(([name, value]) => add(name, value));
    document.body.appendChild(form);
    form.submit();
};

export default function MemberEditApp({ payload }) {
    const [form, setForm] = useState(() => ({ ...(payload?.form ?? {}) }));
    const [photoDraft, setPhotoDraft] = useState(null);
    const [errors, setErrors] = useState({});
    const [submitting, setSubmitting] = useState(false);
    const [toast, setToast] = useState(null);
    const [messageOpen, setMessageOpen] = useState(false);
    const [suspendOpen, setSuspendOpen] = useState(false);
    const [pinState, setPinState] = useState(() => ({
        hasPin: payload?.pin?.hasPin ?? false,
        pin: payload?.pin?.pin ?? null,
        generatedPin: payload?.flash?.generatedPin ?? null,
    }));

    const showToast = useCallback((tone, message) => {
        setToast({ tone, message, at: Date.now() });
    }, []);

    // Surface server flash messages (page reload flows) as a toast.
    useEffect(() => {
        if (payload?.flash?.success) {
            showToast('success', payload.flash.success);
        } else if (payload?.flash?.error) {
            showToast('error', payload.flash.error);
        }
    }, [payload, showToast]);

    const onChange = useCallback((name, value) => {
        setForm((current) => ({ ...current, [name]: value }));
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];

            return next;
        });
    }, []);

    const plans = payload?.plans ?? [];
    const selectedPlan = useMemo(
        () => plans.find((plan) => String(plan.id) === String(form.membership_plan_id)) ?? null,
        [plans, form.membership_plan_id],
    );

    const validate = () => {
        const found = {};
        if (!form.first_name?.trim()) {
            found.first_name = 'Enter a first name.';
        }
        if (!form.last_name?.trim()) {
            found.last_name = 'Enter a last name.';
        }
        if (!form.email?.trim()) {
            found.email = 'Enter an email address.';
        } else if (!isValidEmail(form.email)) {
            found.email = 'That does not look like an email address.';
        }
        if (!form.transactional_consent) {
            found.transactional_consent = 'Essential member emails are required to keep the account working.';
        }

        return found;
    };

    const submit = async () => {
        if (submitting) {
            return;
        }

        const found = validate();
        if (Object.keys(found).length > 0) {
            setErrors(found);
            scrollToSection(sectionForField(Object.keys(found)[0]));

            return;
        }

        const data = new FormData();
        data.append('_method', 'PUT');
        data.append('first_name', form.first_name.trim());
        data.append('last_name', form.last_name.trim());
        data.append('email', form.email.trim());
        ['phone', 'date_of_birth', 'gender', 'address', 'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship', 'notes'].forEach((field) => {
            data.append(field, (form[field] ?? '').trim());
        });
        data.append('is_student', form.is_student ? '1' : '0');
        data.append('sms_consent_given', form.sms_consent_given ? '1' : '0');
        // What the box showed when the page opened. The server switches texts
        // on or off only when staff changed the box, so a page opened before
        // the member opted out cannot switch texts back on.
        data.append('sms_consent_shown', payload?.form?.sms_consent_given ? '1' : '0');
        data.append('transactional_consent', '1');
        data.append('marketing_consent', form.marketing_consent ? '1' : '0');
        // The same for the email boxes: a save that leaves them alone keeps
        // the member's consent record and what they chose in the portal.
        data.append('transactional_consent_shown', payload?.form?.transactional_consent ? '1' : '0');
        data.append('marketing_consent_shown', payload?.form?.marketing_consent ? '1' : '0');

        // Only send a plan when it actually changes something: a different plan,
        // or a first plan for a member with no active membership.
        const originalPlanId = String(payload?.form?.membership_plan_id ?? '');
        if (form.membership_plan_id && String(form.membership_plan_id) !== originalPlanId) {
            data.append('membership_plan_id', String(form.membership_plan_id));
        } else if (form.membership_plan_id && !payload?.membership?.hasActive) {
            data.append('membership_plan_id', String(form.membership_plan_id));
        }

        if (photoDraft?.file) {
            data.append('photo', photoDraft.file);
        }

        setSubmitting(true);
        try {
            const response = await fetch(payload.urls.update, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': payload.csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: data,
            });

            if (response.status === 422) {
                const body = await response.json();
                const flat = {};
                Object.entries(body.errors ?? {}).forEach(([field, messages]) => {
                    flat[field] = Array.isArray(messages) ? messages[0] : String(messages);
                });
                setErrors(flat);
                const first = Object.keys(flat)[0];
                if (first) {
                    scrollToSection(sectionForField(first));
                }
                showToast('error', body.message ?? 'The changes could not be saved. Check the form and try again.');

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const body = await response.json();
            if (body.redirect) {
                window.location.assign(body.redirect);

                return;
            }
            showToast('success', body.message ?? 'Member updated successfully.');
        } catch (failure) {
            console.error('Member update failed.', failure);
            showToast('error', 'The changes could not be saved — the request failed. Check your connection and try again.');
        } finally {
            setSubmitting(false);
        }
    };

    const deleteMember = () => {
        postForm(payload.urls.destroy, payload.csrf, {}, 'DELETE');
    };

    const suspendMembership = ({ resumeDate, reason }) => {
        postForm(payload.urls.suspend, payload.csrf, {
            resume_date: resumeDate,
            ...(reason ? { reason } : {}),
        });
    };

    const resumeMembership = () => {
        if (window.confirm('Resume this membership now?')) {
            postForm(payload.urls.resume, payload.csrf);
        }
    };

    if (!payload) {
        return (
            <div className="members-create members-edit">
                <section className="mc-card">
                    <h1 className="mc-card-title">Edit Member</h1>
                    <p className="mc-card-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    const member = payload.member;

    return (
        <div className="members-create members-edit">
            <header className="me-topbar">
                <div className="me-topbar-copy">
                    <a className="mc-back" href={payload.urls.show}>
                        <ChevronLeft size={14} aria-hidden="true" /> Back to Member
                    </a>
                    <h1 className="mc-title">Edit {member.name}</h1>
                    <div className="me-badges">
                        <span className="me-id">{member.memberId.startsWith('#') ? 'Member ID ' + member.memberId : 'Member ID #' + member.memberId}</span>
                        {member.planName && <span className="mc-badge is-blue">{member.planName}</span>}
                        <span className={`mc-badge is-${member.status.tone}`}>{member.status.label}</span>
                    </div>
                </div>
                <div className="me-actions">
                    <a className="mc-btn mc-btn-ghost" href={payload.urls.show}>
                        <Eye size={14} aria-hidden="true" /> View Full Profile
                    </a>
                    {payload.urls.suspend && (
                        <button type="button" className="mc-btn me-btn-danger-ghost" onClick={() => setSuspendOpen(true)}>
                            <PauseCircle size={14} aria-hidden="true" /> Suspend Membership
                        </button>
                    )}
                    {!payload.urls.suspend && payload.urls.resume && (
                        <button type="button" className="mc-btn mc-btn-ghost" onClick={resumeMembership}>
                            <PlayCircle size={14} aria-hidden="true" /> Resume Membership
                        </button>
                    )}
                    <button type="button" className="mc-btn mc-btn-ghost" onClick={() => setMessageOpen(true)}>
                        <Mail size={14} aria-hidden="true" /> Send Message
                    </button>
                    <button type="button" className="mc-btn mc-btn-primary" disabled={submitting} onClick={submit}>
                        {submitting
                            ? <Loader2 size={14} className="mc-spin" aria-hidden="true" />
                            : <Save size={14} aria-hidden="true" />}
                        {submitting ? 'Saving…' : 'Save Changes'}
                    </button>
                </div>
            </header>

            <SummaryStrip summary={payload.summary} />

            <div className="me-layout">
                <aside className="mc-rail me-rail">
                    <RailPhotoCard member={member} photoDraft={photoDraft} onPhotoDraft={setPhotoDraft} maxPhotoMb={payload.maxPhotoMb} />
                    <RailAccessMethods access={payload.accessMethods} />
                    <RailSecurity security={payload.security} />
                    <RailActivity activity={payload.recentActivity} viewAllUrl={payload.urls.show} />
                </aside>

                <div className="mc-main">
                    <PersonalSection form={form} errors={errors} onChange={onChange} security={payload.security} dobMax={payload.dobMax} />
                    <MembershipSection
                        form={form}
                        errors={errors}
                        onChange={onChange}
                        plans={plans}
                        selectedPlan={selectedPlan}
                        membership={payload.membership}
                        originalPlanId={payload.form?.membership_plan_id}
                    />
                    <EmergencySection form={form} errors={errors} onChange={onChange} />
                    <FingerprintSection payload={payload} onToast={showToast} />
                    <PinSection payload={payload} pinState={pinState} onPinState={setPinState} onToast={showToast} />
                    <NotesSection form={form} errors={errors} onChange={onChange} />
                    <DangerZone onDelete={deleteMember} />

                    <div className="mc-footer-actions me-footer">
                        <a className="mc-btn mc-btn-ghost" href={payload.urls.show}>Cancel</a>
                        <button type="button" className="mc-btn mc-btn-primary" disabled={submitting} onClick={submit}>
                            {submitting
                                ? <Loader2 size={14} className="mc-spin" aria-hidden="true" />
                                : <Save size={14} aria-hidden="true" />}
                            {submitting ? 'Saving…' : 'Save Changes'}
                        </button>
                    </div>
                </div>
            </div>

            {messageOpen && (
                <SendMessageModal
                    url={payload.urls.sendMessage}
                    csrf={payload.csrf}
                    memberName={member.name}
                    onClose={() => setMessageOpen(false)}
                    onToast={showToast}
                />
            )}
            {suspendOpen && (
                <SuspendModal
                    onClose={() => setSuspendOpen(false)}
                    onConfirm={suspendMembership}
                />
            )}
            {toast && <Toast toast={toast} onDone={() => setToast(null)} />}
        </div>
    );
}
