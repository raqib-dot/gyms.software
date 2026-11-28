/* global React, DashIcon */

function UpcomingClasses() {
  const today = [
    { time: "12:00", name: "Reformer Pilates",  trainer: "Priya",   booked: 9,  cap: 14 },
    { time: "17:30", name: "Spin Express",      trainer: "Marco",   booked: 22, cap: 22 },
    { time: "18:00", name: "Strength Foundations", trainer: "Jordan", booked: 16, cap: 18 },
    { time: "19:30", name: "Yoga Restore",      trainer: "Lena",    booked: 7,  cap: 16 },
  ];
  return (
    <div className="app-card">
      <div className="app-card-head">
        <div>
          <div className="app-card-title">Upcoming classes</div>
          <div className="app-card-sub">Today · auto-promoted from waitlist</div>
        </div>
        <button className="app-btn app-btn-ghost" style={{ padding: "4px 8px" }}>
          View schedule
          <DashIcon name="chevron-down" size={14}/>
        </button>
      </div>
      <div className="app-schedule">
        {today.map((c, i) => {
          const full = c.booked >= c.cap;
          return (
            <div key={i} className="app-schedule-row">
              <span className="app-schedule-time">{c.time}</span>
              <div>
                <div className="app-schedule-meta">{c.name}</div>
                <div className="app-schedule-meta-sub">with {c.trainer}</div>
              </div>
              <div className={"app-capacity" + (full ? " is-full" : "")}>
                <div className="app-capacity-bar">
                  <div className="app-capacity-fill" style={{ width: ((c.booked / c.cap) * 100) + "%" }}/>
                </div>
                <span className="app-capacity-count">
                  {c.booked} / {c.cap}{full ? " · waitlist" : ""}
                </span>
              </div>
            </div>
          );
        })}
      </div>
    </div>
  );
}

window.UpcomingClasses = UpcomingClasses;
