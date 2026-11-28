import React, { useCallback, useEffect, useRef, useState } from 'react';
import Sidebar from '../member-dashboard/components/Sidebar';
import Topbar from '../member-dashboard/components/Topbar';
import Icon from '../member-dashboard/icons';

function Pill({ pill }) {
    if (!pill) {
        return null;
    }

    return <span className={`mpb-pill is-${pill.tone}`}>{pill.label}</span>;
}

function StatTiles({ stats }) {
    return (
        <div className="mpb-stats" data-testid="member-billing-stats">
            {stats.map((stat) => (
                <div className={`mpb-stat is-${stat.key}${stat.tone ? ` tone-${stat.tone}` : ''}`} key={stat.key}>
                    <span className="mpb-stat-icon"><Icon name={stat.icon} size={20} /></span>
                    <div className="mpb-stat-copy">
                        <span className="mpb-stat-label">{stat.label}</span>
                        {stat.pill
                            ? <span className="mpb-stat-pillrow"><strong className="mpb-stat-value">{stat.value}</strong><Pill pill={stat.pill} /></span>
                            : <strong className="mpb-stat-value">{stat.value}</strong>}
                        {stat.sub && <span className="mpb-stat-sub">{stat.sub}</span>}
                    </div>
                </div>
            ))}
        </div>
    );
}

function MembershipPanel({ membership }) {
    return (
        <section className="mpd-card mpb-panel" data-testid="member-billing-membership">
            <h2 className="mpb-panel-title">{membership.title}</h2>

            <div className="mpb-plan">
                <span className="mpb-plan-icon"><Icon name="dumbbell" size={26} /></span>
                <div className="mpb-plan-copy">
                    <span className={`mpb-pill ${membership.status.ok ? 'is-ok' : 'is-muted'}`}>
                        {membership.status.label}
                    </span>
                    <strong className="mpb-plan-name">{membership.plan_name}</strong>
                    {membership.plan_copy && <span className="mpb-plan-price">{membership.plan_copy}</span>}
                </div>
            </div>

            <div className="mpb-rows">
                {membership.rows.map((row) => (
                    <div className="mpb-row" key={row.key}>
                        <span className="mpb-row-label">
                            <Icon name={row.icon} size={15} />
                            {row.label}
                        </span>
                        <span className="mpb-row-value">{row.value}</span>
                    </div>
                ))}
            </div>

            {membership.inactive_help && <p className="mpb-help-copy">{membership.inactive_help}</p>}

            {membership.manage && (
                <a className="mpb-panel-link" href={membership.manage.href} data-testid="member-billing-manage-membership">
                    {membership.manage.label}
                    <Icon name="chevronRight" size={15} />
                </a>
            )}
        </section>
    );
}

function PaymentMethodPanel({ paymentMethod }) {
    return (
        <section className="mpd-card mpb-panel" data-testid="member-billing-payment-method">
            <div className="mpb-panel-head">
                <h2 className="mpb-panel-title">{paymentMethod.title}</h2>
                <span className={`mpb-autopay${paymentMethod.autopay.on ? ' is-on' : ''}`}>
                    <Icon name="clock" size={13} />
                    {paymentMethod.autopay.label}
                </span>
            </div>

            <div className="mpb-method">
                <span className="mpb-method-icon"><Icon name={paymentMethod.method.icon} size={22} /></span>
                <div className="mpb-method-copy">
                    <span className="mpb-method-toprow">
                        <strong>{paymentMethod.method.label}</strong>
                        <Pill pill={paymentMethod.method.status} />
                    </span>
                    {paymentMethod.method.reference && (
                        <span className="mpb-method-ref">{paymentMethod.method.reference}</span>
                    )}
                    {paymentMethod.method.sub && <span className="mpb-method-sub">{paymentMethod.method.sub}</span>}
                </div>
            </div>

            {paymentMethod.alert && (
                <p className="mpb-alert" role="alert" data-testid="member-billing-alert">{paymentMethod.alert.copy}</p>
            )}

            {paymentMethod.address && (
                <div className="mpb-address">
                    <span className="mpb-address-title">{paymentMethod.address.title}</span>
                    {paymentMethod.address.lines.map((line, index) => (
                        <span key={index}>{line}</span>
                    ))}
                </div>
            )}

            {paymentMethod.setup_copy && !paymentMethod.alert && (
                <p className="mpb-help-copy">{paymentMethod.setup_copy}</p>
            )}

            {paymentMethod.cta && (
                <div className="mpb-cta-row">
                    <a
                        className={`mpb-btn${paymentMethod.cta.primary ? ' is-primary' : ''}`}
                        href={paymentMethod.cta.href}
                        data-testid="member-billing-setup-cta"
                    >
                        <Icon name="card" size={16} />
                        {paymentMethod.cta.label}
                    </a>
                </div>
            )}

            {paymentMethod.available_methods.length > 0 && (
                <div className="mpb-chips">
                    {paymentMethod.available_methods.map((method) => (
                        <span className="mpb-chip" key={method.key}>{method.label}</span>
                    ))}
                </div>
            )}

            <p className="mpb-secure">
                <Icon name="lock" size={13} />
                {paymentMethod.secure_note}
            </p>
        </section>
    );
}

function PaymentsTable({ payments, t }) {
    const [rows, setRows] = useState(payments.rows);
    const [page, setPage] = useState(payments.page);
    const [lastPage, setLastPage] = useState(payments.last_page);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);

    const loadMore = useCallback(async () => {
        setLoading(true);
        setError(false);

        try {
            const response = await fetch(`${payments.data_path}?page=${page + 1}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const data = await response.json();
            setRows((current) => [...current, ...data.rows]);
            setPage(data.page);
            setLastPage(data.last_page);
        } catch {
            setError(true);
        } finally {
            setLoading(false);
        }
    }, [payments.data_path, page]);

    const hasMore = payments.data_path && page < lastPage;

    return (
        <section className="mpd-card mpb-payments" id="member-billing-payments" data-testid="member-billing-payments">
            <div className="mpb-panel-head">
                <h2 className="mpb-panel-title">
                    <Icon name="invoice" size={16} />
                    {payments.title}
                </h2>
                {hasMore && (
                    <button
                        type="button"
                        className="mpb-viewall"
                        onClick={loadMore}
                        disabled={loading}
                        data-testid="member-billing-load-more"
                    >
                        {loading ? t.loading : t.load_more}
                    </button>
                )}
            </div>

            {rows.length === 0 ? (
                <div className="mpd-empty" data-testid="member-billing-empty">{t.no_payments}</div>
            ) : (
                <div className="mpb-table-wrap">
                    <table className="mpb-table">
                        <thead>
                            <tr>
                                <th>{t.col_reference}</th>
                                <th>{t.col_date}</th>
                                <th>{t.col_description}</th>
                                <th className="is-amount">{t.col_amount}</th>
                                <th>{t.col_status}</th>
                                <th>{t.col_action}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id} data-testid="member-billing-payment-row">
                                    <td className="mpb-td-ref">{row.reference}</td>
                                    <td>{row.date_label}</td>
                                    <td className="mpb-td-desc">{row.description}</td>
                                    <td className="is-amount">{row.amount_label}</td>
                                    <td><Pill pill={row.status} /></td>
                                    <td>
                                        {row.receipt_url ? (
                                            <a
                                                className="mpb-receipt-link"
                                                href={row.receipt_url}
                                                target="_blank"
                                                rel="noopener"
                                                data-testid="member-billing-receipt-link"
                                            >
                                                <Icon name="download" size={15} />
                                                {t.view_receipt}
                                            </a>
                                        ) : (
                                            <span className="mpb-td-none">—</span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {error && <p className="mpb-load-error" role="alert">{t.load_error}</p>}
        </section>
    );
}

function LastPaymentBanner({ lastPayment }) {
    if (!lastPayment) {
        return null;
    }

    return (
        <section className={`mpb-lastpay tone-${lastPayment.tone}`} data-testid="member-billing-last-payment">
            <span className="mpb-lastpay-icon">
                <Icon name={lastPayment.tone === 'ok' ? 'check' : 'close'} size={16} />
            </span>
            <div className="mpb-lastpay-copy">
                <span>{lastPayment.title}</span>
                <strong>{lastPayment.amount}</strong>
                {lastPayment.copy && <em>{lastPayment.copy}</em>}
            </div>
        </section>
    );
}

function HistoryRail({ history, onViewAll }) {
    return (
        <section className="mpd-card mpb-history" data-testid="member-billing-history">
            <div className="mpb-panel-head">
                <h2 className="mpb-panel-title">
                    <Icon name="clock" size={16} />
                    {history.title}
                </h2>
            </div>

            {history.items.length === 0 ? (
                <div className="mpd-empty">{history.empty}</div>
            ) : (
                <div className="mpb-timeline">
                    {history.items.map((item, index) => (
                        <div className="mpb-timeline-item" key={index}>
                            <span className={`mpb-timeline-dot is-${item.status.tone}`} />
                            <div className="mpb-timeline-copy">
                                <strong>{item.date_label}</strong>
                                <span>{item.copy}</span>
                            </div>
                            <Pill pill={item.status} />
                        </div>
                    ))}
                </div>
            )}

            <button type="button" className="mpb-panel-link" onClick={onViewAll} data-testid="member-billing-view-history">
                {history.view_all_label}
                <Icon name="chevronRight" size={15} />
            </button>
        </section>
    );
}

function DetailsPanel({ details }) {
    return (
        <section className="mpd-card mpb-details" data-testid="member-billing-details">
            <div className="mpb-panel-head">
                <h2 className="mpb-panel-title">
                    <Icon name="gear" size={16} />
                    {details.title}
                </h2>
                {details.manage && (
                    <a className="mpb-manage-link" href={details.manage.href}>{details.manage.label}</a>
                )}
            </div>

            <div className="mpb-rows">
                {details.rows.map((row) => (
                    <div className="mpb-row" key={row.key}>
                        <span className="mpb-row-label">
                            <Icon name={row.icon} size={15} />
                            {row.label}
                        </span>
                        <span className="mpb-row-value">{row.value}</span>
                    </div>
                ))}
            </div>
        </section>
    );
}

function FlashNotice({ flash }) {
    if (!flash || (!flash.notice && !flash.error)) {
        return null;
    }

    return (
        <div className={`mpb-flash${flash.error ? ' is-error' : ''}`} role={flash.error ? 'alert' : 'status'} data-testid="member-billing-flash">
            {flash.error || flash.notice}
        </div>
    );
}

function PastDueBanner({ pastDue, csrf }) {
    if (!pastDue) {
        return null;
    }

    return (
        <section className="mpb-pastdue" role="alert" data-testid="member-billing-past-due">
            <div className="mpb-pastdue-copy">
                <strong>{pastDue.title}</strong>
                <span>{pastDue.copy}</span>
                <em>{pastDue.blocked_copy}</em>
            </div>
            {pastDue.pay_now ? (
                <form method="POST" action={pastDue.pay_now.endpoint} className="mpb-pastdue-form">
                    <input type="hidden" name="_token" value={csrf} />
                    <label className="mpb-check">
                        <input type="checkbox" name="save_card" value="1" />
                        {pastDue.pay_now.save_card_label}
                    </label>
                    <button type="submit" className="mpb-btn is-primary" data-testid="member-billing-pay-now">
                        <Icon name="card" size={16} />
                        {pastDue.pay_now.label}
                    </button>
                </form>
            ) : (
                pastDue.unavailable_copy && <p className="mpb-help-copy">{pastDue.unavailable_copy}</p>
            )}
        </section>
    );
}

function AddPaymentMethod({ addMethod, csrf }) {
    if (!addMethod) {
        return null;
    }

    return (
        <div className="mpb-addmethod" data-testid="member-billing-add-method">
            <span className="mpb-addmethod-title">{addMethod.title}</span>
            <div className="mpb-cta-row">
                {addMethod.card && (
                    <form method="POST" action={addMethod.card.endpoint}>
                        <input type="hidden" name="_token" value={csrf} />
                        <button type="submit" className="mpb-btn" data-testid="member-billing-save-card">
                            <Icon name="card" size={16} />
                            {addMethod.card.label}
                        </button>
                    </form>
                )}
                {addMethod.direct_debit && (
                    <a className="mpb-btn" href={addMethod.direct_debit.href} data-testid="member-billing-setup-direct-debit">
                        <Icon name="bank" size={16} />
                        {addMethod.direct_debit.label}
                    </a>
                )}
            </div>
            {addMethod.none_copy && <p className="mpb-help-copy">{addMethod.none_copy}</p>}
        </div>
    );
}

function RenewalPanel({ renewal, csrf }) {
    const [mode, setMode] = useState(renewal?.mode);
    const [savedMode, setSavedMode] = useState(renewal?.mode);
    const [state, setState] = useState({ busy: false, message: null, error: false, needsMethod: !renewal?.has_payment_method && renewal?.mode === 'automatic' });

    if (!renewal) {
        return null;
    }

    const dirty = mode !== savedMode;

    const save = async () => {
        setState((current) => ({ ...current, busy: true, message: null, error: false }));
        try {
            const response = await fetch(renewal.endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ mode }),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok || data.success === false) {
                setState({ busy: false, message: data.message || renewal.strings.error, error: true, needsMethod: false });
                return;
            }
            setSavedMode(data.mode || mode);
            setState({ busy: false, message: data.message || renewal.strings.saved, error: false, needsMethod: Boolean(data.needs_payment_method) });
        } catch {
            setState({ busy: false, message: renewal.strings.error, error: true, needsMethod: false });
        }
    };

    return (
        <section className="mpd-card mpb-panel mpb-renewal" data-testid="member-billing-renewal">
            <h2 className="mpb-panel-title">{renewal.title}</h2>

            <div className="mpb-renewal-summary">
                {renewal.summary.map((line, index) => <p key={index}>{line}</p>)}
            </div>

            {renewal.can_choose ? (
                <>
                    <div className="mpb-choices" role="radiogroup" aria-label={renewal.title}>
                        {renewal.options.map((option) => (
                            <label key={option.mode} className={`mpb-choice${mode === option.mode ? ' is-selected' : ''}`}>
                                <input
                                    type="radio"
                                    name="renewal_mode"
                                    value={option.mode}
                                    checked={mode === option.mode}
                                    onChange={() => setMode(option.mode)}
                                    disabled={state.busy}
                                />
                                <span className="mpb-choice-copy">
                                    <strong>{option.label}</strong>
                                    <span>{option.hint}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                    <div className="mpb-cta-row">
                        <button
                            type="button"
                            className="mpb-btn is-primary"
                            disabled={!dirty || state.busy}
                            onClick={save}
                            data-testid="member-billing-renewal-save"
                        >
                            {state.busy ? renewal.strings.saving : renewal.strings.save}
                        </button>
                    </div>
                </>
            ) : (
                renewal.locked_reason && <p className="mpb-help-copy">{renewal.locked_reason}</p>
            )}

            {state.message && (
                <p className={state.error ? 'mpb-load-error' : 'mpb-help-copy'} role={state.error ? 'alert' : 'status'} data-testid="member-billing-renewal-status">
                    {state.message}
                </p>
            )}

            {(state.needsMethod || (savedMode === 'automatic' && !renewal.has_payment_method) || renewal.is_contract) && (
                <AddPaymentMethod addMethod={renewal.add_method} csrf={csrf} />
            )}
        </section>
    );
}

function HelpPanel({ help }) {
    return (
        <section className="mpd-card mpb-help" data-testid="member-billing-help">
            <h2 className="mpb-panel-title">{help.title}</h2>
            <div className="mpb-help-actions">
                {help.actions.map((action) => (
                    <a className="mpb-btn" href={action.href} key={action.key}>
                        <Icon name={action.icon} size={16} />
                        {action.label}
                    </a>
                ))}
            </div>
        </section>
    );
}

export default function MemberBillingApp({ payload }) {
    const [menuOpen, setMenuOpen] = useState(false);
    const logoutFormRef = useRef(null);

    const closeMenu = useCallback(() => setMenuOpen(false), []);
    const logout = useCallback(() => logoutFormRef.current?.submit(), []);
    const scrollToPayments = useCallback(() => {
        document.getElementById('member-billing-payments')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, []);

    useEffect(() => {
        if (menuOpen) {
            document.body.setAttribute('data-mpd-lock', 'true');
        } else {
            document.body.removeAttribute('data-mpd-lock');
        }
    }, [menuOpen]);

    useEffect(() => {
        const onResize = () => {
            if (window.matchMedia('(min-width: 921px)').matches) {
                setMenuOpen(false);
            }
        };
        window.addEventListener('resize', onResize);

        return () => window.removeEventListener('resize', onResize);
    }, []);

    if (!payload) {
        return null;
    }

    const { hero, footer, routes, t } = payload;

    return (
        <div className="mpd-app">
            <Sidebar payload={payload} open={menuOpen} onClose={closeMenu} onLogout={logout} />
            {menuOpen && <button type="button" className="mpd-scrim" onClick={closeMenu} aria-label={t.close_menu} />}

            <div className="mpd-main">
                <Topbar payload={payload} onOpenMenu={() => setMenuOpen(true)} onLogout={logout} />

                <main className="mpd-content">
                    <div className="mpb-hero">
                        <h1 className="mpb-title">{hero.title}</h1>
                        <p className="mpb-subtitle">{hero.copy}</p>
                        <span className="mpb-hero-art" aria-hidden="true"><Icon name="dumbbell" size={120} strokeWidth={1.1} /></span>
                    </div>

                    <FlashNotice flash={payload.flash} />
                    <PastDueBanner pastDue={payload.past_due} csrf={payload.csrf} />

                    <StatTiles stats={payload.stats} />

                    <div className="mpb-layout">
                        <div className="mpb-main-col">
                            <div className="mpb-panels">
                                <MembershipPanel membership={payload.membership} />
                                <PaymentMethodPanel paymentMethod={payload.payment_method} />
                            </div>
                            <RenewalPanel renewal={payload.renewal} csrf={payload.csrf} />
                            <PaymentsTable payments={payload.payments} t={t} />
                        </div>
                        <div className="mpb-rail">
                            <LastPaymentBanner lastPayment={payload.last_payment} />
                            <HistoryRail history={payload.history} onViewAll={scrollToPayments} />
                            <DetailsPanel details={payload.details} />
                            <HelpPanel help={payload.help} />
                        </div>
                    </div>

                    <footer className="mpd-footer">
                        <span>{footer.line}</span>
                        <span className="mpd-footer-brand">
                            {t.powered_by}
                            {footer.platform_logo_url
                                ? <img src={footer.platform_logo_url} alt="gyms.software" />
                                : 'gyms.software'}
                        </span>
                    </footer>
                </main>
            </div>

            <form ref={logoutFormRef} method="POST" action={routes.logout} style={{ display: 'none' }}>
                <input type="hidden" name="_token" value={payload.csrf} />
            </form>
        </div>
    );
}
