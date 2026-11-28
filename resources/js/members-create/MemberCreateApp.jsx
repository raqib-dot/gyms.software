import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChevronLeft, Loader2, Save, UserPlus } from 'lucide-react';
import Stepper from './components/Stepper';
import PhotoSection from './components/PhotoSection';
import PersonalSection from './components/PersonalSection';
import EmergencySection from './components/EmergencySection';
import AccessSection from './components/AccessSection';
import MembershipSection from './components/MembershipSection';
import NotesSection from './components/NotesSection';
import PreviewRail from './components/PreviewRail';
import SuccessOverlay from './components/SuccessOverlay';
import { applyStartDateChange } from './billingStart';

const DRAFT_KEY = 'gym-software.member-create-draft';
const DRAFT_PHOTO_LIMIT = 1_500_000; // localStorage is small; skip large photos.

const emptyForm = (today) => ({
    first_name: '',
    last_name: '',
    email: '',
    phone: '',
    date_of_birth: '',
    gender: '',
    is_student: false,
    sms_consent_given: false,
    transactional_consent: false,
    marketing_consent: false,
    address: '',
    emergency_contact_name: '',
    emergency_contact_phone: '',
    emergency_contact_relationship: '',
    pin_enabled: true,
    enroll_fingerprint: false,
    photo_required: true,
    membership_plan_id: '',
    membership_start_date: today,
    billing_start_date: today,
    notes: '',
});

/** Field name -> the card to scroll to when it errors. */
const FIELD_SECTIONS = {
    photo: 'mc-section-photo',
    photo_captured: 'mc-section-photo',
    emergency_contact_name: 'mc-section-emergency',
    emergency_contact_phone: 'mc-section-emergency',
    emergency_contact_relationship: 'mc-section-emergency',
    membership_plan_id: 'mc-section-membership',
    membership_start_date: 'mc-section-membership',
    billing_start_date: 'mc-section-membership',
    package: 'mc-section-membership',
    notes: 'mc-section-notes',
};

const sectionForField = (field) => FIELD_SECTIONS[field] ?? 'mc-section-personal';

const scrollToSection = (id) => {
    document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' });
};

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

const isValidEmail = (value) => /.+@.+\..+/.test(value);

export default function MemberCreateApp({ payload }) {
    const today = payload?.today ?? new Date().toISOString().slice(0, 10);
    const [form, setForm] = useState(() => emptyForm(today));
    const [photo, setPhoto] = useState(null);
    const [errors, setErrors] = useState({});
    const [submitError, setSubmitError] = useState(null);
    const [submitting, setSubmitting] = useState(false);
    const [result, setResult] = useState(null);
    const [hasDraft, setHasDraft] = useState(false);
    const [draftNotice, setDraftNotice] = useState(null);
    const [activeStep, setActiveStep] = useState('photo');

    const sectionRefs = {
        photo: useRef(null),
        personal: useRef(null),
        access: useRef(null),
        membership: useRef(null),
        review: useRef(null),
    };

    // Restore a saved draft once on load.
    useEffect(() => {
        try {
            const raw = window.localStorage.getItem(DRAFT_KEY);
            if (!raw) {
                return;
            }
            const draft = JSON.parse(raw);
            if (draft?.form) {
                setForm({ ...emptyForm(today), ...draft.form });
                if (draft.photo?.dataUrl) {
                    setPhoto({ source: draft.photo.source ?? 'camera', dataUrl: draft.photo.dataUrl, file: null });
                }
                setHasDraft(true);
            }
        } catch {
            // A corrupt draft should never block the form.
            window.localStorage.removeItem(DRAFT_KEY);
        }
    }, [today]);

    // Track which section the viewport is on, for the stepper.
    useEffect(() => {
        const onScroll = () => {
            const order = ['photo', 'personal', 'access', 'membership', 'review'];
            let current = 'photo';
            order.forEach((key) => {
                const node = sectionRefs[key].current;
                if (node && node.getBoundingClientRect().top <= 180) {
                    current = key;
                }
            });
            setActiveStep(current);
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();

        return () => window.removeEventListener('scroll', onScroll);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const onChange = useCallback((name, value) => {
        setForm((current) => {
            // Billing Start follows the start date (billingStart.js).
            return name === 'membership_start_date'
                ? applyStartDateChange(current, value)
                : { ...current, [name]: value };
        });
        setErrors((current) => {
            if (!current[name]) {
                return current;
            }
            const next = { ...current };
            delete next[name];

            return next;
        });
    }, []);

    const onPhotoChange = useCallback((nextPhoto) => {
        setPhoto(nextPhoto);
        setErrors((current) => {
            const next = { ...current };
            delete next.photo;
            delete next.photo_captured;

            return next;
        });
    }, []);

    const plans = payload?.plans ?? [];
    const selectedPlan = useMemo(
        () => plans.find((plan) => String(plan.id) === String(form.membership_plan_id)) ?? null,
        [plans, form.membership_plan_id],
    );

    const personalDone = form.first_name.trim() !== ''
        && form.last_name.trim() !== ''
        && isValidEmail(form.email)
        && form.date_of_birth !== ''
        && form.transactional_consent;

    const steps = [
        { key: 'photo', title: 'Photo', sub: 'Add photo', done: !!photo },
        { key: 'personal', title: 'Personal Info', sub: 'Basic details', done: personalDone },
        { key: 'access', title: 'Access', sub: 'PIN & settings', done: true },
        { key: 'membership', title: 'Membership', sub: 'Plan & billing', done: true },
        { key: 'review', title: 'Review', sub: 'Confirm & create', done: !!result },
    ];

    const stepTargets = {
        photo: 'mc-section-photo',
        personal: 'mc-section-personal',
        access: 'mc-section-access',
        membership: 'mc-section-membership',
        review: 'mc-review-anchor',
    };

    const saveDraft = () => {
        const draft = {
            form,
            photo: photo && photo.dataUrl.length <= DRAFT_PHOTO_LIMIT
                ? { source: photo.source, dataUrl: photo.dataUrl }
                : null,
            savedAt: new Date().toISOString(),
        };
        try {
            window.localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
            setHasDraft(true);
            setDraftNotice(photo && !draft.photo
                ? 'Draft saved on this device. The photo was too large to keep with it.'
                : 'Draft saved on this device.');
        } catch {
            setDraftNotice('Could not save the draft — this device\'s storage is full.');
        }
        window.setTimeout(() => setDraftNotice(null), 4000);
    };

    const clearDraft = () => {
        try {
            window.localStorage.removeItem(DRAFT_KEY);
        } catch {
            // Ignore: the draft only lives on this device.
        }
    };

    const validate = () => {
        const found = {};
        if (form.first_name.trim() === '') {
            found.first_name = 'Enter a first name.';
        }
        if (form.last_name.trim() === '') {
            found.last_name = 'Enter a last name.';
        }
        if (form.email.trim() === '') {
            found.email = 'Enter an email address.';
        } else if (!isValidEmail(form.email)) {
            found.email = 'That does not look like an email address.';
        }
        if (form.date_of_birth === '') {
            found.date_of_birth = 'Enter a date of birth.';
        }
        if (!form.transactional_consent) {
            found.transactional_consent = 'Essential email consent is required to create the member.';
        }
        if (form.photo_required && !photo) {
            found.photo = 'Add a member photo, or turn off "Capture sign-up photo required".';
        }

        return found;
    };

    const submit = async () => {
        if (submitting) {
            return;
        }
        setSubmitError(null);

        const found = validate();
        if (Object.keys(found).length > 0) {
            setErrors(found);
            scrollToSection(sectionForField(Object.keys(found)[0]));

            return;
        }

        const data = new FormData();
        data.append('first_name', form.first_name.trim());
        data.append('last_name', form.last_name.trim());
        data.append('email', form.email.trim());
        data.append('date_of_birth', form.date_of_birth);
        data.append('transactional_consent', '1');
        ['phone', 'gender', 'address', 'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship', 'notes'].forEach((field) => {
            if (form[field].trim() !== '') {
                data.append(field, form[field].trim());
            }
        });
        data.append('is_student', form.is_student ? '1' : '0');
        data.append('sms_consent_given', form.sms_consent_given ? '1' : '0');
        data.append('marketing_consent', form.marketing_consent ? '1' : '0');
        data.append('pin_enabled', form.pin_enabled ? '1' : '0');
        data.append('enroll_fingerprint', form.enroll_fingerprint ? '1' : '0');
        data.append('photo_required', form.photo_required ? '1' : '0');

        if (form.membership_plan_id !== '') {
            data.append('membership_plan_id', form.membership_plan_id);
            if (form.membership_start_date) {
                data.append('membership_start_date', form.membership_start_date);
            }
            if (form.billing_start_date) {
                data.append('billing_start_date', form.billing_start_date);
            }
        }

        if (photo?.file) {
            data.append('photo', photo.file);
        } else if (photo?.dataUrl) {
            data.append('photo_captured', photo.dataUrl);
        }

        setSubmitting(true);
        try {
            const response = await fetch(payload.urls.store, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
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
                } else {
                    setSubmitError(body.message ?? 'The member could not be created. Check the form and try again.');
                }

                return;
            }

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const body = await response.json();
            clearDraft();
            setResult(body);
        } catch (submitFailure) {
            console.error('Member create failed.', submitFailure);
            setSubmitError('The member could not be created — the request failed. Check your connection and try again.');
        } finally {
            setSubmitting(false);
        }
    };

    if (!payload) {
        return (
            <div className="members-create">
                <section className="mc-card">
                    <h1 className="mc-card-title">Add New Member</h1>
                    <p className="mc-card-sub">The page data could not be loaded. Refresh the page to try again.</p>
                </section>
            </div>
        );
    }

    return (
        <div className="members-create">
            <header className="mc-header">
                <a className="mc-back" href={payload.urls.index}>
                    <ChevronLeft size={14} aria-hidden="true" /> Back to Members
                </a>
                <h1 className="mc-title">Add New Member</h1>
                <p className="mc-sub">Create a new member account for your gym.</p>
            </header>

            <Stepper
                steps={steps}
                activeKey={activeStep}
                onSelect={(key) => scrollToSection(stepTargets[key])}
            />

            <div className="mc-layout">
                <div className="mc-main">
                    <div ref={sectionRefs.photo}>
                        <PhotoSection
                            photo={photo}
                            onPhotoChange={onPhotoChange}
                            maxPhotoMb={payload.maxPhotoMb}
                            error={errors.photo || errors.photo_captured}
                        />
                    </div>

                    <div ref={sectionRefs.personal}>
                        <PersonalSection form={form} errors={errors} onChange={onChange} dobMax={payload.dobMax} />
                    </div>

                    <EmergencySection form={form} errors={errors} onChange={onChange} />

                    <div ref={sectionRefs.access}>
                        <AccessSection form={form} onChange={onChange} />
                    </div>

                    <div ref={sectionRefs.membership}>
                        <MembershipSection
                            form={form}
                            errors={errors}
                            onChange={onChange}
                            plans={plans}
                            plansUrl={payload.urls.plans}
                            today={today}
                        />
                    </div>

                    <NotesSection form={form} errors={errors} onChange={onChange} />

                    <div id="mc-review-anchor" ref={sectionRefs.review} className="mc-footer">
                        {submitError && <p className="mc-field-error mc-footer-error" role="alert">{submitError}</p>}
                        {draftNotice && <p className="mc-footer-notice" role="status">{draftNotice}</p>}
                        <div className="mc-footer-actions">
                            <a className="mc-btn mc-btn-ghost" href={payload.urls.index}>Cancel</a>
                            <button type="button" className="mc-btn mc-btn-ghost" onClick={saveDraft}>
                                <Save size={14} aria-hidden="true" /> Save Draft
                            </button>
                            <button type="button" className="mc-btn mc-btn-primary" disabled={submitting} onClick={submit}>
                                {submitting
                                    ? <Loader2 size={14} className="mc-spin" aria-hidden="true" />
                                    : <UserPlus size={14} aria-hidden="true" />}
                                {submitting ? 'Creating…' : 'Create Member'}
                            </button>
                        </div>
                    </div>
                </div>

                <PreviewRail form={form} photo={photo} plan={selectedPlan} hasDraft={hasDraft} />
            </div>

            {result && <SuccessOverlay result={result} />}
        </div>
    );
}
