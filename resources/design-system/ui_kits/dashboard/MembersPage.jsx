/* global React, DashIcon */
const { useState: useStateMem } = React;

function MembersPage() {
  const [segment, setSegment] = useStateMem("all");
  const [selected, setSelected] = useStateMem(new Set());

  const all = [
    { id:1, name:"Olivia Bennett",   email:"olivia.b@example.com",   plan:"Premium",   joined:"Mar 2023", last:"Today, 07:14",  mrr:89, risk:"low",  status:"active"  },
    { id:2, name:"Marcus Liu",       email:"m.liu@example.com",      plan:"Standard",  joined:"Jan 2024", last:"Yesterday",     mrr:59, risk:"low",  status:"active"  },
    { id:3, name:"Priya Shah",       email:"p.shah@example.com",     plan:"Standard",  joined:"Sep 2023", last:"12 days ago",   mrr:59, risk:"med",  status:"warn"    },
    { id:4, name:"Tomás Álvarez",    email:"tomas@example.com",      plan:"Founding",  joined:"Jan 2022", last:"Today, 06:42",  mrr:39, risk:"low",  status:"active"  },
    { id:5, name:"Hannah Webb",      email:"hwebb@example.com",      plan:"Standard",  joined:"Apr 2024", last:"2 days ago",    mrr:59, risk:"low",  status:"active"  },
    { id:6, name:"Yusuf Demir",      email:"yusuf.d@example.com",    plan:"Premium",   joined:"Aug 2023", last:"37 days ago",   mrr:89, risk:"high", status:"risk"    },
    { id:7, name:"Sofia Romano",     email:"sromano@example.com",    plan:"Standard",  joined:"Nov 2023", last:"Today, 09:20",  mrr:59, risk:"low",  status:"active"  },
    { id:8, name:"Jamal King",       email:"j.king@example.com",     plan:"Premium",   joined:"Feb 2025", last:"6 days ago",    mrr:89, risk:"low",  status:"trial"   },
    { id:9, name:"Lena Park",        email:"lena.p@example.com",     plan:"Standard",  joined:"Jul 2023", last:"4 days ago",    mrr:59, risk:"med",  status:"warn"    },
    { id:10,name:"Daniel Okafor",    email:"d.okafor@example.com",   plan:"Founding",  joined:"Dec 2021", last:"Today, 08:01",  mrr:39, risk:"low",  status:"active", vip:true },
  ];

  const segments = [
    { id:"all",      l:"All members",  c: 2481 },
    { id:"active",   l:"Active",       c: 2391 },
    { id:"trial",    l:"On trial",     c: 17 },
    { id:"atrisk",   l:"At risk",      c: 37 },
    { id:"vip",      l:"VIP / Founding", c: 84 },
    { id:"churned",  l:"Churned (90d)", c: 56 },
  ];

  const filtered = segment === "atrisk" ? all.filter(m => m.status === "warn" || m.status === "risk")
                  : segment === "trial" ? all.filter(m => m.status === "trial")
                  : segment === "vip"   ? all.filter(m => m.vip || m.plan === "Founding")
                  : all;

  const toggle = (id) => {
    const s = new Set(selected);
    s.has(id) ? s.delete(id) : s.add(id);
    setSelected(s);
  };
  const toggleAll = () => {
    if (selected.size === filtered.length) setSelected(new Set());
    else setSelected(new Set(filtered.map(m => m.id)));
  };

  const pill = (s) => {
    if (s === "active") return <span className="app-pill app-pill-good">● Active</span>;
    if (s === "warn")   return <span className="app-pill app-pill-warn">At risk</span>;
    if (s === "risk")   return <span className="app-pill app-pill-risk">High risk</span>;
    if (s === "trial")  return <span className="app-pill" style={{background:"#eff6ff",color:"#1d4ed8"}}>Trial</span>;
    return <span className="app-pill app-pill-muted">—</span>;
  };

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Active members</span>
            <div className="app-metric-icon"><DashIcon name="users" size={16}/></div>
          </div>
          <div className="app-metric-value">2,481</div>
          <span className="app-metric-delta app-delta-up">↗ +128 this month</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">New sign-ups</span>
            <div className="app-metric-icon"><DashIcon name="user-plus" size={16}/></div>
          </div>
          <div className="app-metric-value">142</div>
          <span className="app-metric-delta app-delta-up">↗ +18% vs last month</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">At-risk</span>
            <div className="app-metric-icon"><DashIcon name="alert-circle" size={16}/></div>
          </div>
          <div className="app-metric-value">37</div>
          <span className="app-metric-delta app-delta-down">↘ no check-in 14d+</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Retention (90d)</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">94.2%</div>
          <span className="app-metric-delta app-delta-up">↗ +1.8pts</span>
        </div>
      </div>

      <div className="app-filter-bar">
        <div className="app-filter-search">
          <DashIcon name="search" size={14}/>
          <input placeholder="Search by name, email, plan, PIN…" />
        </div>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Plan</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Joined</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Risk</button>
        <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Export</button>
      </div>

      <div className="app-segments">
        {segments.map(s => (
          <button key={s.id}
            className={"app-chip" + (segment === s.id ? " is-active" : "")}
            onClick={() => { setSegment(s.id); setSelected(new Set()); }}>
            {s.l}
            <span className="app-chip-count">{s.c}</span>
          </button>
        ))}
      </div>

      {selected.size > 0 && (
        <div className="app-bulk-bar">
          <span>{selected.size} selected</span>
          <div className="app-bulk-bar-actions">
            <button className="app-btn app-btn-secondary"><DashIcon name="message-circle" size={14}/>Message</button>
            <button className="app-btn app-btn-secondary"><DashIcon name="receipt" size={14}/>Change plan</button>
            <button className="app-btn app-btn-ghost" style={{ color: "#b91c1c" }} onClick={() => setSelected(new Set())}>
              Clear
            </button>
          </div>
        </div>
      )}

      <div className="app-card" style={{ padding: 0 }}>
        <table className="app-table">
          <thead>
            <tr>
              <th style={{ width: 36 }}>
                <input type="checkbox" style={{ accentColor: "#006bff" }}
                       checked={selected.size === filtered.length && filtered.length > 0}
                       onChange={toggleAll}/>
              </th>
              <th>Member</th>
              <th>Plan</th>
              <th>Joined</th>
              <th>Last check-in</th>
              <th>MRR</th>
              <th>Status</th>
              <th style={{ width: 40 }}></th>
            </tr>
          </thead>
          <tbody>
            {filtered.map(m => (
              <tr key={m.id}>
                <td onClick={(e) => e.stopPropagation()}>
                  <input type="checkbox" style={{ accentColor: "#006bff" }}
                         checked={selected.has(m.id)} onChange={() => toggle(m.id)}/>
                </td>
                <td>
                  <div className="app-member-cell">
                    <div className="app-member-avatar">
                      {m.name.split(" ").map(s => s[0]).join("").slice(0,2)}
                    </div>
                    <div>
                      <div style={{ fontWeight: 700, display: "flex", alignItems: "center", gap: 6 }}>
                        {m.name}
                        {m.vip && <span className="app-pill" style={{background:"#fef3c7",color:"#92400e",padding:"1px 7px",fontSize:10}}>VIP</span>}
                      </div>
                      <div className="app-member-meta">{m.email}</div>
                    </div>
                  </div>
                </td>
                <td>{m.plan}</td>
                <td style={{ color: "#6b7280" }}>{m.joined}</td>
                <td style={{ color: "#6b7280" }}>{m.last}</td>
                <td style={{ fontWeight: 700 }}>£{m.mrr}</td>
                <td>{pill(m.status)}</td>
                <td><button className="app-btn app-btn-ghost" style={{ padding: 6 }}><DashIcon name="more-horizontal" size={16}/></button></td>
              </tr>
            ))}
          </tbody>
        </table>
        <div style={{ padding: "12px 16px", borderTop: "1px solid #f3f4f6", display: "flex", justifyContent: "space-between", color: "#6b7280", fontSize: 13 }}>
          <span>Showing 1–{filtered.length} of {segments.find(s => s.id === segment).c}</span>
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

window.MembersPage = MembersPage;
