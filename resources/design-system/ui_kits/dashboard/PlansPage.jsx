/* global React, DashIcon */

function PlansPage() {
  const [tab, setTab] = React.useState("active");
  const plans = [
    { id: 1, name: "Premium", desc: "Unlimited access plus guest passes — for committed members.",
      price: 89, cadence: "/ month", members: 412, mrr: 36668, retention: 94, status: "active", featured: true,
      features: [
        "Unlimited classes & gym access",
        "2 guest passes per month",
        "Priority booking 24h ahead",
        "15% off personal-training top-ups",
        "Quarterly InBody body composition scan",
      ]},
    { id: 2, name: "Standard", desc: "Full unlimited access — for regular weekly members.",
      price: 59, cadence: "/ month", members: 1248, mrr: 73632, retention: 92, status: "active",
      features: [
        "Unlimited classes & gym access",
        "Standard booking 12h ahead",
        "Free 60-min onboarding assessment",
        "Member app & community channel",
        "Pause once per year up to 30 days",
      ]},
    { id: 3, name: "Founding", desc: "Legacy price locked in — for original early members.",
      price: 39, cadence: "/ month", members: 84, mrr: 3276, retention: 98, status: "active",
      features: [
        "Unlimited classes & gym access",
        "Standard booking 12h ahead",
        "Locked-in price for life",
        "Founding-member only events",
        "Free guest pass on your birthday",
      ]},
    { id: 4, name: "Day Pass", desc: "Single-day access — for walk-ins and visitors.",
      price: 12, cadence: "/ visit", members: 41, mrr: 720, retention: 0, status: "active",
      features: [
        "One-day gym floor access",
        "No class bookings included",
        "Convertible to monthly at desk",
        "Valid until close on the day",
        "5 passes for £50 bundle available",
      ]},
    { id: 5, name: "Off-peak", desc: "Daytime weekday access — for flexible schedules.",
      price: 39, cadence: "/ month", members: 137, mrr: 5343, retention: 88, status: "active",
      features: [
        "Gym access Mon–Fri 09:00–17:00",
        "Off-peak class bookings only",
        "Upgrade to Standard any time",
        "Member app & community channel",
        "Pause once per year up to 30 days",
      ]},
    { id: 6, name: "Annual Premium", desc: "Premium paid yearly — for save-the-hassle members.",
      price: 890, cadence: "/ year", members: 56, mrr: 0, retention: 96, status: "active",
      features: [
        "Everything in Premium plan",
        "Two months free vs monthly",
        "Single annual payment",
        "Lock today's price for 12 months",
        "Auto-renew with 60-day notice",
      ]},
    { id: 7, name: "Student", desc: "Discounted off-peak — for verified students only.",
      price: 29, cadence: "/ month", members: 0, mrr: 0, retention: 0, status: "trial",
      features: [
        "Off-peak gym & class access",
        "Requires .edu or NUS verification",
        "Pilot programme capped at 50",
        "Same booking windows as Off-peak",
        "Renews monthly, cancel any time",
      ]},
    { id: 8, name: "Corporate", desc: "Bulk rate — for partner companies and HR teams.",
      price: 49, cadence: "/ member / mo", members: 0, mrr: 0, retention: 0, status: "archived",
      features: [
        "Minimum ten members per company",
        "Invoice billing, not direct-debit",
        "Single HR point of contact",
        "Quarterly engagement reports",
        "Optional on-site lunch sessions",
      ]},
  ];
  const tabs = [
    { id: "active",   l: "Active",    c: plans.filter(p => p.status === "active").length },
    { id: "trial",    l: "In trial",  c: plans.filter(p => p.status === "trial").length },
    { id: "archived", l: "Archived",  c: plans.filter(p => p.status === "archived").length },
  ];
  const filtered = plans.filter(p => p.status === tab);
  const total = plans.filter(p => p.status === "active");
  const totalMRR = total.reduce((a, b) => a + b.mrr, 0);
  const totalMembers = total.reduce((a, b) => a + b.members, 0);

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Active plans</span>
            <div className="app-metric-icon"><DashIcon name="receipt" size={16}/></div>
          </div>
          <div className="app-metric-value">{total.length}</div>
          <span className="app-metric-delta">Across all members</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Members on a plan</span>
            <div className="app-metric-icon"><DashIcon name="users" size={16}/></div>
          </div>
          <div className="app-metric-value">{totalMembers.toLocaleString()}</div>
          <span className="app-metric-delta app-delta-up">↗ +128 this month</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Recurring revenue</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">£{totalMRR.toLocaleString()}</div>
          <span className="app-metric-delta app-delta-up">↗ +12.4% MoM</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg plan retention</span>
            <div className="app-metric-icon"><DashIcon name="circle-check" size={16}/></div>
          </div>
          <div className="app-metric-value">93%</div>
          <span className="app-metric-delta app-delta-up">↗ +1.8pts</span>
        </div>
      </div>

      <div className="app-segments">
        {tabs.map(t => (
          <button key={t.id}
            className={"app-chip" + (tab === t.id ? " is-active" : "")}
            onClick={() => setTab(t.id)}>
            {t.l}<span className="app-chip-count">{t.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Export</button>
          <button className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>Create plan</button>
        </span>
      </div>

      <div className="app-plan-grid">
        {filtered.map(p => (
          <div key={p.id} className={"app-plan-card" + (p.featured ? " is-featured" : "")}>
            {p.status === "active"   && <span className="app-plan-badge is-active">● Active</span>}
            {p.status === "trial"    && <span className="app-plan-badge is-trial">In pilot</span>}
            {p.status === "archived" && <span className="app-plan-badge is-archived">Archived</span>}
            <div className="app-plan-head">
              <div className="app-plan-name">{p.name}</div>
              <p className="app-plan-desc">{p.desc}</p>
              <div className="app-plan-price">
                <span style={{ fontSize: 22, color: "#6b7280", fontWeight: 700 }}>£</span>
                <span className="app-plan-amount">{p.price}</span>
                <span className="app-plan-cadence">{p.cadence}</span>
              </div>
            </div>
            <div className="app-plan-stats">
              <div>
                <div className="app-plan-stat-v">{p.members}</div>
                <div className="app-plan-stat-l">Members</div>
              </div>
              <div>
                <div className="app-plan-stat-v">£{p.mrr.toLocaleString()}</div>
                <div className="app-plan-stat-l">MRR</div>
              </div>
              <div>
                <div className="app-plan-stat-v">{p.retention ? p.retention + "%" : "—"}</div>
                <div className="app-plan-stat-l">Retention</div>
              </div>
            </div>
            <ul className="app-plan-features">
              {p.features.map((f, i) => <li key={i}>{f}</li>)}
            </ul>
            <div className="app-plan-actions">
              <button className="app-btn app-btn-secondary"><DashIcon name="settings" size={12}/>Edit</button>
              <button className="app-btn app-btn-ghost"><DashIcon name="users" size={12}/>Members</button>
              <button className="app-btn app-btn-ghost"><DashIcon name="more-horizontal" size={14}/></button>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}

window.PlansPage = PlansPage;
