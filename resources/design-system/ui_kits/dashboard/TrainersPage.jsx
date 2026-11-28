/* global React, DashIcon */

function TrainersPage() {
  const trainers = [
    { name: "Marco Vela",    spec: "Spin · Cardio",      online: true,  classes: 12, attend: 184, rating: 4.91, retention: 94, payroll: 780 },
    { name: "Jordan Reeve",  spec: "Strength · Olympic", online: true,  classes: 14, attend: 232, rating: 4.88, retention: 96, payroll: 920 },
    { name: "Priya Shah",    spec: "Pilates · Mobility", online: false, classes: 9,  attend: 112, rating: 4.86, retention: 95, payroll: 540 },
    { name: "Sara Bennett",  spec: "HIIT · Conditioning",online: true,  classes: 16, attend: 298, rating: 4.83, retention: 92, payroll: 1240 },
    { name: "Lena Park",     spec: "Yoga · Restore",     online: true,  classes: 10, attend: 124, rating: 4.92, retention: 96, payroll: 620 },
    { name: "Hannah Webb",   spec: "Spin · HIIT",        online: false, classes: 6,  attend: 84,  rating: 4.78, retention: 88, payroll: 380 },
    { name: "Tomás Álvarez", spec: "Powerlifting",       online: true,  classes: 10, attend: 102, rating: 4.84, retention: 91, payroll: 640 },
    { name: "Joel Park",     spec: "Boxing · Combat",    online: true,  classes: 8,  attend: 96,  rating: 4.82, retention: 90, payroll: 520 },
    { name: "Daniel Okafor", spec: "Strength · Coach",   online: false, classes: 11, attend: 148, rating: 4.87, retention: 93, payroll: 720 },
  ];

  const totalClasses = trainers.reduce((a, b) => a + b.classes, 0);
  const totalAttend  = trainers.reduce((a, b) => a + b.attend, 0);
  const avgRating    = (trainers.reduce((a, b) => a + b.rating, 0) / trainers.length).toFixed(2);
  const avgRetention = Math.round(trainers.reduce((a, b) => a + b.retention, 0) / trainers.length);

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Trainers on roster</span>
            <div className="app-metric-icon"><DashIcon name="users" size={16}/></div>
          </div>
          <div className="app-metric-value">{trainers.length}</div>
          <span className="app-metric-delta app-delta-up">↗ {trainers.filter(t => t.online).length} on shift now</span>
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
            <span className="app-metric-label">Avg member rating</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">{avgRating}<span style={{ fontSize: 18, color: "#9ca3af", fontWeight: 700 }}>/5</span></div>
          <span className="app-metric-delta">{totalAttend.toLocaleString()} member visits</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg class retention</span>
            <div className="app-metric-icon"><DashIcon name="circle-check" size={16}/></div>
          </div>
          <div className="app-metric-value">{avgRetention}%</div>
          <span className="app-metric-delta app-delta-up">↗ +2pts MoM</span>
        </div>
      </div>

      <div className="app-segments">
        <button className="app-chip is-active">All trainers <span className="app-chip-count">{trainers.length}</span></button>
        <button className="app-chip">On shift <span className="app-chip-count">{trainers.filter(t => t.online).length}</span></button>
        <button className="app-chip">By rating</button>
        <button className="app-chip">By retention</button>
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <a href="schedule.html" className="app-btn app-btn-secondary"><DashIcon name="calendar" size={14}/>Schedule</a>
          <button className="app-btn app-btn-primary"><DashIcon name="user-plus" size={14}/>Add trainer</button>
        </span>
      </div>

      <div className="app-staff-grid">
        {trainers.map(t => (
          <div key={t.name} className="app-staff-card">
            <div className="app-staff-head">
              <div className="app-staff-avatar">
                {t.name.split(" ").map(s => s[0]).join("").slice(0,2)}
                <div className={"app-staff-avatar-dot" + (t.online ? "" : " is-off")}/>
              </div>
              <div style={{ minWidth: 0 }}>
                <div className="app-staff-name">{t.name}</div>
                <div className="app-staff-role">{t.spec}</div>
              </div>
              <button className="app-btn app-btn-ghost" style={{ padding: 6, marginLeft: "auto" }}>
                <DashIcon name="more-horizontal" size={16}/>
              </button>
            </div>
            <div className="app-staff-stats">
              <div>
                <div className="app-staff-stat-value">{t.classes}</div>
                <div className="app-staff-stat-label">Classes</div>
              </div>
              <div>
                <div className="app-staff-stat-value">{t.rating}</div>
                <div className="app-staff-stat-label">Rating</div>
              </div>
              <div>
                <div className="app-staff-stat-value">{t.retention}%</div>
                <div className="app-staff-stat-label">Retention</div>
              </div>
            </div>
            <div className="app-staff-actions">
              <button className="app-btn app-btn-secondary"><DashIcon name="calendar" size={12}/>Schedule</button>
              <button className="app-btn app-btn-secondary"><DashIcon name="message-circle" size={12}/>Message</button>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}

window.TrainersPage = TrainersPage;
