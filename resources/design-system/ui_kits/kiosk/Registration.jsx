/* global React, KioskIcon */
const { useState: useStateReg } = React;

function Registration({ onSuccess, onCancel }) {
  const [step, setStep] = useStateReg(1);
  const [form, setForm] = useStateReg({
    firstName: "", lastName: "", email: "", phone: "",
    dob: "", emergency: "", waiver: false, marketing: false
  });
  const upd = (k) => (e) => setForm(f => ({ ...f, [k]: e.target.value }));
  const tog = (k) => () => setForm(f => ({ ...f, [k]: !f[k] }));

  const canStep1 = form.firstName && form.lastName && form.email && form.phone;
  const canStep2 = form.dob && form.emergency;
  const canSubmit = form.waiver;

  return (
    <div className="kiosk-body" style={{ alignItems: "stretch", justifyContent: "flex-start", paddingTop: 20 }}>
      <div className="reg-shell">
        <div className="reg-head">
          <h1 className="reg-title">Welcome to Iron Paradise.</h1>
          <p className="reg-subtitle">Sign up at the desk in two minutes. Day pass works the moment you finish.</p>
          <div className="reg-progress">
            {[1, 2, 3].map(s => (
              <div key={s} className={"reg-progress-step" + (step >= s ? " is-done" : "")}>
                <span className="reg-progress-num">{step > s ? "✓" : s}</span>
                <span className="reg-progress-label">
                  {s === 1 ? "About you" : s === 2 ? "Safety info" : "Sign & finish"}
                </span>
              </div>
            ))}
            <div className="reg-progress-track">
              <div className="reg-progress-fill" style={{ width: `${(step - 1) * 50}%` }} />
            </div>
          </div>
        </div>

        {step === 1 && (
          <div className="reg-form">
            <div className="reg-field-row">
              <label className="reg-field">
                <span className="reg-label">First name</span>
                <input className="reg-input" value={form.firstName} onChange={upd("firstName")} placeholder="Olivia" autoFocus />
              </label>
              <label className="reg-field">
                <span className="reg-label">Last name</span>
                <input className="reg-input" value={form.lastName} onChange={upd("lastName")} placeholder="Bennett" />
              </label>
            </div>
            <label className="reg-field">
              <span className="reg-label">Email</span>
              <input className="reg-input" type="email" value={form.email} onChange={upd("email")} placeholder="olivia@example.com" />
            </label>
            <label className="reg-field">
              <span className="reg-label">Mobile phone</span>
              <input className="reg-input" type="tel" value={form.phone} onChange={upd("phone")} placeholder="+44 7700 900000" />
            </label>
            <p className="reg-hint">We text your day-pass QR & class reminders here.</p>
          </div>
        )}

        {step === 2 && (
          <div className="reg-form">
            <label className="reg-field">
              <span className="reg-label">Date of birth</span>
              <input className="reg-input" type="date" value={form.dob} onChange={upd("dob")} />
            </label>
            <label className="reg-field">
              <span className="reg-label">Emergency contact</span>
              <input className="reg-input" value={form.emergency} onChange={upd("emergency")} placeholder="Name & phone number" />
            </label>
            <div className="reg-card">
              <p className="reg-card-eyebrow">Membership</p>
              <p className="reg-card-title">Day pass — £12</p>
              <p className="reg-card-meta">Single visit · valid until close today · upgrade to monthly any time at the desk.</p>
            </div>
          </div>
        )}

        {step === 3 && (
          <div className="reg-form">
            <div className="reg-waiver">
              <p className="reg-waiver-title">Liability & safety waiver</p>
              <div className="reg-waiver-body">
                <p>I confirm I'm physically able to exercise and acknowledge that gym activity carries risk. I'll use equipment safely, follow staff guidance, and seek help if I feel unwell.</p>
                <p>I consent to Iron Paradise storing my contact details for membership administration under UK GDPR.</p>
              </div>
            </div>

            <label className="reg-check">
              <input type="checkbox" checked={form.waiver} onChange={tog("waiver")} />
              <span className="reg-check-box" />
              <span className="reg-check-text">
                <strong>I accept the waiver & data terms.</strong> Required to finish.
              </span>
            </label>
            <label className="reg-check">
              <input type="checkbox" checked={form.marketing} onChange={tog("marketing")} />
              <span className="reg-check-box" />
              <span className="reg-check-text">
                Send me class reminders and the monthly newsletter.
              </span>
            </label>
          </div>
        )}

        <div className="reg-actions">
          <button className="kiosk-back" onClick={() => step === 1 ? onCancel() : setStep(step - 1)}>
            <KioskIcon name="arrow-left" size={16} strokeWidth={2.2} />
            {step === 1 ? "Cancel" : "Back"}
          </button>
          {step < 3 ? (
            <button className="reg-next"
                    disabled={(step === 1 && !canStep1) || (step === 2 && !canStep2)}
                    onClick={() => setStep(step + 1)}>
              Continue
              <KioskIcon name="arrow-left" size={16} strokeWidth={2.2} />
            </button>
          ) : (
            <button className="reg-next is-finish" disabled={!canSubmit} onClick={onSuccess}>
              <KioskIcon name="check" size={18} strokeWidth={2.4} />
              Sign up & sign in
            </button>
          )}
        </div>
      </div>
    </div>
  );
}

window.Registration = Registration;
