/* global React, DashIcon */
const { useState: useStateQA } = React;

function TimeRangePicker({ value, onChange }) {
  const opts = [
    { v: "today",  l: "Today" },
    { v: "7d",     l: "7d" },
    { v: "30d",    l: "30d" },
    { v: "qtd",    l: "QTD" },
    { v: "ytd",    l: "YTD" },
  ];
  return (
    <div className="app-range" role="group" aria-label="Time range">
      {opts.map(o => (
        <button key={o.v}
          className={value === o.v ? "is-active" : ""}
          onClick={() => onChange(o.v)}>
          {o.l}
        </button>
      ))}
    </div>
  );
}

function QuickActions({ onAction }) {
  const items = [
    { id: "add-member",  icon: "user-plus",    title: "Add member",     sub: "PIN + plan in 30 sec", k: "N" },
    { id: "new-plan",    icon: "receipt",      title: "Create plan",    sub: "Pricing + frequency",   k: "P" },
    { id: "send-msg",    icon: "megaphone",    title: "Send message",   sub: "Email · SMS · push",    k: "M" },
    { id: "schedule",    icon: "calendar",     title: "Add class",      sub: "Weekly or one-off",     k: "C" },
  ];
  return (
    <div className="app-quick" role="toolbar" aria-label="Quick actions">
      {items.map(it => (
        <button key={it.id} className="app-quick-tile" onClick={() => onAction && onAction(it.id)}>
          <div className="app-quick-icon"><DashIcon name={it.icon} /></div>
          <div className="app-quick-body">
            <div className="app-quick-title">{it.title}</div>
            <div className="app-quick-sub">{it.sub}</div>
          </div>
          <span className="app-quick-shortcut">⌘{it.k}</span>
        </button>
      ))}
    </div>
  );
}

window.TimeRangePicker = TimeRangePicker;
window.QuickActions = QuickActions;
