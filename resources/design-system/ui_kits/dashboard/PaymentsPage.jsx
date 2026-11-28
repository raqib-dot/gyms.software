/* global React, DashIcon */
const { useState: useStatePay } = React;

function PaymentsPage() {
  const [tab, setTab] = useStatePay("all");

  const rows = [
    { name: "Olivia Bennett",  plan: "Premium",  amount: 89.00,  status: "paid",     method: "dd",   date: "Today, 09:14", ref: "GC-7741" },
    { name: "Marcus Liu",      plan: "Standard", amount: 59.00,  status: "paid",     method: "dd",   date: "Today, 08:32", ref: "GC-7740" },
    { name: "Tomás Álvarez",   plan: "Founding", amount: 39.00,  status: "paid",     method: "dd",   date: "Today, 07:18", ref: "GC-7739" },
    { name: "Yusuf Demir",     plan: "Premium",  amount: 89.00,  status: "failed",   method: "dd",   date: "Today, 06:42", ref: "GC-7738", note: "Insufficient funds — retry on Mon" },
    { name: "Sofia Romano",    plan: "Standard", amount: 59.00,  status: "paid",     method: "dd",   date: "Yesterday",    ref: "GC-7732" },
    { name: "Hannah Webb",     plan: "Standard", amount: 59.00,  status: "paid",     method: "dd",   date: "Yesterday",    ref: "GC-7731" },
    { name: "Jamal King",      plan: "Premium",  amount: 89.00,  status: "pending",  method: "dd",   date: "Yesterday",    ref: "GC-7730" },
    { name: "Priya Shah",      plan: "Day pass", amount: 12.00,  status: "paid",     method: "card", date: "Yesterday",    ref: "ST-3318" },
    { name: "Lena Park",       plan: "Off-peak", amount: 39.00,  status: "paid",     method: "dd",   date: "2 days ago",   ref: "GC-7720" },
    { name: "Daniel Okafor",   plan: "Founding", amount: 39.00,  status: "refunded", method: "card", date: "3 days ago",   ref: "ST-3310", note: "Refund processed" },
    { name: "Anika Patel",     plan: "Day pass", amount: 12.00,  status: "paid",     method: "cash", date: "3 days ago",   ref: "POS-201" },
    { name: "Owen Reilly",     plan: "Premium",  amount: 89.00,  status: "failed",   method: "dd",   date: "3 days ago",   ref: "GC-7711", note: "Mandate cancelled" },
  ];

  const tabs = [
    { id: "all",      l: "All",      c: rows.length },
    { id: "paid",     l: "Paid",     c: rows.filter(r => r.status === "paid").length },
    { id: "pending",  l: "Pending",  c: rows.filter(r => r.status === "pending").length },
    { id: "failed",   l: "Failed",   c: rows.filter(r => r.status === "failed").length },
    { id: "refunded", l: "Refunded", c: rows.filter(r => r.status === "refunded").length },
  ];
  const filtered = tab === "all" ? rows : rows.filter(r => r.status === tab);

  const pill = (s) => {
    const map = {
      paid:     { c: "app-pill-good", l: "Paid" },
      pending:  { c: "app-pill-warn", l: "Pending" },
      failed:   { c: "app-pill-risk", l: "Failed" },
      refunded: { c: "app-pill-muted", l: "Refunded" },
    };
    return <span className={"app-pill " + map[s].c}>{map[s].l}</span>;
  };
  const methodLabel = { dd: "Direct debit", card: "Card", cash: "Cash" };
  const methodCls   = { dd: "is-dd", card: "is-card", cash: "is-cash" };

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Collected this month</span>
            <div className="app-metric-icon"><DashIcon name="credit-card" size={16}/></div>
          </div>
          <div className="app-metric-value">£48,920</div>
          <span className="app-metric-delta app-delta-up">↗ +12.4% vs last</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Pending settlement</span>
            <div className="app-metric-icon"><DashIcon name="clock" size={16}/></div>
          </div>
          <div className="app-metric-value">£2,140</div>
          <span className="app-metric-delta">31 charges</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Failed today</span>
            <div className="app-metric-icon"><DashIcon name="alert-circle" size={16}/></div>
          </div>
          <div className="app-metric-value" style={{ color: "#dc2626" }}>£312</div>
          <span className="app-metric-delta app-delta-down">↘ 7 attempts · auto-retry</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Recovery rate</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">94%</div>
          <span className="app-metric-delta app-delta-up">↗ +2pts MoM</span>
        </div>
      </div>

      <div className="app-row-grid-2to1" style={{ marginBottom: 16 }}>
        <div className="app-card">
          <div className="app-card-head">
            <div>
              <div className="app-card-title">Collection health</div>
              <div className="app-card-sub">Last 30 days · all methods</div>
            </div>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
              30d <DashIcon name="chevron-down" size={14}/>
            </button>
          </div>
          <div className="app-donut-card" style={{ border: 0, padding: 0 }}>
            <div className="app-donut-wrap"
                 style={{ background: "conic-gradient(#006bff 0 92%, #f1f5f9 92% 100%)" }}>
              <div className="app-donut-inner">
                <div>
                  <div className="app-donut-value">92%</div>
                  <div className="app-donut-label">Collected</div>
                </div>
              </div>
            </div>
            <div className="app-donut-detail">
              <div className="app-donut-row">
                <span className="app-donut-row-dot"/>
                <span className="app-donut-row-label">Collected on first attempt</span>
                <span className="app-donut-row-value">£44,985 · 92%</span>
              </div>
              <div className="app-donut-row">
                <span className="app-donut-row-dot is-pending"/>
                <span className="app-donut-row-label">Recovered via retry & dunning</span>
                <span className="app-donut-row-value">£3,512 · 7%</span>
              </div>
              <div className="app-donut-row">
                <span className="app-donut-row-dot is-fail"/>
                <span className="app-donut-row-label">Unrecovered (written off)</span>
                <span className="app-donut-row-value">£423 · 1%</span>
              </div>
            </div>
          </div>
        </div>

        <div className="app-card">
          <div className="app-card-head">
            <div>
              <div className="app-card-title">Providers</div>
              <div className="app-card-sub">Connected accounts</div>
            </div>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
              <DashIcon name="settings" size={14}/>
            </button>
          </div>
          <div className="mon-status-list">
            <div className="mon-status-row">
              <div className="mon-status-dot"/>
              <div>
                <div className="mon-status-name">GoCardless</div>
                <div className="mon-status-sub">Direct-debit · 92% collection</div>
              </div>
              <div className="mon-status-meta">£12.4k today</div>
            </div>
            <div className="mon-status-row">
              <div className="mon-status-dot"/>
              <div>
                <div className="mon-status-name">Stripe Connect</div>
                <div className="mon-status-sub">One-off card payments</div>
              </div>
              <div className="mon-status-meta">£2.1k today</div>
            </div>
            <div className="mon-status-row">
              <div className="mon-status-dot"/>
              <div>
                <div className="mon-status-name">POS terminal</div>
                <div className="mon-status-sub">Cash & card at reception</div>
              </div>
              <div className="mon-status-meta">£312 today</div>
            </div>
          </div>
        </div>
      </div>

      <div className="app-filter-bar">
        <div className="app-filter-search">
          <DashIcon name="search" size={14}/>
          <input placeholder="Search by member, reference, plan…" />
        </div>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Method</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Date range</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Amount</button>
        <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Export</button>
      </div>

      <div className="app-segments">
        {tabs.map(t => (
          <button key={t.id}
            className={"app-chip" + (tab === t.id ? " is-active" : "")}
            onClick={() => setTab(t.id)}>
            {t.l}<span className="app-chip-count">{t.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", color: "#6b7280", fontSize: 13, fontWeight: 600 }}>
          {filtered.length} of {rows.length} payments
        </span>
      </div>

      <div className="app-card app-pay-table-card">
        <table className="app-table">
          <thead>
            <tr>
              <th>Member</th>
              <th>Plan</th>
              <th>Method</th>
              <th>Date</th>
              <th>Reference</th>
              <th>Status</th>
              <th style={{ textAlign: "right" }}>Amount</th>
              <th style={{ width: 40 }}></th>
            </tr>
          </thead>
          <tbody>
            {filtered.map((r, i) => (
              <tr key={i}>
                <td>
                  <div className="app-member-cell">
                    <div className="app-member-avatar" style={{ width: 28, height: 28, fontSize: 10 }}>
                      {r.name.split(" ").map(s => s[0]).join("").slice(0,2)}
                    </div>
                    <div>
                      <div style={{ fontWeight: 700 }}>{r.name}</div>
                      {r.note && <div className="app-member-meta" style={{ color: r.status === "failed" ? "#dc2626" : "#6b7280" }}>{r.note}</div>}
                    </div>
                  </div>
                </td>
                <td>{r.plan}</td>
                <td>
                  <span className={"app-pay-method " + methodCls[r.method]}>{methodLabel[r.method]}</span>
                </td>
                <td style={{ color: "#6b7280" }}>{r.date}</td>
                <td style={{ fontFamily: "var(--gs-font-mono)", fontSize: 12, color: "#6b7280" }}>{r.ref}</td>
                <td>{pill(r.status)}</td>
                <td>
                  <span className={"app-pay-amount" + (r.status === "failed" ? " is-fail" : r.status === "refunded" ? " is-refund" : "")}>
                    {r.status === "refunded" ? "−" : ""}£{r.amount.toFixed(2)}
                  </span>
                </td>
                <td>
                  <button className="app-btn app-btn-ghost" style={{ padding: 6 }}>
                    <DashIcon name="more-horizontal" size={16}/>
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <div style={{ padding: "12px 16px", borderTop: "1px solid #f3f4f6", display: "flex", justifyContent: "space-between", color: "#6b7280", fontSize: 13 }}>
          <span>Showing 1–{filtered.length} of {rows.length}</span>
          <div style={{ display: "flex", gap: 6 }}>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>← Prev</button>
            <button className="app-btn app-btn-secondary" style={{ padding: "4px 10px" }}>1</button>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>2</button>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>3</button>
            <button className="app-btn app-btn-ghost" style={{ padding: "4px 10px" }}>Next →</button>
          </div>
        </div>
      </div>
    </>
  );
}

window.PaymentsPage = PaymentsPage;
