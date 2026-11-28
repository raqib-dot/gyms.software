/* global React, DashIcon */

function ActivityFeed() {
  const items = [
    { who: "OB", name: "Olivia Bennett", action: "checked in",          meta: "Premium · 07:14",        time: "just now" },
    { who: "MR", name: "Marcus Liu",     action: "renewed Standard",    meta: "£59 collected",          time: "2 min" },
    { who: "—",  name: "GoCardless",     action: "recovered 3 payments",meta: "£117 returned",          time: "11 min", sys: true },
    { who: "PS", name: "Priya Shah",     action: "booked 18:00 HIIT",   meta: "Spin · trainer Sara",    time: "14 min" },
    { who: "—",  name: "Reach",          action: "sent welcome email",  meta: "12 new sign-ups",        time: "32 min", sys: true },
    { who: "TA", name: "Tomás Álvarez",  action: "checked in",          meta: "Founding · fingerprint", time: "47 min" },
    { who: "HW", name: "Hannah Webb",    action: "cancelled membership",meta: "marked as churn",        time: "1h ago" },
  ];
  return (
    <div className="app-card" style={{ minHeight: 320 }}>
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Live activity</div>
          <div className="app-card-sub">Across all surfaces, real-time</div>
        </div>
        <span style={{ display:"inline-flex", alignItems:"center", gap:6, color: "#059669", fontSize: 12, fontWeight: 800 }}>
          <span style={{ width:7, height:7, borderRadius:999, background:"#22c55e", boxShadow:"0 0 10px #22c55e" }}/>
          Live
        </span>
      </div>
      <div className="app-feed">
        {items.map((it, i) => (
          <div key={i} className="app-feed-item">
            <div className={"app-feed-icon" + (it.sys ? " app-feed-icon-system" : "")}>
              {it.sys ? <DashIcon name="zap" size={14}/> : it.who}
            </div>
            <div className="app-feed-text">
              <strong>{it.name}</strong> {it.action}
              <span> · {it.meta}</span>
            </div>
            <div className="app-feed-time">{it.time}</div>
          </div>
        ))}
      </div>
    </div>
  );
}

window.ActivityFeed = ActivityFeed;
