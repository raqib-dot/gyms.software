import React, { useState } from 'react';
import { Banner, Form, Pill, Switch } from './ui';

export default function PartnerConnectPanel({ connect, csrf }) {
    const [environment, setEnvironment] = useState(connect.environment?.selected === 'live' ? 'live' : 'sandbox');
    const startHref = (button) => {
        const params = new URLSearchParams({ environment });
        if (button?.initialView) {
            params.set('initial_view', button.initialView);
        }

        return `${button?.basePath ?? ''}?${params.toString()}`;
    };
    const connectHref = startHref(connect.connectButton);

    return (
        <div className="si-stack">
            <div className="si-panel">
                <p className="si-head-kicker">{connect.kicker}</p>
                <p className="si-panel-title" style={{ marginTop: 4 }}>{connect.title}</p>
                <p className="si-panel-sub">{connect.subtitle}</p>
                <p className="si-panel-sub">{connect.note}</p>
            </div>

            <Form action={connect.toggle.action} method="PUT" csrf={csrf} className="si-panel">
                <div className="si-toggle-row">
                    <div>
                        <p className="si-panel-title">{connect.toggle.title}</p>
                        <p className="si-panel-sub">{connect.toggle.help}</p>
                    </div>
                    <Switch name="enabled" defaultChecked={connect.toggle.enabled} label={connect.toggle.title} />
                </div>
                <div className="si-actions-row" style={{ justifyContent: 'flex-end', marginTop: 10 }}>
                    <button type="submit" className="btn-secondary">{connect.toggle.saveLabel}</button>
                </div>
            </Form>

            {connect.connectionStatus ? (
                <div className="si-chip-row">
                    <span className="si-foot-note">{connect.connectionStatus.label}:</span>
                    <Pill tone={connect.connectionStatus.tone} dot>{connect.connectionStatus.value}</Pill>
                    {connect.connectionStatus.accountValue ? (
                        <>
                            <span className="si-foot-note">{connect.connectionStatus.accountLabel}:</span>
                            <Pill tone={connect.connectionStatus.accountTone}>{connect.connectionStatus.accountValue}</Pill>
                        </>
                    ) : null}
                </div>
            ) : null}

            {connect.connected ? (
                <>
                    <div className="si-chip-row">
                        {connect.chips.map((chip, index) => (
                            index === 0
                                ? <Pill key={chip.label} tone={chip.tone} dot>{chip.label}</Pill>
                                : <span key={chip.label} className="si-chip">{chip.label}</span>
                        ))}
                    </div>
                    <p className="si-foot-note">
                        {connect.lastVerified.label}: <strong>{connect.lastVerified.value}</strong>
                    </p>
                    {connect.meta.length > 0 ? (
                        <p className="si-foot-note">
                            {connect.meta.map((item, index) => (
                                <React.Fragment key={item.label}>
                                    {index > 0 ? ' · ' : ''}
                                    {item.label}: <strong>{item.value}</strong>
                                </React.Fragment>
                            ))}
                        </p>
                    ) : null}
                </>
            ) : null}

            <div className="si-actions-row">
                {connect.disconnect ? (
                    <Form action={connect.disconnect.action} method="DELETE" csrf={csrf}>
                        <button type="submit" className="btn-secondary">{connect.disconnect.label}</button>
                    </Form>
                ) : null}

                <select
                    className="form-input"
                    style={{ width: 'auto', flex: 'none' }}
                    value={environment}
                    onChange={(event) => setEnvironment(event.target.value === 'live' ? 'live' : 'sandbox')}
                    disabled={connect.environment.disabled}
                    aria-label="Environment"
                >
                    {connect.environment.options.map((option) => (
                        <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                </select>

                {connect.connectButton.enabled ? (
                    <a href={connectHref} className="btn btn-primary whitespace-nowrap">{connect.connectButton.label}</a>
                ) : (
                    <span className="btn btn-primary opacity-60 pointer-events-none cursor-not-allowed whitespace-nowrap">
                        {connect.connectButton.label}
                    </span>
                )}

                {connect.signupButton ? (
                    connect.signupButton.enabled ? (
                        <a href={startHref(connect.signupButton)} className="btn-secondary whitespace-nowrap">{connect.signupButton.label}</a>
                    ) : (
                        <span className="btn-secondary opacity-60 pointer-events-none cursor-not-allowed whitespace-nowrap">
                            {connect.signupButton.label}
                        </span>
                    )
                ) : null}

                <Form action={connect.test.action} method="POST" csrf={csrf}>
                    <button type="submit" className="btn-secondary" disabled={!connect.test.enabled}>
                        {connect.test.label}
                    </button>
                </Form>

                {connect.managedOnboarding ? (
                    <Form action={connect.managedOnboarding.action} method="POST" csrf={csrf}>
                        <button type="submit" className="btn-secondary whitespace-nowrap">
                            {connect.managedOnboarding.label}
                        </button>
                    </Form>
                ) : null}
            </div>

            {connect.signupButton?.help ? (
                <p className="si-foot-note">{connect.signupButton.help}</p>
            ) : null}

            {connect.links.length > 0 ? (
                <div className="si-actions-row">
                    {connect.links.map((link) => (
                        <a
                            key={link.href}
                            href={link.href}
                            className="btn-secondary"
                            target={link.external ? '_blank' : undefined}
                            rel={link.external ? 'noreferrer' : undefined}
                        >
                            {link.label}
                        </a>
                    ))}
                </div>
            ) : null}

            {connect.banners.map((banner, index) => (
                <Banner
                    key={`${banner.title}-${index}`}
                    tone={banner.tone}
                    title={banner.title}
                    message={banner.message}
                    actionUrl={banner.actionUrl}
                    actionLabel={banner.actionLabel}
                />
            ))}
        </div>
    );
}
