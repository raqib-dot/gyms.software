import { t } from '../marketing-i18n/translate';
import React, { useState } from 'react';
import { Icon, Check } from './AccessIcons';

const entries = [
    ['10:24', 'Sophie Taylor', 'QR code', 'Main Entrance', true],
    ['10:17', 'James Carter', 'Fingerprint', 'Gym Floor', true],
    ['10:03', 'Emma Wilson', 'PIN', 'Main Entrance', true],
    ['09:58', 'Mike Reynolds', 'RFID', 'Studio', true],
    ['09:42', 'Sarah Mitchell', 'QR code', 'Main Entrance', false],
    ['09:36', 'Tom Parker', 'PIN', 'Gym Floor', true],
    ['09:12', 'Lisa Brown', 'RFID', 'Main Entrance', true],
    ['08:55', 'Alex Morgan', 'QR code', 'Studio', true],
];

function Avatar({ name, memberImage, large = false }) {
    return name === 'Sophie Taylor'
        ? <img className={`ac-avatar${large ? ' ac-avatar-large' : ''}`} src={memberImage} alt={t(large ? 'Illustrative member Sophie Taylor' : '')} width={large ? 104 : 24} height={large ? 104 : 24} />
        : <span className="ac-avatar ac-avatar-initials" data-tone={name.charCodeAt(0) % 4} aria-hidden="true">{t(name.split(' ').map(word => word[0]).join(''))}</span>;
}

function Sidebar() {
    return <div className="ac-preview-sidebar" aria-hidden="true">{['home', 'users', 'search', 'shield', 'camera', 'heart', 'turnstile'].map((icon, i) => <span key={icon} className={i === 0 ? 'is-active' : ''}><Icon name={icon} /></span>)}</div>;
}

function EntriesChart({ period }) {
    const points = period === '7' ? '8,104 30,97 51,86 74,84 97,78 118,65 140,73 162,66 184,59 207,48 229,54 251,47 274,39 296,31' : '8,108 30,100 51,96 74,86 97,88 118,76 140,65 162,72 184,55 207,49 229,36 251,40 274,25 296,16';
    return <svg className="ac-entry-chart" viewBox="0 0 308 152" role="img" aria-label={t(t("Illustrative entries increasing over :period days", { period: t(period) }))}>
        <defs><linearGradient id="ac-chart-fill" x1="0" x2="0" y1="0" y2="1"><stop stopColor="#1483ff" stopOpacity=".3" /><stop offset="1" stopColor="#1483ff" stopOpacity=".015" /></linearGradient></defs>
        {[8, 56, 104, 152, 200, 248, 296].map(x => <path key={x} d={`M${x} 15v117`} stroke="currentColor" opacity=".05" />)}
        <polygon points={`8,132 ${points} 296,132`} fill="url(#ac-chart-fill)" />
        <polyline points={points} stroke="#0673ff" strokeWidth="2.6" fill="none" strokeLinejoin="round" />
        {t(points.split(' ').map(point => { const [cx, cy] = point.split(','); return <circle key={point} cx={cx} cy={cy} r="2.2" fill="#0673ff" />; }))}
        {(period === '7' ? ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] : ['1', '5', '10', '15', '20', '25', '30']).map((label, i) => <text key={label} x={8 + i * 47} y="149" fontSize="10" fill="currentColor">{t(label)}</text>)}
    </svg>;
}

export function HeroPreview({ memberImage }) {
    const [period, setPeriod] = useState('7');
    const stats = period === '7'
        ? [['Total entries', '4,231', '+12%'], ['Unique members', '1,892', '+8%'], ['Denied attempts', '32', '−28%'], ['Active now', '247', '+14%']]
        : [['Total entries', '18,406', '+16%'], ['Unique members', '2,164', '+11%'], ['Denied attempts', '108', '−21%'], ['Active now', '247', '+14%']];
    return <div className="ac-hero-preview" aria-label={t("Illustrative access control dashboard and member entry screen")}>
        <div className="ac-dashboard ac-preview-surface"><Sidebar /><div className="ac-dashboard-content">
            <div className="ac-preview-heading"><strong>{t("Access control")}</strong><select aria-label={t("Example dashboard date range")} value={period} onChange={event => setPeriod(event.target.value)}><option value="7">{t("Last 7 days")}</option><option value="30">{t("Last 30 days")}</option></select></div>
            <div className="ac-stats" aria-live="polite">{stats.map(([label, value, change]) => <div key={label}><span>{t(label)}</span><strong>{t(value)}</strong><small className="ac-positive">{t(change.startsWith('−') ? '↓' : '↑')} {t(change)}</small></div>)}</div>
            <div className="ac-dashboard-charts"><div className="ac-chart-card"><strong>{t("Entries over time")}</strong><EntriesChart period={period} /></div><div className="ac-entry-methods"><strong>{t("Entry methods")}</strong>{[['keypad', 'PIN', '42%'], ['qr', 'QR code', '26%'], ['finger', 'Fingerprint', '18%'], ['rfid', 'RFID', '12%'], ['shield', 'Other', '2%']].map(([icon, label, value]) => <div key={label}><Icon name={icon} /><span>{t(label)}</span><b>{t(value)}</b></div>)}</div></div>
        </div></div>
        <div className="ac-phone"><div className="ac-phone-camera" /><div className="ac-phone-status"><span>9:41</span><span aria-hidden="true">▮▮▮ ▰</span></div><Avatar name="Sophie Taylor" memberImage={memberImage} large /><span className="ac-phone-success"><Icon name="check" /></span><strong>{t("Entry successful!")}</strong><span className="ac-phone-welcome">{t("Welcome back")}<br /><b>{t("Sophie Taylor")}</b></span><small>{t("10:24 · Main Entrance")}</small><div className="ac-phone-home" /></div>
        <span className="ac-example-label">{t("Illustrative dashboard · sample data")}</span>
    </div>;
}

function MemberTable({ memberImage, live = false, deniedOnly = false }) {
    const rows = deniedOnly ? entries.filter(row => !row[4]) : live ? entries.filter(row => row[4]).slice(0, 5) : entries;
    return <div className="ac-table-scroll" role="region" aria-label={t(live ? 'Example members currently in the club' : 'Example recent entries')} tabIndex="0"><table className="ac-table"><thead><tr>{(live ? ['Name', 'Check in', 'Method', 'Location'] : ['Time', 'Member', 'Method', 'Access point', 'Status']).map(label => <th scope="col" key={label}>{t(label)}</th>)}</tr></thead><tbody>{rows.map(([time, name, method, location, granted]) => <tr key={name}>
        {t(live ? null : <td>{t(time)}</td>)}<td><span className="ac-table-member"><Avatar name={name} memberImage={memberImage} /><span>{t(name)}</span></span></td>{t(live ? <td>{t(time)}</td> : null)}<td>{t(method)}</td><td>{t(location)}</td>{t(live ? null : <td><span className={`ac-entry-status ${granted ? '' : 'is-denied'}`}><i />{t(granted ? 'Granted' : 'Denied')}</span></td>)}
    </tr>)}</tbody></table></div>;
}

export function RecentEntries({ memberImage }) {
    const [deniedOnly, setDeniedOnly] = useState(false);
    return <div className="ac-recent-preview ac-preview-surface"><Sidebar /><div className="ac-recent-content"><div className="ac-preview-heading"><strong>{t("Recent entries")}</strong><button type="button" aria-pressed={deniedOnly} onClick={() => setDeniedOnly(value => !value)}>{t(deniedOnly ? 'View all' : 'Denied entries')}<Icon name="arrow" /></button></div><div className="ac-recent-body"><MemberTable memberImage={memberImage} deniedOnly={deniedOnly} /><aside className="ac-count"><strong>{t("Currently in club")}</strong><b>247</b><span>{t("members")}</span><small className="ac-positive">↑ +12%</small><div className="ac-mini-bars" aria-hidden="true">{[18, 26, 35, 43, 55, 48, 61, 76, 92].map((height, i) => <i key={i} style={{ height: `${height}%` }} />)}</div></aside></div><span className="ac-preview-note" aria-live="polite">{t(deniedOnly ? '1 denied entry in this example' : 'Sample activity · 8 recent entries')}</span></div></div>;
}

export function RulesPreview() {
    const [rules, setRules] = useState([true, true, true, true]);
    const labels = ['Active membership required', 'Check visit limits', 'Restrict by time & day', 'Check capacity limits'];
    return <div className="ac-rules-preview ac-preview-surface"><strong>{t("Access rules")}</strong>{labels.map((label, index) => <label className="ac-rule" key={label}><span>{t(label)}</span><input type="checkbox" role="switch" checked={rules[index]} onChange={() => setRules(previous => previous.map((value, i) => i === index ? !value : value))} /><span className="ac-switch" aria-hidden="true" /></label>)}<small aria-live="polite">{t("Example · ")}{t(rules.filter(Boolean).length)}{t(" of 4 rules enabled")}</small></div>;
}

export function PhotoPreview({ images }) {
    return <figure className="ac-photo-preview"><img className="ac-entry-photo" src={images.entry} alt={t("Member checking in at a gym entrance using her phone and a tablet")} width="1536" height="1024" loading="lazy" /><div className="ac-photo-compare"><div><img src={images.member} alt={t("Illustrative registered member portrait")} width="90" height="90" loading="lazy" /><strong>{t("Registered photo")}</strong></div><div className="ac-photo-check"><Check solid /><span>{t("Compare")}</span></div><div><img src={images.member} alt={t("Illustrative entry photo for comparison")} width="90" height="90" loading="lazy" /><strong>{t("Entry photo")}</strong></div></div><figcaption>{t("Photo review example")}</figcaption></figure>;
}

export function LivePreview({ memberImage }) {
    return <div className="ac-live-preview"><div className="ac-live-table ac-preview-surface"><div className="ac-preview-heading"><strong>{t("Currently in club (247)")}</strong><span className="ac-live-badge"><i />{t("Live view")}</span></div><MemberTable memberImage={memberImage} live /><span className="ac-preview-note">{t("Sample members and activity")}</span></div><aside className="ac-live-aside ac-preview-surface"><div className="ac-occupancy"><strong>{t("Occupancy")}</strong><div><b>247 / 500</b><span>49%</span></div><meter value="247" min="0" max="500" aria-label={t("Example occupancy: 247 of 500")} /></div><div className="ac-latest"><strong>{t("Most recent activity")}</strong><div><Avatar name="Sophie Taylor" memberImage={memberImage} /><span><b>{t("Sophie Taylor")}</b><small>{t("Entry at 10:24")}</small></span><i /></div></div><div className="ac-access-points"><strong>{t("Active access points")}</strong>{['Main Entrance', 'Gym Floor', 'Studio'].map(location => <div key={location}><Icon name="turnstile" /><span>{t(location)}</span><small><i />{t("Online")}</small></div>)}</div></aside></div>;
}
