/* global React, DashIcon */
const { useState: useStateSms, useMemo: useMemoSms } = React;

function SmsPage() {
  const [audience, setAudience] = useStateSms("at-risk");
  const [body, setBody] = useStateSms("Hey {{first_name}} — we noticed it's been a few weeks. Your spot is still here. Tap to book your next class: {{book_url}}");
  const [scheduled, setScheduled] = useStateSms(false);

  const audiences = {
    "at-risk":   { count: 37,   l: "At-risk members (no check-in 14d+)" },
    "trial":     { count: 17,   l: "Members on trial (week 1–14)" },
    "all":       { count: 2391, l: "All active members" },
    "off-peak":  { count: 137,  l: "Off-peak plan members" },
    "founding":  { count: 84,   l: "Founding plan members" },
  };

  // Approx GSM-7 char count and segments (160 single, 153 per concat segment)
  const expanded = body
    .replace("{{first_name}}", "Olivia")
    .replace("{{book_url}}", "iron.gym/b/9k2");
  const chars = expanded.length;
  const segments = chars === 0 ? 1 : (chars <= 160 ? 1 : Math.ceil(chars / 153));

  const audCount = audiences[audience].count;
  const costPerSeg = 0.04;
  const totalCost = (audCount * segments * costPerSeg).toFixed(2);

  return (
    <div className="app-sms-split">
      {/* Left — composer */}
      <div className="app-card" style={{ padding: 22 }}>
        <div className="app-card-head" style={{ marginBottom: 18 }}>
          <div>
            <div className="app-card-title">Send SMS</div>
            <div className="app-card-sub">One-off broadcast to a member segment</div>
          </div>
        </div>

        <div className="app-sms-form">
          <div className="app-sms-row">
            <label className="app-sms-label">Audience</label>
            <select className="app-sms-input" value={audience} onChange={(e) => setAudience(e.target.value)}>
              {Object.keys(audiences).map(k => (
                <option key={k} value={k}>{audiences[k].l} — {audiences[k].count.toLocaleString()}</option>
              ))}
            </select>
          </div>

          <div className="app-sms-row">
            <label className="app-sms-label">Sender ID</label>
            <input className="app-sms-input" defaultValue="IronParadise" maxLength={11}/>
            <span style={{ fontSize: 11.5, color: "#6b7280", fontWeight: 600 }}>
              Max 11 chars · uppercase + lowercase, no spaces
            </span>
          </div>

          <div className="app-sms-row">
            <label className="app-sms-label">Message</label>
            <textarea className="app-sms-input app-sms-textarea" value={body} onChange={(e) => setBody(e.target.value)}/>
            <div className="app-sms-counter">
              <div className="app-sms-tokens">
                <span style={{ color: "#6b7280", fontWeight: 700, marginRight: 4 }}>Insert</span>
                <button type="button" className="app-sms-token" onClick={() => setBody(body + "{{first_name}}")}>{`{{first_name}}`}</button>
                <button type="button" className="app-sms-token" onClick={() => setBody(body + "{{plan}}")}>{`{{plan}}`}</button>
                <button type="button" className="app-sms-token" onClick={() => setBody(body + "{{book_url}}")}>{`{{book_url}}`}</button>
                <button type="button" className="app-sms-token" onClick={() => setBody(body + "{{trainer_name}}")}>{`{{trainer_name}}`}</button>
              </div>
              <div style={{ display: "flex", gap: 10, alignItems: "center" }}>
                <span><strong>{chars}</strong> / {segments * (chars <= 160 ? 160 : 153)} chars</span>
                <span className="app-sms-segments">{segments} segment{segments > 1 ? "s" : ""}</span>
              </div>
            </div>
          </div>

          <div className="app-sms-meta">
            <div>
              <div className="app-sms-meta-v">{audCount.toLocaleString()}</div>
              <div className="app-sms-meta-l">Recipients</div>
            </div>
            <div>
              <div className="app-sms-meta-v">{(audCount * segments).toLocaleString()}</div>
              <div className="app-sms-meta-l">Total segments</div>
            </div>
            <div>
              <div className="app-sms-meta-v">£{totalCost}</div>
              <div className="app-sms-meta-l">Est. cost</div>
            </div>
          </div>

          <div className="app-sms-row">
            <label className="app-sms-label">Send timing</label>
            <div style={{ display: "flex", gap: 10 }}>
              <button type="button" className={"app-chip" + (!scheduled ? " is-active" : "")} onClick={() => setScheduled(false)}>
                <DashIcon name="zap" size={12}/> Send now
              </button>
              <button type="button" className={"app-chip" + (scheduled ? " is-active" : "")} onClick={() => setScheduled(true)}>
                <DashIcon name="clock" size={12}/> Schedule
              </button>
            </div>
            {scheduled && (
              <input className="app-sms-input" type="datetime-local" defaultValue="2026-05-20T09:00"/>
            )}
          </div>

          <div style={{ display: "flex", justifyContent: "space-between", gap: 10, paddingTop: 14, borderTop: "1px solid #f3f4f6" }}>
            <button className="app-btn app-btn-ghost">
              <DashIcon name="receipt" size={14}/> Save as template
            </button>
            <div style={{ display: "flex", gap: 8 }}>
              <button className="app-btn app-btn-secondary">
                <DashIcon name="message-circle" size={14}/> Send test to me
              </button>
              <button className="app-btn app-btn-primary">
                {scheduled ? "Schedule" : "Send"} to {audCount.toLocaleString()}
                <DashIcon name="arrow-up-right" size={14}/>
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* Right — live preview */}
      <div className="app-sms-preview">
        <div className="app-phone">
          <div className="app-phone-screen">
            <div className="app-phone-notch"/>
            <div className="app-phone-header">
              <div className="app-phone-header-avatar">IP</div>
              <div className="app-phone-header-name">IronParadise</div>
            </div>
            <div className="app-phone-msgs">
              <div className="app-phone-msg-time">Today · 09:00</div>
              <div className="app-phone-msg is-them">{expanded}</div>
            </div>
          </div>
        </div>

        <div className="app-card" style={{ padding: 18 }}>
          <div className="app-card-title">Compliance</div>
          <ul style={{ listStyle: "none", display: "flex", flexDirection: "column", gap: 8, marginTop: 12 }}>
            {[
              "All recipients have opted in to SMS",
              "Sender ID registered with the carrier",
              "Includes opt-out path (\"STOP\" to unsubscribe)",
              "Quiet hours respected (08:00–21:00 local)",
            ].map((t, i) => (
              <li key={i} style={{ display: "flex", alignItems: "flex-start", gap: 8, fontSize: 13, color: "#374151", lineHeight: 1.4 }}>
                <DashIcon name="circle-check" size={14}/> {t}
              </li>
            ))}
          </ul>
        </div>
      </div>
    </div>
  );
}

window.SmsPage = SmsPage;
