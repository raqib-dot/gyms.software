import React from 'react';
import { KeyRound } from 'lucide-react';
import { Card, NumberInput, Toggle } from './ui.jsx';

function Rule({ id, title, text, error, children }) {
    return (
        <div className="ga-rule">
            <div>
                <label htmlFor={id}>{title}</label>
                <p>{text}</p>
                {error ? <p className="ga-error">{error}</p> : null}
            </div>
            <div className="ga-rule-control">{children}</div>
        </div>
    );
}

/**
 * The entry rules the kiosk enforces. Each one changes what a terminal does,
 * so the wording says what happens rather than what is stored.
 */
export default function RulesCard({ facts, form, errors, disabled, onChange }) {
    const error = (field) => errors[`rules.${field}`];

    return (
        <Card
            id="ga-rules"
            title={(
                <span className="ga-card-title">
                    <KeyRound size={17} aria-hidden="true" />
                    Entry rules
                </span>
            )}
            description="A change made here applies to every terminal. The four switches can also be set for one terminal on Terminals."
        >
            <div className="ga-rules">
                <Rule
                    id="ga-rule-attempts"
                    title="Lock a terminal after failed PINs"
                    text={`Wrong PINs in a row before the terminal stops accepting them. ${facts.lockedOutToday} lockout${facts.lockedOutToday === 1 ? '' : 's'} today.`}
                    error={error('pin_max_attempts')}
                >
                    <NumberInput
                        id="ga-rule-attempts"
                        value={form.pin_max_attempts}
                        onChange={(value) => onChange('pin_max_attempts', value)}
                        disabled={disabled}
                        error={error('pin_max_attempts')}
                        min={3}
                        max={20}
                    />
                </Rule>

                <Rule
                    id="ga-rule-lockout"
                    title="Keep it locked for"
                    text="Minutes before that terminal will take a PIN again."
                    error={error('pin_lockout_minutes')}
                >
                    <NumberInput
                        id="ga-rule-lockout"
                        value={form.pin_lockout_minutes}
                        onChange={(value) => onChange('pin_lockout_minutes', value)}
                        disabled={disabled}
                        error={error('pin_lockout_minutes')}
                        min={1}
                        max={120}
                    />
                </Rule>

                <Rule
                    id="ga-rule-guests"
                    title="Let guests sign in at a kiosk"
                    text="Visitors without a membership can record their entry themselves."
                >
                    <Toggle
                        id="ga-rule-guests"
                        checked={form.allow_guest_checkin}
                        onChange={(value) => onChange('allow_guest_checkin', value)}
                        disabled={disabled}
                        label="Let guests sign in at a kiosk"
                    />
                </Rule>

                <Rule
                    id="ga-rule-precheck"
                    title="Check for a duplicate fingerprint at sign-up"
                    text="Stops one person joining twice under two names."
                >
                    <Toggle
                        id="ga-rule-precheck"
                        checked={form.registration_fingerprint_precheck}
                        onChange={(value) => onChange('registration_fingerprint_precheck', value)}
                        disabled={disabled}
                        label="Check for a duplicate fingerprint at sign-up"
                    />
                </Rule>

                <Rule
                    id="ga-rule-otp"
                    title="Verify the email address at sign-up"
                    text="The kiosk emails a link. The member taps it on their phone and the screen carries on by itself."
                >
                    <Toggle
                        id="ga-rule-otp"
                        checked={form.registration_require_email_otp}
                        onChange={(value) => onChange('registration_require_email_otp', value)}
                        disabled={disabled}
                        label="Verify the email address at sign-up"
                    />
                </Rule>

                <Rule
                    id="ga-rule-photo"
                    title="Take a photo at sign-up"
                    text="Staff see it beside the member on the front desk screen."
                >
                    <Toggle
                        id="ga-rule-photo"
                        checked={form.registration_collect_photo}
                        onChange={(value) => onChange('registration_collect_photo', value)}
                        disabled={disabled}
                        label="Take a photo at sign-up"
                    />
                </Rule>
            </div>

            <dl className="ga-facts">
                <div>
                    <dt>Ways in</dt>
                    <dd>
                        {facts.methods.length ? facts.methods.join(', ') : 'Set per terminal'}
                        <span className="ga-fact-sub">{facts.methodsNote}</span>
                    </dd>
                </div>
                <div>
                    <dt>If one fails</dt>
                    <dd>
                        <span className="ga-fact-sub ga-fact-only">{facts.fallback}</span>
                    </dd>
                </div>
                <div>
                    <dt>Entries reviewed by staff</dt>
                    <dd>
                        {facts.reviews30Days}
                        <span className="ga-fact-sub">In the last 30 days</span>
                    </dd>
                </div>
            </dl>

            <p className="ga-hint">
                Which methods a terminal offers is set on <a href={facts.terminalsUrl}>Terminals</a>.
            </p>
        </Card>
    );
}
