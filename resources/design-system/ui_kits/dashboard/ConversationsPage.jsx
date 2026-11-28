/* global React, DashIcon */
const { useState: useStateConv } = React;

function ConversationsPage() {
  const channelIcon = { email: "inbox", sms: "message-circle", push: "bell", inapp: "message-circle" };
  const channelCls  = { email: "is-email", sms: "is-sms", push: "is-push", inapp: "" };

  const threads = [
    { id: 1, name: "Olivia Bennett",  who: "OB", channel: "email", unread: 2, time: "07:48", tag: ["VIP"],
      preview: "Thanks for sorting the locker, can I move my Sunday class booking to Saturday next week? Hoping to keep my streak going." },
    { id: 2, name: "Marcus Liu",      who: "ML", channel: "sms",   unread: 0, time: "07:32", tag: ["billing"],
      preview: "Hi — my direct debit failed yesterday. I've moved the funds across, can you retry now?" },
    { id: 3, name: "Priya Shah",      who: "PS", channel: "push",  unread: 1, time: "06:54", tag: ["at-risk"],
      preview: "Hey, been away two weeks for work. Will be back Monday. Don't cancel my plan!" },
    { id: 4, name: "Tomás Álvarez",   who: "TA", channel: "email", unread: 0, time: "Yesterday", tag: [],
      preview: "Quick one — do you have any 1:1 trainers free on Thursdays? Looking for someone to spot deadlifts." },
    { id: 5, name: "Hannah Webb",     who: "HW", channel: "sms",   unread: 0, time: "Yesterday", tag: [],
      preview: "Got the welcome email, thanks! Just checking I'm signed up for Spin tomorrow 09:30." },
    { id: 6, name: "Yusuf Demir",     who: "YD", channel: "email", unread: 0, time: "Yesterday", tag: ["billing"],
      preview: "Confirmed cancellation. Sad to leave — best gym I've been part of. Will be back when I move back from Berlin." },
    { id: 7, name: "Sofia Romano",    who: "SR", channel: "push",  unread: 0, time: "Mon", tag: ["VIP"],
      preview: "Loved the strength foundations class. Jordan is brilliant. Can we get a Friday slot added?" },
    { id: 8, name: "Jamal King",      who: "JK", channel: "email", unread: 0, time: "Mon", tag: [],
      preview: "Trial member — really enjoying it so far. What's the best plan if I'm coming 3x a week?" },
    { id: 9, name: "Lena Park",       who: "LP", channel: "sms",   unread: 0, time: "Sun", tag: [],
      preview: "Forgot my PIN. Can you reset it? Don't have my QR code on me either." },
    { id:10, name: "Daniel Okafor",   who: "DO", channel: "email", unread: 0, time: "Sat", tag: [],
      preview: "Quarterly InBody booked for 28th — confirming I'll be there at 10am." },
  ];

  const [activeId, setActiveId] = useStateConv(1);
  const [folder, setFolder]     = useStateConv("inbox");
  const [composerTab, setComposerTab] = useStateConv("reply");

  const active = threads.find(t => t.id === activeId);

  // Static example conversation for the active thread
  const conv = activeId === 1 ? [
    { day: "Yesterday" },
    { sys: "Olivia tagged as VIP after 18-month milestone" },
    { from: "them", at: "16:42", body: "Hi! I left my water bottle in locker 14 on Sunday — did anyone hand it in?" },
    { from: "me",   at: "16:48", body: "Hey Olivia — yes! Front desk has it. We'll keep it for you, pop by any time this week.", read: true },
    { from: "them", at: "16:51", body: "Lifesaver, thank you 🙏 also wanted to ask…" },
    { day: "Today" },
    { from: "them", at: "07:43", body: "Thanks for sorting the locker, can I move my Sunday class booking to Saturday next week?" },
    { from: "them", at: "07:48", body: "Hoping to keep my streak going!" },
  ] : [
    { day: "Today" },
    { from: "them", at: "07:32", body: active && active.preview },
  ];

  return (
    <div className="app-inbox">
      {/* Left rail — channels & segments */}
      <aside className="app-inbox-pane">
        <div className="app-rail-head">Inbox</div>
        {[
          { id: "inbox",     l: "All conversations", c: 142, icon: "inbox" },
          { id: "unread",    l: "Unread",            c: 17,  icon: "bell" },
          { id: "mine",      l: "Assigned to me",    c: 8,   icon: "users" },
          { id: "mentions",  l: "Mentions",          c: 3,   icon: "message-circle" },
        ].map(r => (
          <div key={r.id}
            className={"app-rail-item" + (folder === r.id ? " is-active" : "")}
            onClick={() => setFolder(r.id)}>
            <DashIcon name={r.icon}/> {r.l}
            <span className="app-rail-count">{r.c}</span>
          </div>
        ))}

        <div className="app-rail-divider"/>
        <div className="app-rail-head">Channels</div>
        {[
          { id: "email", l: "Email",       c: 76, icon: "inbox" },
          { id: "sms",   l: "SMS",         c: 42, icon: "message-circle" },
          { id: "push",  l: "Push & app",  c: 24, icon: "bell" },
        ].map(r => (
          <div key={r.id} className="app-rail-item" onClick={() => setFolder(r.id)}>
            <DashIcon name={r.icon}/> {r.l}
            <span className="app-rail-count">{r.c}</span>
          </div>
        ))}

        <div className="app-rail-divider"/>
        <div className="app-rail-head">Tags</div>
        {[
          { id: "billing", l: "Billing",  c: 9 },
          { id: "vip",     l: "VIP",      c: 14 },
          { id: "risk",    l: "At-risk",  c: 6 },
        ].map(r => (
          <div key={r.id} className="app-rail-item" onClick={() => setFolder(r.id)}>
            <span style={{width:8,height:8,borderRadius:999,background: r.id==="billing"?"#f59e0b":r.id==="vip"?"#7c3aed":"#ef4444"}}/>
            {r.l}
            <span className="app-rail-count">{r.c}</span>
          </div>
        ))}

        <div style={{ marginTop: "auto", padding: 14 }}>
          <button className="app-btn app-btn-primary" style={{ width: "100%", justifyContent: "center" }}>
            <DashIcon name="plus" size={14}/> Start conversation
          </button>
        </div>
      </aside>

      {/* Middle pane — thread list */}
      <section className="app-inbox-pane">
        <div className="app-thread-head">
          <div className="app-thread-search">
            <DashIcon name="search" size={14}/>
            <input placeholder="Search threads, names, content…"/>
          </div>
          <button className="app-btn app-btn-ghost" style={{ padding: 6 }}>
            <DashIcon name="filter" size={14}/>
          </button>
        </div>
        <div className="app-thread-list">
          {threads.map(t => (
            <div key={t.id}
              className={"app-thread" + (t.id === activeId ? " is-active" : "") + (t.unread > 0 ? " is-unread" : "")}
              onClick={() => setActiveId(t.id)}>
              <div className="app-thread-avatar">
                {t.who}
                <span className={"app-thread-channel " + channelCls[t.channel]}>
                  <DashIcon name={channelIcon[t.channel]} size={9}/>
                </span>
              </div>
              <div className="app-thread-body">
                <div className="app-thread-row">
                  <span className="app-thread-name">{t.name}</span>
                  <span className="app-thread-time">{t.time}</span>
                </div>
                <div className="app-thread-preview">{t.preview}</div>
                {t.tag.length > 0 && (
                  <div className="app-thread-tags">
                    {t.tag.map(tag => (
                      <span key={tag} className={"app-thread-tag" + (
                        tag === "VIP" ? " is-vip" : tag === "billing" ? " is-billing" : tag === "at-risk" ? " is-risk" : ""
                      )}>{tag}</span>
                    ))}
                  </div>
                )}
              </div>
              <div className="app-thread-meta">
                {t.unread > 0 && <span className="app-thread-badge">{t.unread}</span>}
              </div>
            </div>
          ))}
        </div>
      </section>

      {/* Right pane — open conversation */}
      <section className="app-inbox-pane">
        <div className="app-conv-head">
          <div className="app-member-avatar" style={{ width: 44, height: 44, fontSize: 13 }}>
            {active.who}
          </div>
          <div>
            <div className="app-conv-name">{active.name}</div>
            <div className="app-conv-meta">
              <span>Premium · member since Mar 2023</span>
              <span className="app-conv-meta-dot"/>
              <span style={{ color: "#059669", fontWeight: 700 }}>● In gym now</span>
              <span className="app-conv-meta-dot"/>
              <span>{active.channel.toUpperCase()}</span>
            </div>
          </div>
          <div className="app-conv-actions">
            <button className="app-btn app-btn-secondary"><DashIcon name="fingerprint" size={14}/>Profile</button>
            <button className="app-btn app-btn-secondary" style={{ padding: 8 }}><DashIcon name="circle-check" size={14}/></button>
            <button className="app-btn app-btn-secondary" style={{ padding: 8 }}><DashIcon name="more-horizontal" size={14}/></button>
          </div>
        </div>

        <div className="app-conv-body">
          {conv.map((m, i) => {
            if (m.day) return <div key={i} className="app-conv-day">{m.day}</div>;
            if (m.sys) return (
              <div key={i} className="app-conv-system">
                <DashIcon name="circle-check" size={12}/> {m.sys}
              </div>
            );
            return (
              <div key={i} className={"app-conv-msg " + (m.from === "me" ? "is-me" : "is-them")}>
                <div className="app-conv-bubble">{m.body}</div>
                <div className="app-conv-msg-meta">
                  {m.at}
                  {m.from === "me" && m.read && <><DashIcon name="circle-check" size={10}/> Read</>}
                </div>
              </div>
            );
          })}
        </div>

        <div className="app-composer">
          <div className="app-composer-tabs">
            {[
              { id: "reply", l: "Reply",         icon: "message-circle" },
              { id: "note",  l: "Internal note", icon: "receipt" },
              { id: "task",  l: "Create task",   icon: "circle-check" },
            ].map(t => (
              <button key={t.id}
                className={"app-composer-tab" + (composerTab === t.id ? " is-active" : "")}
                onClick={() => setComposerTab(t.id)}>
                <DashIcon name={t.icon} size={12}/> {t.l}
              </button>
            ))}
          </div>
          <div className="app-composer-area">
            <textarea className="app-composer-input"
                      placeholder={composerTab === "note" ? "Internal note — visible to staff only…" : "Reply to " + active.name + "…"}
                      defaultValue={composerTab === "reply" ? "Hi Olivia — yes, totally fine. I've moved your Sunday Spin to Saturday 09:30 — let us know if a different slot works better." : ""}>
            </textarea>
            <div className="app-composer-foot">
              <div className="app-composer-tools">
                <button className="app-composer-tool" title="Attach"><DashIcon name="download" size={14}/></button>
                <button className="app-composer-tool" title="Template"><DashIcon name="receipt" size={14}/></button>
                <button className="app-composer-tool" title="Schedule"><DashIcon name="calendar" size={14}/></button>
                <button className="app-composer-tool" title="Emoji">😊</button>
              </div>
              <div className="app-composer-actions">
                <span className="app-composer-hint">⌘↩ to send · channel: <strong style={{ color: "#374151" }}>{active.channel === "email" ? "Email" : active.channel === "sms" ? "SMS" : "Push"}</strong></span>
                <button className="app-btn app-btn-secondary"><DashIcon name="clock" size={14}/>Schedule</button>
                <button className="app-btn app-btn-primary">
                  Send <DashIcon name="arrow-up-right" size={14}/>
                </button>
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>
  );
}

window.ConversationsPage = ConversationsPage;
