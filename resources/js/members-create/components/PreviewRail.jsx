import React from 'react';
import {
    Calendar, CalendarClock, Camera, CheckCircle2, CreditCard, Fingerprint,
    GraduationCap, Info, KeyRound, Mail, Phone, UserRound, Users,
} from 'lucide-react';

const formatDisplayDate = (iso) => {
    if (!iso) {
        return null;
    }
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
};

function Row({ icon: Icon, label, value, valueTag = null }) {
    return (
        <div className="mc-rail-row">
            <span className="mc-rail-row-label">
                <Icon size={14} aria-hidden="true" /> {label}
            </span>
            {valueTag ?? <span className={`mc-rail-row-value${value ? '' : ' is-empty'}`}>{value || '—'}</span>}
        </div>
    );
}

function AccessBadge({ tone, children }) {
    return <span className={`mc-badge is-${tone}`}>{children}</span>;
}

export default function PreviewRail({ form, photo, plan, hasDraft }) {
    const name = `${form.first_name} ${form.last_name}`.trim();
    const photoState = photo ? { tone: 'green', label: 'Added' }
        : form.photo_required ? { tone: 'red', label: 'Required' }
            : { tone: 'gray', label: 'Optional' };

    const nextSteps = [
        {
            icon: UserRound,
            title: 'Create member',
            sub: 'Save all details and create the member profile.',
        },
        form.pin_enabled
            ? { icon: KeyRound, title: 'Generate PIN', sub: 'A unique 5-digit PIN is generated automatically.' }
            : { icon: KeyRound, title: 'No PIN yet', sub: 'Generate one later with "Reset PIN" on the member\'s profile.' },
        {
            icon: Camera,
            title: 'Optional photo review',
            sub: 'Review or retake the member photo if needed.',
        },
        form.enroll_fingerprint
            ? { icon: Fingerprint, title: 'Fingerprint enrollment', sub: 'The enrollment card opens right after creation.' }
            : { icon: Fingerprint, title: 'Optional fingerprint enrollment', sub: 'Enroll fingerprint later at the gym.' },
        form.pin_enabled
            ? { icon: CheckCircle2, title: 'Ready for check-in', sub: 'Member can now check in using PIN.' }
            : { icon: CheckCircle2, title: 'Ready for check-in', sub: 'Member can check in once a PIN or fingerprint is added.' },
    ];

    return (
        <aside className="mc-rail">
            <section className="mc-card">
                <header className="mc-rail-head">
                    <h2 className="mc-card-title">Member Preview</h2>
                    {hasDraft && <span className="mc-badge is-amber">Draft</span>}
                </header>

                <div className="mc-rail-identity">
                    <div className="mc-rail-avatar">
                        {photo ? (
                            <img src={photo.dataUrl} alt="" />
                        ) : (
                            <UserRound size={38} aria-hidden="true" />
                        )}
                        <span className="mc-rail-avatar-cam" aria-hidden="true"><Camera size={12} /></span>
                    </div>
                    <p className="mc-rail-name">{name || 'New Member'}</p>
                    <p className="mc-rail-status">Not created yet</p>
                </div>

                <div className="mc-rail-rows">
                    <Row icon={Mail} label="Email" value={form.email} />
                    <Row icon={Phone} label="Phone" value={form.phone} />
                    <Row icon={Calendar} label="DOB" value={formatDisplayDate(form.date_of_birth)} />
                    <Row icon={Users} label="Gender" value={form.gender} />
                    <Row icon={GraduationCap} label="Student" value={form.is_student ? 'Yes' : 'No'} />
                </div>

                <h3 className="mc-rail-subhead">Membership</h3>
                <div className="mc-rail-rows">
                    <Row
                        icon={CreditCard}
                        label="Plan"
                        valueTag={plan
                            ? <span className="mc-badge is-blue">{plan.name}</span>
                            : <span className="mc-badge is-gray">No membership</span>}
                    />
                    <Row icon={Calendar} label="Start Date" value={plan ? formatDisplayDate(form.membership_start_date) : null} />
                    <Row icon={CalendarClock} label="Billing Start" value={plan ? formatDisplayDate(form.billing_start_date) : null} />
                </div>

                <h3 className="mc-rail-subhead">Access Methods</h3>
                <div className="mc-rail-rows">
                    <Row
                        icon={KeyRound}
                        label="PIN Check-in"
                        valueTag={<AccessBadge tone={form.pin_enabled ? 'green' : 'gray'}>{form.pin_enabled ? 'Enabled' : 'Disabled'}</AccessBadge>}
                    />
                    <Row
                        icon={Fingerprint}
                        label="Fingerprint"
                        valueTag={<AccessBadge tone={form.enroll_fingerprint ? 'blue' : 'amber'}>{form.enroll_fingerprint ? 'Enroll later' : 'Not enrolled'}</AccessBadge>}
                    />
                    <Row
                        icon={Camera}
                        label="Sign-up Photo"
                        valueTag={<AccessBadge tone={photoState.tone}>{photoState.label}</AccessBadge>}
                    />
                </div>

                {form.pin_enabled && (
                    <div className="mc-banner mc-rail-banner">
                        <Info size={15} aria-hidden="true" />
                        <div>
                            <p className="mc-banner-title">PIN will be generated automatically</p>
                            <p>A unique 5-digit PIN will be shown after creating the member.</p>
                        </div>
                    </div>
                )}
            </section>

            <section className="mc-card">
                <h2 className="mc-card-title">What happens next?</h2>
                <ol className="mc-next-list">
                    {nextSteps.map((step, index) => (
                        <li key={step.title} className="mc-next-item">
                            <span className="mc-next-glyph" aria-hidden="true"><step.icon size={14} /></span>
                            <span className="mc-next-copy">
                                <span className="mc-next-title">
                                    <span className="mc-next-index">{index + 1}</span> {step.title}
                                </span>
                                <span className="mc-next-sub">{step.sub}</span>
                            </span>
                        </li>
                    ))}
                </ol>
            </section>
        </aside>
    );
}
