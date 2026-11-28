/* global React, DashIcon */
const { useState: useStateTpl } = React;

function TemplatesPage() {
  const [tab, setTab] = useStateTpl("all");
  const [channel, setChannel] = useStateTpl("all");

  const tpls = [
    { id:1,  name:"Welcome — Day 1",           channel:"email", category:"Onboarding", uses:412, lastEdit:"3 days ago",
      preview:"Welcome to {{gym_name}}, {{first_name}}. Your first session is on us — book any class this week." },
    { id:2,  name:"Class reminder — 2h before",channel:"sms",   category:"Bookings",   uses:1840, lastEdit:"Active",
      preview:"Reminder: your {{class_name}} class is at {{time}} with {{trainer_name}}. Tap to cancel: {{cancel_url}}" },
    { id:3,  name:"Failed direct debit",       channel:"email", category:"Billing",    uses:213, lastEdit:"1 wk ago",
      preview:"Hi {{first_name}}, your direct debit for £{{amount}} failed. No action needed — we'll retry on {{retry_date}}." },
    { id:4,  name:"Reactivation — 14 days",    channel:"sms",   category:"Retention",  uses:142, lastEdit:"Active",
      preview:"Hey {{first_name}} — it's been a few weeks. Your spot's still here. Book a class: {{book_url}}" },
    { id:5,  name:"Birthday — guest pass",     channel:"email", category:"Loyalty",    uses:84, lastEdit:"2 wks ago",
      preview:"Happy birthday, {{first_name}}! Here's a guest pass on us — bring a friend any day this month." },
    { id:6,  name:"Waitlist promoted",         channel:"push",  category:"Bookings",   uses:412, lastEdit:"Active",
      preview:"You're in — a spot opened up in {{class_name}} at {{time}}. We've added you automatically." },
    { id:7,  name:"Plan renewal — 7 days",     channel:"email", category:"Billing",    uses:48, lastEdit:"Active",
      preview:"{{first_name}}, your {{plan_name}} renews on {{renewal_date}} for £{{amount}}. Nothing to do unless you'd like to change." },
    { id:8,  name:"Trial ending — Day 12",     channel:"email", category:"Onboarding", uses:38, lastEdit:"4 days ago",
      preview:"Your trial ends in 2 days. Pick a plan that suits you: {{plans_url}}" },
    { id:9,  name:"PIN reset",                 channel:"sms",   category:"Account",    uses:96, lastEdit:"1 wk ago",
      preview:"Your new check-in PIN is {{pin}}. Don't share it. Reply HELP if this wasn't you." },
    { id:10, name:"New class added",           channel:"push",  category:"Bookings",   uses:212, lastEdit:"2 days ago",
      preview:"New {{class_name}} added — {{day}} at {{time}} with {{trainer_name}}. Tap to book." },
    { id:11, name:"Referral thank-you",        channel:"email", category:"Loyalty",    uses:27, lastEdit:"3 wks ago",
      preview:"Thanks for sending {{referred_name}} our way. We've added a £20 credit to your account." },
    { id:12, name:"Feedback after class",      channel:"push",  category:"Retention",  uses:614, lastEdit:"Active",
      preview:"How was {{class_name}} with {{trainer_name}}? Tap to rate — one tap, anonymous." },
  ];

  const tabs = [
    { id: "all",         l: "All templates", c: tpls.length },
    { id: "Onboarding",  l: "Onboarding",    c: tpls.filter(t => t.category === "Onboarding").length },
    { id: "Bookings",    l: "Bookings",      c: tpls.filter(t => t.category === "Bookings").length },
    { id: "Billing",     l: "Billing",       c: tpls.filter(t => t.category === "Billing").length },
    { id: "Retention",   l: "Retention",     c: tpls.filter(t => t.category === "Retention").length },
    { id: "Loyalty",     l: "Loyalty",       c: tpls.filter(t => t.category === "Loyalty").length },
    { id: "Account",     l: "Account",       c: tpls.filter(t => t.category === "Account").length },
  ];
  const chans = [
    { id: "all",   l: "All channels" },
    { id: "email", l: "Email" },
    { id: "sms",   l: "SMS" },
    { id: "push",  l: "Push" },
  ];
  const filtered = tpls.filter(t =>
    (tab === "all" || t.category === tab) &&
    (channel === "all" || t.channel === channel)
  );
  const channelCls = { email: "", sms: "is-sms", push: "is-push" };

  return (
    <>
      <div className="app-metric-grid" style={{ marginBottom: 16 }}>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Active templates</span>
            <div className="app-metric-icon"><DashIcon name="receipt" size={16}/></div>
          </div>
          <div className="app-metric-value">{tpls.length}</div>
          <span className="app-metric-delta">Across 4 channels</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Sends this month</span>
            <div className="app-metric-icon"><DashIcon name="inbox" size={16}/></div>
          </div>
          <div className="app-metric-value">{tpls.reduce((a,b) => a + b.uses, 0).toLocaleString()}</div>
          <span className="app-metric-delta app-delta-up">↗ +18% MoM</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Always-on</span>
            <div className="app-metric-icon"><DashIcon name="zap" size={16}/></div>
          </div>
          <div className="app-metric-value">{tpls.filter(t => t.lastEdit === "Active").length}</div>
          <span className="app-metric-delta">Triggered automations</span>
        </div>
        <div className="app-metric">
          <div className="app-metric-head">
            <span className="app-metric-label">Most-used</span>
            <div className="app-metric-icon"><DashIcon name="trending-up" size={16}/></div>
          </div>
          <div className="app-metric-value" style={{ fontSize: 17, lineHeight: 1.2 }}>Class reminder<br/><span style={{ fontSize: 12, color: "#6b7280", fontWeight: 700 }}>1,840 sends · 2h before</span></div>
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
          <input placeholder="Search templates, categories, content…"/>
        </div>
        <button className="app-btn app-btn-secondary"><DashIcon name="download" size={14}/>Import</button>
        <button className="app-btn app-btn-primary"><DashIcon name="plus" size={14}/>New template</button>
      </div>

      <div className="app-campaign-grid">
        {filtered.map(t => (
          <div key={t.id} className="app-campaign">
            <div className="app-campaign-top">
              <span className={"app-campaign-channel " + (channelCls[t.channel] || "")}>
                <DashIcon name={t.channel === "sms" ? "message-circle" : t.channel === "push" ? "bell" : "inbox"} size={12}/>
                {t.channel}
              </span>
              <span className={"app-campaign-pill " + (t.lastEdit === "Active" ? "is-sent" : "is-draft")}>
                {t.lastEdit === "Active" ? "● Live" : t.category}
              </span>
            </div>
            <div>
              <div className="app-campaign-name">{t.name}</div>
              <div className="app-campaign-meta">{t.preview}</div>
            </div>
            <div className="app-campaign-stats">
              <div>
                <div className="app-campaign-stat-v">{t.uses.toLocaleString()}</div>
                <div className="app-campaign-stat-l">Sends</div>
              </div>
              <div>
                <div className="app-campaign-stat-v">{t.category}</div>
                <div className="app-campaign-stat-l">Category</div>
              </div>
              <div>
                <div className="app-campaign-stat-v" style={{ fontSize: 13 }}>{t.lastEdit}</div>
                <div className="app-campaign-stat-l">Last edit</div>
              </div>
            </div>
            <div className="app-campaign-foot">
              <span><DashIcon name="settings" size={12}/> Duplicate · Edit</span>
              <span style={{ display:"inline-flex", alignItems:"center", gap:4, color: "#1d4ed8", fontWeight: 700 }}>
                Open <DashIcon name="arrow-up-right" size={12}/>
              </span>
            </div>
          </div>
        ))}
      </div>
    </>
  );
}

window.TemplatesPage = TemplatesPage;
