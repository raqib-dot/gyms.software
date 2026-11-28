/* global React, DashIcon */

function StaffPage() {
  const staff = [
    { name: "Sara Bennett",   role: "Owner",         online: true,  hours: 38, classes: 0,  payroll: 0,    img: "SB" },
    { name: "Joel Park",      role: "Admin",         online: true,  hours: 32, classes: 0,  payroll: 1240, img: "JP" },
    { name: "Marco Vela",     role: "Trainer",       online: true,  hours: 22, classes: 12, payroll: 780,  img: "MV" },
    { name: "Priya Shah",     role: "Trainer",       online: false, hours: 18, classes: 9,  payroll: 540,  img: "PS" },
    { name: "Jordan Reeve",   role: "Trainer",       online: true,  hours: 26, classes: 14, payroll: 920,  img: "JR" },
    { name: "Lena Park",      role: "Front desk",    online: true,  hours: 30, classes: 0,  payroll: 690,  img: "LP" },
    { name: "Daniel Okafor",  role: "Front desk",    online: false, hours: 22, classes: 0,  payroll: 510,  img: "DO" },
    { name: "Hannah Webb",    role: "Trainer",       online: false, hours: 14, classes: 6,  payroll: 380,  img: "HW" },
    { name: "Tomás Álvarez",  role: "Trainer",       online: true,  hours: 20, classes: 10, payroll: 640,  img: "TA" },
  ];
  const [tab, setTab] = React.useState("all");
  const roles = [
    { id: "all", l: "All staff", c: staff.length },
    { id: "Owner", l: "Owners", c: staff.filter(s => s.role === "Owner").length },
    { id: "Admin", l: "Admins", c: staff.filter(s => s.role === "Admin").length },
    { id: "Front desk", l: "Front desk", c: staff.filter(s => s.role === "Front desk").length },
    { id: "Trainer", l: "Trainers", c: staff.filter(s => s.role === "Trainer").length },
  ];
  const filtered = tab === "all" ? staff : staff.filter(s => s.role === tab);
  const onlineCount = staff.filter(s => s.online).length;
  const totalPayroll = staff.reduce((a, b) => a + b.payroll, 0);
  const totalClasses = staff.reduce((a, b) => a + b.classes, 0);

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Staff on shift now</span>
            <div className="app-metric-icon"><DashIcon name="users" size={16}/></div>
          </div>
          <div className="app-metric-value">{onlineCount} <span style={{ color: "#9ca3af", fontWeight: 700, fontSize: 18 }}>/ {staff.length}</span></div>
          <span className="app-metric-delta app-delta-up">↗ Full coverage 06–22</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Classes this week</span>
            <div className="app-metric-icon"><DashIcon name="dumbbell" size={16}/></div>
          </div>
          <div className="app-metric-value">{totalClasses}</div>
          <span className="app-metric-delta app-delta-up">↗ +4 vs last week</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Payroll this period</span>
            <div className="app-metric-icon"><DashIcon name="credit-card" size={16}/></div>
          </div>
          <div className="app-metric-value">£{totalPayroll.toLocaleString()}</div>
          <span className="app-metric-delta">Auto-calc from attendance</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg trainer rating</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">4.84<span style={{ fontSize: 18, color: "#9ca3af", fontWeight: 700 }}>/5</span></div>
          <span className="app-metric-delta app-delta-up">↗ 412 reviews</span>
        </div>
      </div>

      <div className="app-segments">
        {roles.map(r => (
          <button key={r.id}
            className={"app-chip" + (tab === r.id ? " is-active" : "")}
            onClick={() => setTab(r.id)}>
            {r.l}
            <span className="app-chip-count">{r.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <button className="app-btn app-btn-secondary"><DashIcon name="calendar" size={14}/>Shift schedule</button>
          <button className="app-btn app-btn-primary"><DashIcon name="user-plus" size={14}/>Add staff</button>
        </span>
      </div>

      <div className="app-staff-grid">
        {filtered.map(s => (
          <div key={s.name} className="app-staff-card">
            <div className="app-staff-head">
              <div className="app-staff-avatar">
                {s.img}
                <div className={"app-staff-avatar-dot" + (s.online ? "" : " is-off")} />
              </div>
              <div style={{ minWidth: 0 }}>
                <div className="app-staff-name">{s.name}</div>
                <div className="app-staff-role">{s.role}</div>
              </div>
              <button className="app-btn app-btn-ghost" style={{ padding: 6, marginLeft: "auto" }}>
                <DashIcon name="more-horizontal" size={16}/>
              </button>
            </div>
            <div className="app-staff-stats">
              <div>
                <div className="app-staff-stat-value">{s.hours}h</div>
                <div className="app-staff-stat-label">This week</div>
              </div>
              <div>
                <div className="app-staff-stat-value">{s.classes}</div>
                <div className="app-staff-stat-label">Classes</div>
              </div>
              <div>
                <div className="app-staff-stat-value">£{s.payroll}</div>
                <div className="app-staff-stat-label">Payroll</div>
              </div>
            </div>
            <div className="app-staff-actions">
              <button className="app-btn app-btn-secondary"><DashIcon name="message-circle" size={12}/>Message</button>
              <button className="app-btn app-btn-secondary"><DashIcon name="settings" size={12}/>Permissions</button>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}

window.StaffPage = StaffPage;
