import React, { useEffect, useState } from 'react';
import Icon from '../icons';

function CardTitle({ icon, children }) {
    return (
        <h2 className="mpd-card-title">
            <span className="mpd-card-title-icon"><Icon name={icon} size={16} /></span>
            {children}
        </h2>
    );
}

export function MembershipCard({ payload }) {
    const { membership, t } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="badgeCheck">{t.membership_status}</CardTitle>
            </div>
            <div className="mpd-membership">
                <div className="mpd-membership-mark"><Icon name="dumbbell" size={40} /></div>
                <span className={`mpd-pill ${membership.active ? 'is-active' : 'is-inactive'}`}>
                    {membership.status_label}
                </span>
                <h3 className="mpd-plan-name">{membership.plan_name}</h3>
                <p className="mpd-muted">{membership.copy}</p>
            </div>
        </section>
    );
}

function QrFrame({ svg, t, onClick }) {
    const frame = svg
        ? <span dangerouslySetInnerHTML={{ __html: svg }} style={{ display: 'contents' }} />
        : <span className="mpd-qr-fallback">{t.qr_unavailable}</span>;

    if (!onClick) {
        return <div className="mpd-qr-frame">{frame}</div>;
    }

    return (
        <button
            type="button"
            className="mpd-qr-frame"
            onClick={onClick}
            data-testid="member-qr-open"
            aria-haspopup="dialog"
        >
            {frame}
        </button>
    );
}

function WalletButton({ config, label, icon, apple = false, testId }) {
    const className = `mpd-wallet-btn${apple ? ' is-apple' : ''}`;
    const body = (
        <>
            <Icon name={icon} size={17} filled={icon === 'apple'} />
            {label ?? config.label}
        </>
    );

    if (config.is_available && (config.pass_url || config.path)) {
        return <a className={className} href={config.pass_url ?? config.path} data-testid={testId}>{body}</a>;
    }

    return <button type="button" className={className} disabled aria-disabled="true" data-testid={testId}>{body}</button>;
}

export function QrCard({ payload, onEnlarge }) {
    const { qr, t } = payload;
    const wallet = qr.wallet ?? {};

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="qr">{t.qr_access}</CardTitle>
            </div>
            <div className="mpd-qr">
                <QrFrame svg={qr.svg} t={t} onClick={onEnlarge} />
                <p className="mpd-muted">{t.tap_to_enlarge_qr}</p>
                <div className="mpd-wallet-stack">
                    {wallet.apple && <WalletButton config={wallet.apple} label={t.add_to_apple_wallet} icon="apple" apple testId="member-wallet-apple" />}
                    {wallet.google && <WalletButton config={wallet.google} label={t.add_to_google_wallet} icon="globe" testId="member-wallet-google" />}
                    {wallet.settings && <WalletButton config={wallet.settings} label={t.wallet_settings} icon="gear" testId="member-wallet-settings" />}
                </div>
                {wallet.settings && !wallet.settings.is_available && (
                    <p className="mpd-muted">{t.wallet_setup_soon ?? wallet.settings.placeholder_copy}</p>
                )}
            </div>
        </section>
    );
}

export function QrModal({ payload, onClose }) {
    const { qr, t } = payload;

    useEffect(() => {
        const onKey = (event) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };
        document.addEventListener('keydown', onKey);

        return () => document.removeEventListener('keydown', onKey);
    }, [onClose]);

    return (
        <div
            className="mpd-modal-backdrop"
            data-testid="member-qr-modal"
            onClick={(event) => {
                if (event.target === event.currentTarget) {
                    onClose();
                }
            }}
        >
            <div className="mpd-modal" role="dialog" aria-modal="true" aria-labelledby="mpd-qr-modal-title">
                <div className="mpd-modal-head">
                    <strong id="mpd-qr-modal-title">{t.member_qr}</strong>
                    <button type="button" className="mpd-modal-close" onClick={onClose}>{t.close}</button>
                </div>
                <QrFrame svg={qr.svg} t={t} />
                <p className="mpd-muted">{t.enlarged_qr_help}</p>
            </div>
        </div>
    );
}

export function PinCard({ payload }) {
    const { pin, t } = payload;
    const [revealed, setRevealed] = useState(false);
    const dots = Array.from({ length: 5 });

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="lock">{t.club_pin}</CardTitle>
            </div>
            <div className="mpd-pin">
                {pin.is_set ? (
                    <div className="mpd-pin-row">
                        {revealed && pin.can_reveal
                            ? <span className="mpd-pin-value" data-testid="member-pin-value">{pin.value}</span>
                            : (
                                <span className="mpd-pin-dots" aria-label={pin.display}>
                                    {dots.map((_, index) => <i key={index} />)}
                                </span>
                            )}
                        {pin.can_reveal && (
                            <button type="button" className="mpd-pin-toggle" onClick={() => setRevealed((value) => !value)}>
                                <Icon name={revealed ? 'eyeOff' : 'eye'} size={17} />
                                {revealed ? t.hide_pin : t.show_pin}
                            </button>
                        )}
                    </div>
                ) : (
                    <strong>{t.no_pin_set}</strong>
                )}
            </div>
            <p className="mpd-muted mpd-pin-help">
                {pin.is_set
                    ? (pin.can_reveal ? t.pin_reveal_help : t.pin_set_cannot_reveal)
                    : t.no_pin_help}
            </p>
        </section>
    );
}

export function VisitsCard({ payload }) {
    const { visits, t } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="clock">{t.recent_visits}</CardTitle>
            </div>
            {visits.items.length === 0 ? (
                <div className="mpd-empty">{t.no_recent_visits}</div>
            ) : (
                <div className="mpd-list">
                    {visits.items.map((visit, index) => (
                        <div className="mpd-list-row" key={index}>
                            <span className={`mpd-list-check${visit.ok ? '' : ' is-muted'}`}><Icon name="check" size={14} strokeWidth={2.6} /></span>
                            <div className="mpd-list-copy">
                                <strong>{visit.date_label}</strong>
                                {visit.time_label && <span>{visit.time_label}</span>}
                            </div>
                            <span className="mpd-list-chevron"><Icon name="chevronRight" size={16} /></span>
                        </div>
                    ))}
                </div>
            )}
            {visits.view_all_href && (
                <a className="mpd-card-footer-link" href={visits.view_all_href}>
                    <span>{t.view_all_visits}</span>
                    <Icon name="chevronRight" size={16} />
                </a>
            )}
        </section>
    );
}

export function BillingCard({ payload }) {
    const { billing, t } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="invoice">{t.billing_history}</CardTitle>
                {billing.manage_href && (
                    <a className="mpd-card-link" href={billing.manage_href}>
                        {t.manage_billing}
                        <Icon name="external" size={14} />
                    </a>
                )}
            </div>

            {billing.package_detail && (
                <div className="mpd-billing-package">
                    <span>{t.current_package}</span>
                    <strong>{billing.package_detail}</strong>
                </div>
            )}

            {billing.latest_payment ? (
                <div className={`mpd-payment${billing.latest_payment.ok ? '' : ' is-pending'}`}>
                    <span className={`mpd-list-check${billing.latest_payment.ok ? '' : ' is-muted'}`}>
                        <Icon name="check" size={14} strokeWidth={2.6} />
                    </span>
                    <div className="mpd-payment-copy">
                        <span>{t.latest_payment}</span>
                        <strong>{billing.latest_payment.amount_label}</strong>
                        <em>{billing.latest_payment.status_label} • {billing.latest_payment.date_label}</em>
                    </div>
                </div>
            ) : (
                <div className="mpd-empty">{t.no_payments}</div>
            )}

            {billing.manage_href && (
                <a className="mpd-card-footer-link" href={billing.manage_href}>
                    <span>{t.view_all_billing_history}</span>
                    <Icon name="chevronRight" size={16} />
                </a>
            )}
        </section>
    );
}

export function ClassesCard({ payload }) {
    const { classes, t } = payload;

    return (
        <section className="mpd-card">
            <div className="mpd-card-head">
                <CardTitle icon="calendar">{t.upcoming_classes}</CardTitle>
            </div>

            {classes.items.length === 0 ? (
                <div className="mpd-classes-empty">
                    <span className="mpd-classes-art"><Icon name="calendarPlus" size={52} strokeWidth={1.4} /></span>
                    <p className="mpd-muted">{t.no_booked_classes}</p>
                </div>
            ) : (
                <div className="mpd-list">
                    {classes.items.map((booking, index) => (
                        <div className="mpd-list-row" key={index}>
                            <span className="mpd-list-check"><Icon name="check" size={14} strokeWidth={2.6} /></span>
                            <div className="mpd-list-copy">
                                <strong>{booking.class_name}</strong>
                                <span>
                                    {booking.when_label}
                                    {booking.location ? ` · ${booking.location}` : ''}
                                </span>
                            </div>
                            <span className="mpd-list-chevron">{booking.status_label}</span>
                        </div>
                    ))}
                </div>
            )}

            {classes.book_href && (
                <a className="mpd-cta" href={classes.book_href}>
                    <span>{t.book_a_class}</span>
                    <Icon name="chevronRight" size={17} />
                </a>
            )}
        </section>
    );
}
