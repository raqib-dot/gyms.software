/* global React */

function KioskIcon({ name, size = 64, strokeWidth = 1.5 }) {
  const p = {
    fingerprint: <><path d="M2 12a10 10 0 0 1 18-6"/><path d="M2 16h.01"/><path d="M21.8 16c.2-2 .131-5.354 0-6"/><path d="M5 19.5C5.5 18 6 15 6 12a6 6 0 0 1 .34-2"/><path d="M8.65 22c.21-.66.45-1.32.57-2"/><path d="M14 13.12c0 2.38 0 6.38-1 8.88"/><path d="M17.29 21.02c.12-.6.43-2.3.5-3.02"/><path d="M9.07 6A6 6 0 0 1 18 11"/></>,
    "qr-code": <><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3z"/><path d="M20 14h1"/><path d="M14 20h1"/><path d="M20 20h1"/><path d="M17 17v4"/></>,
    keypad: <><rect x="2" y="2" width="20" height="20" rx="2"/><circle cx="7" cy="7"   r="1"/><circle cx="12" cy="7"  r="1"/><circle cx="17" cy="7"  r="1"/><circle cx="7" cy="12"  r="1"/><circle cx="12" cy="12" r="1"/><circle cx="17" cy="12" r="1"/><circle cx="7" cy="17"  r="1"/><circle cx="12" cy="17" r="1"/><circle cx="17" cy="17" r="1"/></>,
    "user-plus": <><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></>,
    check: <polyline points="20 6 9 17 4 12"/>,
    "arrow-left": <><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></>,
    globe: <><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></>,
    backspace: <><path d="M22 3H7L2 12l5 9h15a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z"/><line x1="18" y1="9" x2="12" y2="15"/><line x1="12" y1="9" x2="18" y2="15"/></>,
  };
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none"
      stroke="currentColor" strokeWidth={strokeWidth}
      strokeLinecap="round" strokeLinejoin="round">{p[name] || null}</svg>
  );
}

function KioskHeader() {
  const [now, setNow] = React.useState(new Date());
  React.useEffect(() => {
    const t = setInterval(() => setNow(new Date()), 1000 * 30);
    return () => clearInterval(t);
  }, []);
  const time = now.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" });
  const dateStr = now.toLocaleDateString([], { weekday: "long", day: "numeric", month: "long" });
  return (
    <header className="kiosk-header">
      <div className="kiosk-header-brand">
        <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software" />
        <div className="kiosk-header-brand-meta">
          <div className="kiosk-header-brand-name">Iron Paradise · Bethnal Green</div>
          <div className="kiosk-header-brand-sub">{dateStr}</div>
        </div>
      </div>
      <div className="kiosk-header-actions">
        <div className="kiosk-time">{time}</div>
        <button className="kiosk-lang"><KioskIcon name="globe" size={14} strokeWidth={2} /> EN</button>
      </div>
    </header>
  );
}

window.KioskIcon = KioskIcon;
window.KioskHeader = KioskHeader;
