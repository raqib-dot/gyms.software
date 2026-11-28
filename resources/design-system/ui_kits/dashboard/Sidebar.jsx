/* global React, DashIcon */

function Sidebar({ active = "Dashboard", onNavigate }) {
  const groups = [
    { title: "Main", items: [
      { id: "Dashboard",  icon: "layout-dashboard" },
      { id: "Monitoring station", icon: "activity" },
    ]},
    { title: "Members", items: [
      { id: "All members",  icon: "users" },
      { id: "Staff",        icon: "user-plus" },
    ]},
    { title: "Classes", items: [
      { id: "Classes",  icon: "dumbbell" },
      { id: "Trainers", icon: "users" },
      { id: "Schedule", icon: "calendar" },
    ]},
    { title: "Finance", items: [
      { id: "Plans",     icon: "receipt" },
      { id: "Payments",  icon: "credit-card", badge: "7" },
    ]},
    { title: "Communication", items: [
      { id: "Conversations", icon: "message-circle" },
      { id: "Campaigns",     icon: "megaphone" },
      { id: "Automations",   icon: "zap" },
      { id: "Templates",     icon: "receipt" },
      { id: "Push",          icon: "bell" },
    ]},
    { title: "Reports", items: [
      { id: "Revenue",    icon: "trending-up" },
      { id: "Attendance", icon: "bar-chart-3" },
    ]},
    { title: "Settings", items: [
      { id: "Hardware shop", icon: "qr-code" },
      { id: "Orders",        icon: "receipt" },
      { id: "Settings",      icon: "settings" },
    ]},
  ];

  return (
    <aside className="app-sidebar" aria-label="primary">
      <div className="app-brand">
        <div className="app-brand-badge">
          <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software" />
        </div>
        <div>
          <div className="app-brand-tagline">Gyms Software</div>
          <div className="app-brand-name">Iron Paradise</div>
        </div>
      </div>

      <nav className="app-nav">
        {groups.map(g => (
          <div key={g.title} className="app-nav-section">
            <h5>{g.title}</h5>
            {g.items.map(it => (
              <a key={it.id} href="#" className={"app-nav-link" + (active === it.id ? " is-active" : "")}
                 onClick={(e) => { e.preventDefault(); onNavigate && onNavigate(it.id); }}>
                <DashIcon name={it.icon} />
                <span>{it.id}</span>
                {it.badge && <span className="app-badge">{it.badge}</span>}
              </a>
            ))}
          </div>
        ))}
      </nav>
    </aside>
  );
}

window.Sidebar = Sidebar;
