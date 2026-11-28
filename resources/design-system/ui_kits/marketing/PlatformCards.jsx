/* global React, Icon */

function MembersPanel() {
  return (
    <div className="mk-module-panel">
      <p className="mk-module-panel-eyebrow">Active members</p>
      <p className="mk-module-value">2,481</p>
      <p className="mk-module-success">+128 this week</p>
      <div style={{ height: 60, marginTop: 16, position: "relative" }}>
        <svg viewBox="0 0 200 60" width="100%" height="60" preserveAspectRatio="none">
          <defs>
            <linearGradient id="ml1" x1="0" x2="0" y1="0" y2="1">
              <stop offset="0%" stopColor="#006bff" stopOpacity="0.45" />
              <stop offset="100%" stopColor="#006bff" stopOpacity="0" />
            </linearGradient>
          </defs>
          <path d="M0,52 L20,46 L40,48 L60,38 L80,32 L100,34 L120,22 L140,24 L160,14 L180,16 L200,6 L200,60 L0,60 Z" fill="url(#ml1)" />
          <path d="M0,52 L20,46 L40,48 L60,38 L80,32 L100,34 L120,22 L140,24 L160,14 L180,16 L200,6"
            fill="none" stroke="#60a5fa" strokeWidth="2" />
        </svg>
      </div>
    </div>
  );
}

function ClassesPanel() {
  const rows = [
    ["07:00", "HIIT", "18 / 20", "Sara"],
    ["09:30", "Spin", "22 / 22", "Marco"],
    ["12:00", "Yoga", "9 / 14", "Priya"],
    ["18:00", "Strength", "16 / 18", "Jordan"],
  ];
  return (
    <div className="mk-module-panel" style={{ padding: 0, overflow: "hidden" }}>
      <div className="mk-module-list" style={{ padding: "4px 18px" }}>
        {rows.map(([t, name, count, who], i) => (
          <div key={i} className="mk-module-row">
            <span className="mk-class-time">{t}</span>
            <div>
              <div style={{ color: "var(--gs-text)", fontSize: 15, fontWeight: 700 }}>{name}</div>
              <div style={{ color: "var(--gs-muted)", fontSize: 12 }}>with {who}</div>
            </div>
            <div className="mk-class-count">
              {count}
              <span>booked</span>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}

function BillingPanel() {
  return (
    <div className="mk-module-panel">
      <div style={{ display: "grid", gridTemplateColumns: "1fr 132px", gap: 18, alignItems: "center" }}>
        <div>
          <p className="mk-module-panel-eyebrow">Collected this month</p>
          <p className="mk-module-value">£48,920</p>
          <p className="mk-module-success">+12.4% vs last</p>
        </div>
        <div style={{
          display: "grid", placeItems: "center",
          width: 124, height: 124, borderRadius: "50%",
          background: "conic-gradient(#2f6cff 0 92%, rgba(47,108,255,.18) 92% 100%)"
        }}>
          <div style={{
            width: 92, height: 92, borderRadius: "50%",
            background: "color-mix(in srgb, var(--gs-surface-strong) 92%, #0f172a 8%)",
            display: "grid", placeItems: "center", textAlign: "center"
          }}>
            <div>
              <div style={{ fontSize: 20, fontWeight: 900, color: "var(--gs-text)" }}>92%</div>
              <div style={{ fontSize: 10, fontWeight: 700, color: "var(--gs-muted)", marginTop: 2 }}>collected</div>
            </div>
          </div>
        </div>
      </div>
      <div style={{
        display: "grid", gridTemplateColumns: "repeat(3,1fr)",
        gap: 18, padding: "18px 4px 0", borderTop: "1px solid var(--gs-border)", marginTop: 18
      }}>
        {[["Paid","482"],["Pending","31"],["Failed","7"]].map(([l,v],i) => (
          <div key={i}>
            <div style={{ color: "var(--gs-muted)", fontSize: 12, fontWeight: 700 }}>{l}</div>
            <div style={{ marginTop: 6, color: "var(--gs-text)", fontSize: 18, fontWeight: 800 }}>{v}</div>
          </div>
        ))}
      </div>
    </div>
  );
}

function PlatformCards() {
  const cards = [
    { icon: "users",       title: "Member CRM",     blurb: "Profiles, plans, risk scores, and check-in history — one screen per member.", panel: <MembersPanel /> },
    { icon: "calendar",    title: "Class booking",  blurb: "Schedule, waitlists, reminders, no-show fees, and trainer payroll, in one calendar.", panel: <ClassesPanel /> },
    { icon: "credit-card", title: "Direct-debit billing", blurb: "GoCardless + Stripe with automatic retries and dunning. You stop chasing payments.", panel: <BillingPanel /> },
  ];

  return (
    <section className="mk-section" id="features">
      <div className="mk-container">
        <div className="mk-section-head">
          <span className="mk-eyebrow">One platform</span>
          <h2 className="mk-h2"><span className="mk-gradient">Every system</span> the gym runs on.</h2>
          <p>Stop bolting on tools. Members, classes, payments, and reporting talk to each other because they are one product.</p>
        </div>
        <div className="mk-platform-grid">
          {cards.map((c, i) => (
            <article key={i} className="mk-platform-card">
              <div className="mk-module-head">
                <div className="mk-icon-tile"><Icon name={c.icon} size={26} /></div>
                <div className="mk-module-copy">
                  <h3>{c.title}</h3>
                  <p>{c.blurb}</p>
                </div>
                <div className="mk-module-arrow">→</div>
              </div>
              {c.panel}
              <div className="mk-module-footer">
                <span>↑ Live data</span>
                <div className="mk-divider" />
                <span style={{ color: "var(--gs-good-2)" }}>● Syncing now</span>
              </div>
            </article>
          ))}
        </div>
      </div>
    </section>
  );
}

window.PlatformCards = PlatformCards;
