/* global React, DashIcon */

function SchedulePage() {
  const days = ["Mon","Tue","Wed","Thu","Fri","Sat","Sun"];
  const dates = [19, 20, 21, 22, 23, 24, 25];
  const todayIdx = new Date().getDay() === 0 ? 6 : new Date().getDay() - 1;
  const hours = ["06:00","07:00","08:00","09:00","10:00","11:00","12:00","13:00","17:00","18:00","19:00","20:00"];

  // [hourIdx][dayIdx] = block | null
  const blocks = {};
  const set = (h, d, b) => {
    if (!blocks[h]) blocks[h] = {};
    blocks[h][d] = b;
  };
  // Morning
  set(1, 0, { name: "HIIT 45",       sub: "Sara · 18/20",  cls: "" });
  set(1, 1, { name: "HIIT 45",       sub: "Sara · 17/20",  cls: "" });
  set(1, 2, { name: "HIIT 45",       sub: "Sara · 20/20",  cls: "is-full" });
  set(1, 3, { name: "HIIT 45",       sub: "Sara · 19/20",  cls: "" });
  set(1, 4, { name: "HIIT 45",       sub: "Sara · 16/20",  cls: "" });
  set(2, 1, { name: "Vinyasa",       sub: "Lena · 14/18",  cls: "is-yoga" });
  set(2, 3, { name: "Vinyasa",       sub: "Lena · 12/18",  cls: "is-yoga" });
  set(3, 0, { name: "Spin Express",  sub: "Marco · 22/22", cls: "is-full" });
  set(3, 4, { name: "Spin Express",  sub: "Marco · 22/22", cls: "is-full" });
  set(6, 0, { name: "Reformer",      sub: "Priya · 9/14",  cls: "is-yoga" });
  set(6, 2, { name: "Reformer",      sub: "Priya · 11/14", cls: "is-yoga" });
  set(6, 4, { name: "Reformer",      sub: "Priya · 12/14", cls: "is-yoga" });
  set(8, 0, { name: "Spin",          sub: "Marco · 18/22", cls: "" });
  set(8, 1, { name: "Olympic Lift",  sub: "Jordan · 9/12", cls: "is-strength" });
  set(8, 2, { name: "Spin",          sub: "Marco · 16/22", cls: "" });
  set(8, 3, { name: "Olympic Lift",  sub: "Jordan · 8/12", cls: "is-strength" });
  set(8, 4, { name: "Spin",          sub: "Marco · 19/22", cls: "" });
  set(9, 0, { name: "Strength",      sub: "Jordan · 16/18",cls: "is-strength" });
  set(9, 2, { name: "Strength",      sub: "Jordan · 14/18",cls: "is-strength" });
  set(9, 4, { name: "Strength",      sub: "Jordan · 17/18",cls: "is-strength" });
  set(10, 2, { name: "Yoga Restore", sub: "Lena · 11/16",  cls: "is-yoga" });
  set(10, 6, { name: "Yoga Restore", sub: "Lena · 8/16",   cls: "is-yoga" });
  set(5, 5,  { name: "Powerlifting", sub: "Jordan · 11/14",cls: "is-strength" });

  return (
    <>
      <div className="app-filter-bar">
        <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
          <button className="app-btn app-btn-secondary" style={{ padding: "6px 10px" }}><DashIcon name="arrow-up-right" size={14}/></button>
          <div style={{ fontSize: 16, fontWeight: 800, color: "#111827", padding: "0 8px" }}>
            19 May – 25 May 2026
          </div>
          <button className="app-btn app-btn-secondary" style={{ padding: "6px 10px" }}><DashIcon name="arrow-up-right" size={14}/></button>
          <button className="app-chip" style={{ marginLeft: 8 }}>Today</button>
        </div>
        <div className="app-filter-search" style={{ flex: 0, minWidth: 200 }}>
          <DashIcon name="search" size={14}/>
          <input placeholder="Search classes / trainers" />
        </div>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Trainer</button>
        <button className="app-chip"><DashIcon name="filter" size={12}/> Room</button>
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          <div className="app-range">
            <button>Day</button>
            <button className="is-active">Week</button>
            <button>Month</button>
          </div>
          <a href="classes.html" className="app-btn app-btn-secondary"><DashIcon name="dumbbell" size={14}/>Class catalog</a>
          <button className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>Add class</button>
        </span>
      </div>

      <div className="app-schedule-grid">
        <div className="app-schedule-head"></div>
        {days.map((d, i) => (
          <div key={d} className={"app-schedule-head" + (i === todayIdx ? " is-today" : "")}>
            {d}
            <strong>{dates[i]}</strong>
          </div>
        ))}

        {hours.map((h, hi) => (
          <React.Fragment key={h}>
            <div className="app-schedule-hour">{h}</div>
            {days.map((d, di) => {
              const b = blocks[hi] && blocks[hi][di];
              return (
                <div key={d + h} className={"app-schedule-cell" + (di === todayIdx ? " is-today" : "")}>
                  {b && (
                    <div className={"app-schedule-block " + b.cls}>
                      <span className="app-schedule-block-name">{b.name}</span>
                      <span className="app-schedule-block-meta">{b.sub}</span>
                    </div>
                  )}
                </div>
              );
            })}
          </React.Fragment>
        ))}
      </div>

      <div style={{ display: "flex", gap: 18, marginTop: 14, fontSize: 12, fontWeight: 700, color: "#6b7280", flexWrap: "wrap" }}>
        <span style={{ display: "inline-flex", alignItems: "center", gap: 7 }}>
          <span style={{ width: 12, height: 12, borderRadius: 3, background: "#eff6ff", borderLeft: "3px solid #006bff" }}/>
          Cardio
        </span>
        <span style={{ display: "inline-flex", alignItems: "center", gap: 7 }}>
          <span style={{ width: 12, height: 12, borderRadius: 3, background: "#ecfdf5", borderLeft: "3px solid #059669" }}/>
          Strength
        </span>
        <span style={{ display: "inline-flex", alignItems: "center", gap: 7 }}>
          <span style={{ width: 12, height: 12, borderRadius: 3, background: "#f3e8ff", borderLeft: "3px solid #7c3aed" }}/>
          Yoga & mobility
        </span>
        <span style={{ display: "inline-flex", alignItems: "center", gap: 7 }}>
          <span style={{ width: 12, height: 12, borderRadius: 3, background: "#fef3c7", borderLeft: "3px solid #f59e0b" }}/>
          Full · waitlist active
        </span>
      </div>
    </>
  );
}

window.SchedulePage = SchedulePage;
