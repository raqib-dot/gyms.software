/* global React, DashIcon */
const { useState: useStateCmp } = React;

function CampaignsPage() {
  const [tab, setTab] = useStateCmp("active");
  const [channel, setChannel] = useStateCmp("all");

  const all = [
    { id:1, name:"April retention nudge",     channel:"email", status:"sent",  sent:"3 Apr",  audience:"At-risk (37)",      sent_c:142,  opens:73, clicks:24, link:"View report" },
    { id:2, name:"Class waitlist auto-promote", channel:"sms",   status:"sent",  sent:"Daily",  audience:"Waitlisted (rolling)", sent_c:412, opens:412, clicks:137, link:"Always-on" },
    { id:3, name:"Founding member birthday",  channel:"email", status:"sched", sent:"Mon 09:00", audience:"Founding (84)",   sent_c:0,    opens:0,  clicks:0, link:"Edit" },
    { id:4, name:"New trial week 1",          channel:"email", status:"sent",  sent:"Always-on", audience:"Trial (17)",     sent_c:38,   opens:31, clicks:14, link:"Always-on" },
    { id:5, name:"Sunday morning offer",      channel:"push",  status:"draft", sent:"—",         audience:"All actives (2.4k)", sent_c:0, opens:0, clicks:0, link:"Edit" },
    { id:6, name:"Failed payment recovery 3", channel:"sms",   status:"sent",  sent:"Always-on", audience:"Failed DD",      sent_c:213,  opens:213, clicks:84, link:"Recovery flow" },
    { id:7, name:"Refer-a-friend Q2",         channel:"email", status:"sched", sent:"Fri 10:00", audience:"VIP (84)",       sent_c:0,    opens:0,  clicks:0, link:"Edit" },
    { id:8, name:"Off-peak fill-up Wed",      channel:"push",  status:"sent",  sent:"Wednesdays", audience:"Off-peak plan",  sent_c:137,  opens:108, clicks:42, link:"Recurring" },
    { id:9, name:"Renewal in 7 days",         channel:"email", status:"sent",  sent:"Always-on", audience:"Renewing",       sent_c:48,   opens:42, clicks:21, link:"Always-on" },
  ];

  const tabs = [
    { id:"active",  l:"Active",        c: all.filter(a => a.status === "sent").length },
    { id:"sched",   l:"Scheduled",     c: all.filter(a => a.status === "sched").length },
    { id:"draft",   l:"Drafts",        c: all.filter(a => a.status === "draft").length },
    { id:"all",     l:"All campaigns", c: all.length },
  ];
  const chans = [
    { id:"all",  l:"All channels" },
    { id:"email", l:"Email" },
    { id:"sms",   l:"SMS" },
    { id:"push",  l:"Push" },
  ];

  const filtered = all.filter(a =>
    (tab === "all" ||
     (tab === "active" && a.status === "sent") ||
     (tab === "sched"  && a.status === "sched") ||
     (tab === "draft"  && a.status === "draft"))
    && (channel === "all" || a.channel === channel)
  );

  const channelCls = { email: "", sms: "is-sms", push: "is-push" };
  const statusPill = (s) =>
    s === "sent"  ? <span className="app-campaign-pill is-sent">● Active</span> :
    s === "sched" ? <span className="app-campaign-pill is-sched">Scheduled</span> :
                    <span className="app-campaign-pill is-draft">Draft</span>;

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Live campaigns</span>
            <div className="app-metric-icon"><DashIcon name="megaphone" size={16}/></div>
          </div>
          <div className="app-metric-value">6</div>
          <span className="app-metric-delta app-delta-up">↗ 4 always-on · 2 scheduled</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Sends this week</span>
            <div className="app-metric-icon"><DashIcon name="inbox" size={16}/></div>
          </div>
          <div className="app-metric-value">1,408</div>
          <span className="app-metric-delta app-delta-up">↗ +12% vs last</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Avg open rate</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value">71%</div>
          <span className="app-metric-delta app-delta-up">↗ +3pts MoM</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Member opt-out</span>
            <div className="app-metric-icon"><DashIcon name="alert-circle" size={16}/></div>
          </div>
          <div className="app-metric-value">0.4%</div>
          <span className="app-metric-delta app-delta-up">↗ Well under industry 2%</span>
        </div>
      </div>

      <div className="app-segments">
        {tabs.map(t => (
          <button key={t.id}
            className={"app-chip" + (tab === t.id ? " is-active" : "")}
            onClick={() => setTab(t.id)}>
            {t.l}<span className="app-chip-count">{t.c}</span>
          </button>
        ))}
        <span style={{ marginLeft: "auto", display: "flex", gap: 8 }}>
          {chans.map(c => (
            <button key={c.id}
              className={"app-chip" + (channel === c.id ? " is-active" : "")}
              onClick={() => setChannel(c.id)}>
              {c.l}
            </button>
          ))}
        </span>
      </div>

      <div className="app-filter-bar" style={{ marginBottom: 16 }}>
        <div className="app-filter-search">
          <DashIcon name="search" size={14}/>
          <input placeholder="Search campaigns, audiences, templates…"/>
        </div>
        <a href="sms.html" className="app-btn app-btn-secondary"><DashIcon name="message-circle" size={14}/>Send SMS</a>
        <button className="app-btn app-btn-secondary"><DashIcon name="receipt" size={14}/>Templates</button>
        <button className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>New campaign</button>
      </div>

      <div className="app-campaign-grid">
        {filtered.map(c => {
          const sentRate = c.sent_c ? Math.round((c.opens / c.sent_c) * 100) : 0;
          const ctr = c.opens ? Math.round((c.clicks / c.opens) * 100) : 0;
          return (
            <div key={c.id} className="app-campaign">
              <div className="app-campaign-top">
                <span className={"app-campaign-channel " + (channelCls[c.channel] || "")}>
                  <DashIcon name={c.channel === "sms" ? "message-circle" : c.channel === "push" ? "bell" : "inbox"} size={12}/>
                  {c.channel}
                </span>
                {statusPill(c.status)}
              </div>
              <div>
                <div className="app-campaign-name">{c.name}</div>
                <div className="app-campaign-meta">{c.audience} · {c.sent}</div>
              </div>
              <div className="app-campaign-stats">
                <div>
                  <div className="app-campaign-stat-v">{c.sent_c.toLocaleString()}</div>
                  <div className="app-campaign-stat-l">Sent</div>
                </div>
                <div>
                  <div className="app-campaign-stat-v">{c.status === "sent" ? sentRate + "%" : "—"}</div>
                  <div className="app-campaign-stat-l">Opens</div>
                </div>
                <div>
                  <div className="app-campaign-stat-v">{c.status === "sent" ? ctr + "%" : "—"}</div>
                  <div className="app-campaign-stat-l">CTR</div>
                </div>
              </div>
              <div className="app-campaign-foot">
                <span>{c.link}</span>
                <span style={{ display:"inline-flex", alignItems:"center", gap:4, color: "#1d4ed8", fontWeight: 700 }}>
                  Open <DashIcon name="arrow-up-right" size={12}/>
                </span>
              </div>
            </div>
          );
        })}
      </div>
    </>
  );
}

window.CampaignsPage = CampaignsPage;
