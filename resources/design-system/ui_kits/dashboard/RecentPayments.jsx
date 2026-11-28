/* global React, DashIcon */

function RecentPayments() {
  const rows = [
    { name: "Marcus Liu",     plan: "Standard",  amount: 59,  status: "ok",  when: "2 min" },
    { name: "Olivia Bennett", plan: "Premium",   amount: 89,  status: "ok",  when: "14 min" },
    { name: "Tomás Álvarez",  plan: "Founding",  amount: 39,  status: "ok",  when: "1h" },
    { name: "Yusuf Demir",    plan: "Premium",   amount: 89,  status: "fail", when: "2h",  meta: "Insufficient funds — retrying" },
    { name: "Sofia Romano",   plan: "Standard",  amount: 59,  status: "ok",  when: "3h" },
  ];
  const fmt = (n) => "£" + n.toFixed(2);

  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Recent payments</div>
          <div className="app-card-sub">GoCardless · live stream</div>
        </div>
        <a href="#payments" className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
          See all
          <DashIcon name="chevron-down" size={14}/>
        </a>
      </div>
      <div className="app-payments">
        {rows.map((r, i) => (
          <div key={i} className="app-payment-row">
            <div className="app-payment-name">
              <div className="app-member-avatar" style={{ width: 28, height: 28, fontSize: 10 }}>
                {r.name.split(" ").map(s => s[0]).join("").slice(0,2)}
              </div>
              <div>
                {r.name}
                <div className="app-payment-meta">
                  {r.plan}{r.meta ? " · " + r.meta : ""}
                </div>
              </div>
            </div>
            <span className={"app-pill " + (r.status === "ok" ? "app-pill-good" : "app-pill-risk")}>
              {r.status === "ok" ? "Paid" : "Failed"}
            </span>
            <span className={"app-payment-amount" + (r.status === "fail" ? " is-fail" : "")}>
              {fmt(r.amount)}
            </span>
          </div>
        ))}
      </div>
    </div>
  );
}

window.RecentPayments = RecentPayments;
