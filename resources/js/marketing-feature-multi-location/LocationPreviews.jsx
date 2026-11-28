import { t } from '../marketing-i18n/translate';
import React from 'react';
import { AppFrame, Icon, Logo, MemberSummary, MiniAction, Photo, PreviewHeading, Status, locations } from './MultiLocationUi';

export function NetworkHero({ memberImage }) {
    return <AppFrame className="ml-network-hero" label={t("Illustrative connected gym dashboard showing Downtown, Riverside and West End sharing a member record, with access across three linked locations.")}>
        <PreviewHeading title={t("Iron Paradise Fitness")} subtitle={t("Connected locations. Stronger together.")}><Status>{t("Network online")}</Status></PreviewHeading>
        <div className="ml-location-cards">{locations.map((name, index) => <div className="ml-location-card" key={name}><Photo index={index} /><div><strong>{t(name)}</strong><Status>{t("Linked location")}</Status></div></div>)}</div>
        <div className="ml-hero-panels">
            <div className="ml-member-panel"><strong className="ml-mini-title">{t("Member access")}</strong><MemberSummary image={memberImage} /><div className="ml-access-granted"><Icon name="shield" /><span><strong>{t("Full access")}</strong><small>{t("3 of 3 locations")}</small></span></div></div>
            <div className="ml-checkin-options">{[['grid', 'Front Desk'], ['qr', 'Scan QR Code'], ['key', 'Use PIN']].map(([icon, title]) => <span key={title}><Icon name={icon} />{t(title)}</span>)}</div>
            <div className="ml-welcome-card"><Photo index={2} /><div><strong>{t("Welcome back,")}<br />{t("Alex!")}</strong><small>{t("Train at any of our locations.")}</small></div></div>
        </div>
    </AppFrame>;
}

function NetworkMap() {
    return <div className="ml-network-map"><svg viewBox="0 0 180 225" fill="none" aria-hidden="true">
        <path className="ml-map-land" d="m111 8-8 9 8 5-13 10-15-2-4 8 9 8-18 6 7 11-10 7 10 12-13 14 7 13-10 9 10 15-10 8-1 16-13 9-4 14-13 5-5 13-18 7 6 6 20-7 14 5 17-7 8 3 11-8 24 2 17-11 15-3-9-14-3-15-10-11 3-17-14-11 5-17-12-7 5-19-11-10 1-12-11-5 6-9-5-6 15-6 5-13Z" />
        <path className="ml-map-land ml-map-island" d="m34 93-10 6 3 13-10 8 2 18-8 9 8 11 19-6 7-13-7-12 7-14-6-7Z" />
        <path className="ml-map-route" d="M94 78C68 111 123 141 113 168S64 181 72 190" />
        {[[94, 78], [113, 168], [72, 190]].map(([x, y]) => <g key={x}><circle cx={x} cy={y} r="14" className="ml-map-halo" /><path d={`M${x} ${y+12}c-17-19-8-29 0-29s17 10 0 29Z`} className="ml-map-pin" /><circle cx={x} cy={y-7} r="3" fill="white" /></g>)}
    </svg></div>;
}

export function LinkedLocations() {
    return <AppFrame className="ml-linked-preview" label={t("Illustrative linked locations overview with three connected gyms, a network map and one shared member count.")}>
        <PreviewHeading title={t("Linked locations")} subtitle={t("3 locations · All systems connected")} />
        <div className="ml-linked-body"><div className="ml-location-list">{locations.map((name, index) => <div key={name}><Photo index={index} /><span><strong>{t("Iron Paradise · ")}{t(name)}</strong><small>{t("Member records shared")}</small></span><Status /></div>)}<MiniAction>{t("Add location")}</MiniAction></div><NetworkMap /><div className="ml-network-stats"><div><Icon name="building" /><span><strong>3</strong><small>{t("Locations")}<br />{t("Active")}</small></span></div><div><Icon name="users" /><span><strong>1,248</strong><small>{t("Shared members")}</small></span></div><p>{t("A stronger community")}<br />{t("across every location.")}</p></div></div>
    </AppFrame>;
}

export function MemberAccess({ images }) {
    return <div className="ml-access-scene" role="img" aria-label={t("Illustrative member check-in: Sarah Mitchell can use the same membership at Downtown, Riverside and West End.")}>
        <img className="ml-scene-photo" src={images.accessScene} alt="" loading="lazy" decoding="async" />
        <div className="ml-access-terminal"><PreviewHeading title={t("Member access")} /><div className="ml-terminal-body"><div><MemberSummary image={images.member} name="Sarah Mitchell" memberId="#78231" /><div className="ml-access-granted"><Icon name="shield" /><span><strong>{t("Full access")}</strong><small>{t("All locations")}</small></span></div><small className="ml-access-label">{t("This member can access:")}</small>{locations.map(name => <span className="ml-terminal-location" key={name}><i />{t(name)}</span>)}</div><div className="ml-terminal-options">{[['qr', 'Scan QR Code'], ['key', 'Use PIN'], ['grid', 'Front Desk']].map(([icon, title]) => <span key={title}><Icon name={icon} />{t(title)}</span>)}<strong>{t("ONE MEMBER.")}<br />{t("MORE PLACES.")}</strong></div></div></div>
        <Logo />
    </div>;
}

export function LocationWebsites() {
    return <div className="ml-websites" role="img" aria-label={t("Illustrative websites for Downtown, Riverside and West End, each with its own photos and branding.")}><div className="ml-browser-bar"><span><i /><i /><i /></span><strong>{t("ironparadise.example ")}<Icon name="down" /></strong></div><div className="ml-website-grid">{locations.map((name, index) => <div className="ml-website-card" key={name}><Photo index={index} /><div><strong>{t(name)}</strong><span>{t(['TRAIN BIGGER', 'A HEALTHIER YOU', 'MORE THAN A GYM'][index])}</span><MiniAction secondary>{t("View site")}</MiniAction></div></div>)}</div></div>;
}

export function ConnectedLocations({ note }) {
    return <div className="ml-connected-locations" aria-hidden="true"><svg viewBox="0 0 420 160" fill="none"><path d="M42 65C123-32 171 7 227 70s103 94 164 14" /></svg>{locations.map((name, index) => <Photo index={index} key={name} />)}<span>{t(note)}</span></div>;
}
