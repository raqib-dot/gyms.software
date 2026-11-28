/* global React, Icon */

function TouchpointsSection() {
  const points = [
    { icon: "fingerprint",   h: "Wall-mounted kiosk",  p: "Tablet at the front desk — members tap in with fingerprint, PIN, or QR. Guest walk-ins register themselves." },
    { icon: "users",         h: "Member CRM",          p: "Every interaction in one timeline. Plans, payments, classes, support tickets, and check-ins." },
    { icon: "calendar",      h: "Class schedule",      p: "Drag-to-build weekly calendar. Capacity, waitlists, and trainer payroll all derived." },
    { icon: "credit-card",   h: "Direct-debit billing", p: "GoCardless and Stripe Connect, with automatic retries on failed runs." },
  ];

  return (
    <section className="mk-section" id="solutions">
      <div className="mk-container">
        <div className="mk-touchpoints">
          <div className="mk-photo-card">
            <img src="../../assets/imagery/trainer-coaching-1.webp" alt="Trainer coaching a member" />
            <div className="mk-photo-stat">
              <div className="mk-photo-stat-head">
                <div className="mk-icon-tile"><Icon name="shield-check" /></div>
                <div>
                  <div style={{ fontWeight: 800, fontSize: 13 }}>Retention up</div>
                  <div style={{ fontSize: 11, opacity: 0.7 }}>after 90 days</div>
                </div>
              </div>
              <div className="mk-photo-stat-value">+18%</div>
              <div className="mk-photo-stat-label">vs gyms switching from generic booking tools</div>
            </div>
          </div>

          <div className="mk-touchpoints-copy">
            <span className="mk-eyebrow">Touchpoints</span>
            <h2 className="mk-h2">Every surface, <span className="mk-gradient">one source of truth.</span></h2>
            <p style={{ marginTop: 22, color: "var(--gs-muted)", fontSize: 18, lineHeight: 1.6 }}>
              Members, staff, and trainers touch four different surfaces. They all read and write to the same record.
              No middle-of-the-month exports. No reconciling spreadsheets at year end.
            </p>

            <div className="mk-touchpoint-list">
              {points.map((p, i) => (
                <div key={i} className="mk-touchpoint-item">
                  <div className="mk-touchpoint-icon"><Icon name={p.icon} /></div>
                  <div>
                    <h3>{p.h}</h3>
                    <p>{p.p}</p>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}

window.TouchpointsSection = TouchpointsSection;
