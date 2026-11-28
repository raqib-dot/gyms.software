/* global React, DashIcon, Sparkline */
const { useState: useStateMon, useEffect: useEffectMon } = React;

// ────────────────────────────────────────────────────────────────
// Live banner — "Live · synced 4s ago" with a green pulse
// ────────────────────────────────────────────────────────────────
function MonLiveBanner() {
  const [tick, setTick] = useStateMon(0);
  useEffectMon(() => {
    const t = setInterval(() => setTick(x => x + 1), 1000);
    return () => clearInterval(t);
  }, []);
  return (
    <div className="mon-banner">
      <div className="mon-pulse" aria-hidden="true"></div>
      <div>
        <div className="mon-banner-title">Live monitoring — Iron Paradise, Bethnal Green</div>
        <div className="mon-banner-sub">Auto-refreshing every second · 18 staff sessions active</div>
      </div>
      <div className="mon-banner-time">
        <span>Synced {tick}s ago</span>
        <button className="app-btn app-btn-secondary" style={{ padding: "6px 12px", fontSize: 12 }}
                onClick={() => setTick(0)}>
          <DashIcon name="activity" size={12}/> Resync
        </button>
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// In-gym now — bright blue card with current member count
// ────────────────────────────────────────────────────────────────
function MonInGym() {
  const visible = ["OB","MR","TA","PS","SR","YD","JK","LP"];
  return (
    <div className="mon-incount">
      <div className="mon-incount-label">In the gym now</div>
      <div className="mon-incount-value">147</div>
      <div className="mon-incount-delta">
        +12 in the last 15 min · capacity 320
      </div>
      <div className="mon-incount-avatars">
        {visible.map((s, i) => <div key={i}>{s}</div>)}
        <div className="mon-incount-avatars-more">+139</div>
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Kiosk status — devices online/offline
// ────────────────────────────────────────────────────────────────
function MonKiosks() {
  const devices = [
    { id: "FD-01", loc: "Front desk",    state: "ok",   meta: "Online · last sync 3s ago" },
    { id: "FD-02", loc: "Front desk #2", state: "ok",   meta: "Online · last sync 7s ago" },
    { id: "GR-01", loc: "Group room",    state: "warn", meta: "Reader idle 8 min · awake" },
    { id: "POS-1", loc: "Reception POS", state: "ok",   meta: "Online · printer ready" },
    { id: "KI-04", loc: "Studio side",   state: "off",  meta: "Offline since 06:42" },
  ];
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Devices</div>
          <div className="app-card-sub">Kiosks & terminals on site</div>
        </div>
        <span style={{ display: "inline-flex", alignItems: "center", gap: 6, fontSize: 12, fontWeight: 800, color: "#059669" }}>
          <span style={{ width:6, height:6, borderRadius:999, background:"#22c55e" }}/>
          4 / 5 online
        </span>
      </div>
      <div className="mon-status-list">
        {devices.map(d => (
          <div key={d.id} className="mon-status-row">
            <div className={"mon-status-dot " + (
              d.state === "ok" ? "" : d.state === "warn" ? "is-warn" : d.state === "risk" ? "is-risk" : "is-off"
            )} />
            <div>
              <div className="mon-status-name">
                {d.loc}
                <span style={{ fontFamily: "var(--gs-font-mono)", fontSize: 11, color: "#9ca3af", fontWeight: 600 }}>
                  {d.id}
                </span>
              </div>
              <div className="mon-status-sub">{d.meta}</div>
            </div>
            <button className="mon-alert-action">
              <DashIcon name="more-horizontal" size={12}/>
            </button>
          </div>
        ))}
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Integration health — GoCardless / Stripe / Mail
// ────────────────────────────────────────────────────────────────
function MonIntegrations() {
  const ints = [
    { name: "GoCardless",    state: "ok",   meta: "92% collection · last webhook 14s",   metric: "£12.4k today" },
    { name: "Stripe Connect", state: "ok",   meta: "Connected · 0 disputes open",         metric: "£2.1k today" },
    { name: "Mail provider",  state: "warn", meta: "Deliverability 94% · slight delay",   metric: "812 sent" },
    { name: "SMS provider",   state: "ok",   meta: "All routes healthy",                  metric: "47 sent" },
    { name: "Cluster sync",   state: "ok",   meta: "Admin node · queue depth 0",          metric: "0 pending" },
  ];
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Integrations</div>
          <div className="app-card-sub">Third-party health checks</div>
        </div>
        <button className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
          Diagnostics <DashIcon name="chevron-down" size={14}/>
        </button>
      </div>
      <div className="mon-status-list">
        {ints.map(i => (
          <div key={i.name} className="mon-status-row">
            <div className={"mon-status-dot " + (
              i.state === "ok" ? "" : i.state === "warn" ? "is-warn" : "is-risk"
            )} />
            <div>
              <div className="mon-status-name">{i.name}</div>
              <div className="mon-status-sub">{i.meta}</div>
            </div>
            <div className="mon-status-meta">{i.metric}</div>
          </div>
        ))}
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Now playing — class in progress
// ────────────────────────────────────────────────────────────────
function MonNowPlaying() {
  const now = [
    { time: "Now · ends 11:00", name: "Reformer Pilates", trainer: "Priya", booked: 9, cap: 14, room: "Studio B" },
    { time: "Started 10:15",    name: "Open gym floor",   trainer: "—",     booked: 84, cap: 120, room: "Main floor" },
  ];
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">In session</div>
          <div className="app-card-sub">Running classes & open floors</div>
        </div>
        <a href="#schedule" className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
          Full schedule <DashIcon name="chevron-down" size={14}/>
        </a>
      </div>
      <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
        {now.map((c, i) => (
          <div key={i} className="mon-now">
            <div>
              <div className="mon-now-time">{c.time}</div>
              <div className="mon-now-title">{c.name}</div>
              <div className="mon-now-sub">
                {c.trainer !== "—" ? "with " + c.trainer + " · " : ""}{c.room}
              </div>
            </div>
            <div className="mon-now-attend">
              <div className="mon-now-attend-value">{c.booked}</div>
              <div className="mon-now-attend-label">of {c.cap}</div>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Live check-in stream
// ────────────────────────────────────────────────────────────────
function MonCheckInStream() {
  const rows = [
    { who: "OB", name: "Olivia Bennett",  method: "fingerprint", door: "Front", time: "07:14:22", in: true  },
    { who: "MR", name: "Marcus Liu",      method: "qr",          door: "Front", time: "07:14:08", in: true  },
    { who: "PS", name: "Priya Shah",      method: "pin",         door: "Front", time: "07:13:51", in: true  },
    { who: "TA", name: "Tomás Álvarez",   method: "fingerprint", door: "Front", time: "07:13:33", in: true  },
    { who: "HW", name: "Hannah Webb",     method: "qr",          door: "Side",  time: "07:13:01", in: true  },
    { who: "YD", name: "Yusuf Demir",     method: "out",         door: "Front", time: "07:12:47", in: false },
    { who: "SR", name: "Sofia Romano",    method: "fingerprint", door: "Front", time: "07:12:18", in: true  },
    { who: "JK", name: "Jamal King",      method: "pin",         door: "Front", time: "07:11:52", in: true  },
  ];
  const methodIcon = {
    fingerprint: "fingerprint", qr: "qr-code", pin: "credit-card", out: "arrow-up-right"
  };
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Check-in stream</div>
          <div className="app-card-sub">Every member event, newest first</div>
        </div>
        <div style={{ display:"flex", gap: 6 }}>
          <button className="app-chart-tab is-active">All</button>
          <button className="app-chart-tab">Sign-in</button>
          <button className="app-chart-tab">Sign-out</button>
        </div>
      </div>
      <div className="app-feed">
        {rows.map((r, i) => (
          <div key={i} className="app-feed-item">
            <div className="app-feed-icon">{r.who}</div>
            <div className="app-feed-text" style={{ display:"flex", alignItems:"center", gap:8 }}>
              <strong>{r.name}</strong>
              <span style={{ color: r.in ? "#059669" : "#dc2626", fontWeight: 700 }}>
                {r.in ? "signed in" : "signed out"}
              </span>
              <span className={"mon-method" + (r.method === "qr" ? " is-qr" : r.method === "pin" ? " is-pin" : r.method === "out" ? " is-out" : "")}>
                <DashIcon name={methodIcon[r.method] || "fingerprint"} size={11}/>
                {r.method === "out" ? "exit" : r.method}
              </span>
              <span style={{ color:"#9ca3af", fontSize: 12 }}>· {r.door}</span>
            </div>
            <div className="app-feed-time" style={{ fontFamily: "var(--gs-font-mono)" }}>{r.time}</div>
          </div>
        ))}
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Alerts panel
// ────────────────────────────────────────────────────────────────
function MonAlerts() {
  const alerts = [
    { kind: "risk", icon: "alert-circle",   title: "Kiosk KI-04 offline",        meta: "Studio side · last seen 06:42 (47 min ago). Members can't sign in there.", cta: "Diagnose" },
    { kind: "warn", icon: "credit-card",    title: "7 failed direct debits queued for retry", meta: "GoCardless will auto-retry on Mon. Total: £312.",                cta: "View" },
    { kind: "warn", icon: "users",          title: "Spin 09:30 is at capacity",  meta: "4 members on the waitlist — first auto-promote in 3 min.",                cta: "Open class" },
    { kind: "info", icon: "message-circle", title: "2 new support tickets",      meta: "Both flagged this morning. Avg response time today: 1h 12m.",             cta: "Reply" },
  ];
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Alerts</div>
          <div className="app-card-sub">Things that need a human</div>
        </div>
        <span className="app-pill app-pill-risk">{alerts.filter(a => a.kind === "risk").length} critical</span>
      </div>
      <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
        {alerts.map((a, i) => (
          <div key={i} className={"mon-alert " + (a.kind === "risk" ? "is-risk" : a.kind === "info" ? "is-info" : "")}>
            <div className="mon-alert-icon"><DashIcon name={a.icon} size={16}/></div>
            <div>
              <div className="mon-alert-title">{a.title}</div>
              <div className="mon-alert-meta">{a.meta}</div>
            </div>
            <button className="mon-alert-action">{a.cta}</button>
          </div>
        ))}
      </div>
    </div>
  );
}

// ────────────────────────────────────────────────────────────────
// Hourly check-ins chart — last 12 hours
// ────────────────────────────────────────────────────────────────
function MonHourlyChart() {
  const data  = [4, 18, 42, 64, 38, 22, 28, 36, 58, 86, 92, 74];
  const hours = ["06","07","08","09","10","11","12","13","14","15","16","17"];
  const w = 720, h = 180, pad = 28;
  const max = Math.max(...data) * 1.15;
  const bw = (w - pad * 2) / data.length - 6;
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Check-ins by hour</div>
          <div className="app-card-sub">Today · last 12 hours rolling</div>
        </div>
        <div style={{ display: "flex", gap: 16, fontSize: 12, fontWeight: 700, color: "#374151" }}>
          <div>Peak <strong style={{ color: "#111827" }}>{Math.max(...data)}</strong></div>
          <div>Total <strong style={{ color: "#111827" }}>{data.reduce((a,b)=>a+b,0)}</strong></div>
          <div>Avg <strong style={{ color: "#111827" }}>{Math.round(data.reduce((a,b)=>a+b,0) / data.length)}/hr</strong></div>
        </div>
      </div>
      <svg viewBox={`0 0 ${w} ${h}`} width="100%" preserveAspectRatio="none" style={{ height: 180 }}>
        {[0.25, 0.5, 0.75].map((g, i) => (
          <line key={i} x1={pad} x2={w - pad}
                y1={pad + (h - pad * 2) * g} y2={pad + (h - pad * 2) * g}
                stroke="#f1f5f9" strokeWidth="1"/>
        ))}
        {data.map((v, i) => {
          const x = pad + i * ((w - pad * 2) / data.length) + 3;
          const barH = (v / max) * (h - pad * 2);
          const y = h - pad - barH;
          const isPeak = v === Math.max(...data);
          return (
            <g key={i}>
              <rect x={x} y={y} width={bw} height={barH} rx="3"
                    fill={isPeak ? "#006bff" : "#cfe1ff"} />
              <text x={x + bw/2} y={h - 8} textAnchor="middle"
                    style={{ fontSize: 10, fontWeight: 700, fill: "#9ca3af", fontFamily: "var(--gs-font-mono)" }}>
                {hours[i]}
              </text>
            </g>
          );
        })}
      </svg>
    </div>
  );
}

window.MonLiveBanner    = MonLiveBanner;
window.MonInGym         = MonInGym;
window.MonKiosks        = MonKiosks;
window.MonIntegrations  = MonIntegrations;
window.MonNowPlaying    = MonNowPlaying;
window.MonCheckInStream = MonCheckInStream;
window.MonAlerts        = MonAlerts;
window.MonHourlyChart   = MonHourlyChart;
