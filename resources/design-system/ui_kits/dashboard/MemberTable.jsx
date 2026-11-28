/* global React, DashIcon */

function MemberTable({ onSelect }) {
  const members = [
    { id: 1, name: "Olivia Bennett",  email: "olivia.b@example.com",  plan: "Premium",  last: "Today, 07:14",  status: "active" },
    { id: 2, name: "Marcus Liu",      email: "m.liu@example.com",     plan: "Standard", last: "Yesterday",     status: "active" },
    { id: 3, name: "Priya Shah",      email: "p.shah@example.com",    plan: "Standard", last: "12 days ago",   status: "warn"   },
    { id: 4, name: "Tomás Álvarez",   email: "tomas@example.com",     plan: "Founding", last: "Today, 06:42",  status: "active" },
    { id: 5, name: "Hannah Webb",     email: "hwebb@example.com",     plan: "Standard", last: "2 days ago",    status: "active" },
    { id: 6, name: "Yusuf Demir",     email: "yusuf.d@example.com",   plan: "Premium",  last: "37 days ago",   status: "risk"   },
    { id: 7, name: "Sofia Romano",    email: "sromano@example.com",   plan: "Standard", last: "Today, 09:20",  status: "active" },
  ];

  const pill = (s) => {
    if (s === "active") return <span className="app-pill app-pill-good">● Active</span>;
    if (s === "warn")   return <span className="app-pill app-pill-warn">At risk</span>;
    if (s === "risk")   return <span className="app-pill app-pill-risk">High risk</span>;
    return <span className="app-pill app-pill-muted">—</span>;
  };

  return (
    <div className="app-card" style={{ padding: 0 }}>
      <div className="app-card-head" style={{ padding: "16px 20px", marginBottom: 0, borderBottom: "1px solid #f3f4f6" }}>
        <div>
          <div className="app-card-title">Members</div>
          <div className="app-card-sub">Latest 7 sign-ins</div>
        </div>
        <div style={{ display: "flex", gap: 8 }}>
          <button className="app-btn app-btn-ghost"><DashIcon name="filter" size={14}/>Filter</button>
          <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Export</button>
        </div>
      </div>
      <table className="app-table">
        <thead>
          <tr>
            <th style={{ width: "32%" }}>Member</th>
            <th>Plan</th>
            <th>Last check-in</th>
            <th>Status</th>
            <th style={{ width: 40 }}></th>
          </tr>
        </thead>
        <tbody>
          {members.map(m => (
            <tr key={m.id} onClick={() => onSelect && onSelect(m)}>
              <td>
                <div className="app-member-cell">
                  <div className="app-member-avatar">
                    {m.name.split(" ").map(s => s[0]).join("").slice(0,2)}
                  </div>
                  <div>
                    <div style={{ fontWeight: 700 }}>{m.name}</div>
                    <div className="app-member-meta">{m.email}</div>
                  </div>
                </div>
              </td>
              <td>{m.plan}</td>
              <td style={{ color: "#6b7280" }}>{m.last}</td>
              <td>{pill(m.status)}</td>
              <td><button className="app-btn app-btn-ghost" style={{ padding: 6 }}><DashIcon name="more-horizontal" size={16}/></button></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

window.MemberTable = MemberTable;
