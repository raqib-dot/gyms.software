/* global React, DashIcon */

function ClassesPage() {
  const cats = [
    { id: "all",      l: "All classes",   c: 18 },
    { id: "Strength", l: "Strength",      c: 6 },
    { id: "Cardio",   l: "Cardio",        c: 5 },
    { id: "Yoga",     l: "Yoga & mobility", c: 4 },
    { id: "Combat",   l: "Combat",        c: 3 },
  ];
  const [cat, setCat] = React.useState("all");

  const classes = [
    { name: "Strength Foundations", cat: "Strength", img: "../../assets/imagery/gym-interior-1.webp", rec: "Mon · Wed · Fri 18:00", cap: 18,  fill: 92, retention: 96, trainers: 3 },
    { name: "Olympic Lifting",      cat: "Strength", img: "../../assets/imagery/gym-interior-2.webp", rec: "Tue · Thu 19:00",       cap: 12,  fill: 88, retention: 94, trainers: 2 },
    { name: "Powerlifting Club",    cat: "Strength", img: "../../assets/imagery/gym-interior-3.webp", rec: "Sat 10:00",             cap: 14,  fill: 78, retention: 91, trainers: 2 },
    { name: "HIIT 45",              cat: "Cardio",   img: "../../assets/imagery/hiit-class-1.webp",   rec: "Daily 07:00",           cap: 20,  fill: 96, retention: 88, trainers: 4 },
    { name: "Spin Express",         cat: "Cardio",   img: "../../assets/imagery/gym-interior-1.webp", rec: "Mon-Fri 09:30 · 17:30", cap: 22,  fill: 99, retention: 92, trainers: 3 },
    { name: "Tabata Tuesdays",      cat: "Cardio",   img: "../../assets/imagery/hiit-class-1.webp",   rec: "Tue 12:00",             cap: 16,  fill: 71, retention: 84, trainers: 2 },
    { name: "Reformer Pilates",     cat: "Yoga",     img: "../../assets/imagery/gym-interior-2.webp", rec: "Mon · Wed · Fri 12:00", cap: 14,  fill: 82, retention: 95, trainers: 2 },
    { name: "Yoga Restore",         cat: "Yoga",     img: "../../assets/imagery/gym-interior-3.webp", rec: "Sun · Wed 19:30",       cap: 16,  fill: 68, retention: 89, trainers: 2 },
    { name: "Vinyasa Flow",         cat: "Yoga",     img: "../../assets/imagery/gym-interior-2.webp", rec: "Tue · Thu 07:30",       cap: 18,  fill: 74, retention: 87, trainers: 3 },
  ];

  const filtered = cat === "all" ? classes : classes.filter(c => c.cat === cat);

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Classes this week</span>
            <div className="app-metric-icon"><DashIcon name="dumbbell" size={16}/></div>
          </div>
          <div className="app-metric-value">86</div>
          <span className="app-metric-delta app-delta-up">↗ +4 vs last week</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg fill rate</span>
            <div className="app-metric-icon"><DashIcon name="bar-chart-3" size={16}/></div>
          </div>
          <div className="app-metric-value">84%</div>
          <span className="app-metric-delta app-delta-up">↗ +6pts MoM</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">No-show rate</span>
            <div className="app-metric-icon"><DashIcon name="alert-circle" size={16}/></div>
          </div>
          <div className="app-metric-value">0.8%</div>
          <span className="app-metric-delta app-delta-up">↗ -1.4pts</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Waitlist promotions</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">137</div>
          <span className="app-metric-delta">Auto · this week</span>
        </div>
      </div>

      <div className="app-segments">
        {cats.map(c => (
          <button key={c.id}
            className={"app-chip" + (cat === c.id ? " is-active" : "")}
            onClick={() => setCat(c.id)}>
            {c.l}
            <span className="app-chip-count">{c.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <a href="schedule.html" className="app-btn app-btn-secondary"><DashIcon name="calendar" size={14}/>View schedule</a>
          <button className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>Create class</button>
        </span>
      </div>

      <div className="app-class-grid">
        {filtered.map(c => (
          <div key={c.name} className="app-class-card">
            <div className="app-class-thumb" style={{ backgroundImage: `url('${c.img}')` }}>
              <span className="app-class-thumb-cat">{c.cat}</span>
            </div>
            <div className="app-class-body">
              <div>
                <div className="app-class-name">{c.name}</div>
                <div className="app-class-meta">
                  {c.rec} · cap {c.cap} · {c.trainers} trainers
                </div>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
                <div className="app-capacity-bar" style={{ flex: 1 }}>
                  <div className="app-capacity-fill" style={{ width: c.fill + "%" }} />
                </div>
                <span style={{ fontSize: 11.5, fontWeight: 800, color: "#374151" }}>{c.fill}% fill</span>
              </div>
              <div className="app-class-metrics">
                <div>
                  <div className="app-class-metric-v">{c.retention}%</div>
                  <div className="app-class-metric-l">Retention</div>
                </div>
                <div>
                  <div className="app-class-metric-v">{c.fill}%</div>
                  <div className="app-class-metric-l">Avg fill</div>
                </div>
              </div>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}

window.ClassesPage = ClassesPage;
