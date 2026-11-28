/* global React, DashIcon */

function Topbar() {
  return (
    <header className="app-topbar">
      <div className="app-search">
        <DashIcon name="search" size={16} />
        <span>Search members, classes, plans…</span>
        <span style={{ marginLeft: "auto", padding: "2px 6px", border: "1px solid #e5e7eb", borderRadius: 4, fontSize: 11, color: "#9ca3af" }}>⌘K</span>
      </div>
      <div className="app-topbar-actions">
        <button className="app-icon-btn" title="Locale"><DashIcon name="globe" /></button>
        <button className="app-icon-btn" title="Notifications">
          <DashIcon name="bell" />
          <span className="app-dot"/>
        </button>
        <div className="app-avatar">OA</div>
      </div>
    </header>
  );
}

window.Topbar = Topbar;
