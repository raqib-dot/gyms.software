/* global React, DashIcon */

function ActionList() {
  const items = [
    { icon: "credit-card",  title: "Retry 7 failed payments",  meta: "GoCardless · £312 in arrears" },
    { icon: "user-plus",    title: "Approve 3 new sign-ups",   meta: "Iron Paradise — Saturday" },
    { icon: "calendar",     title: "Spin 09:30 is full",       meta: "4 on the waitlist" },
    { icon: "message-circle", title: "Reply to 2 support tickets", meta: "Both flagged this morning" },
    { icon: "alert-circle", title: "37 members at risk",       meta: "No check-in in 14+ days" },
  ];

  return (
    <div className="app-card" style={{ minHeight: 320 }}>
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Today</div>
          <div className="app-card-sub">5 items need attention</div>
        </div>
        <button className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
          See all <DashIcon name="chevron-down" size={14}/>
        </button>
      </div>
      <div>
        {items.map((it, i) => (
          <div key={i} className="app-action-item">
            <div className="app-action-icon"><DashIcon name={it.icon} size={16}/></div>
            <div className="app-action-body">
              <div className="app-action-title">{it.title}</div>
              <div className="app-action-meta">{it.meta}</div>
            </div>
            <DashIcon name="chevron-down" size={14}/>
          </div>
        ))}
      </div>
    </div>
  );
}

window.ActionList = ActionList;
