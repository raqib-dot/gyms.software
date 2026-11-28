/* global React, Icon */

function OutcomesStrip() {
  const items = [
    { icon: "fingerprint", h: "Three-second check-in", p: "Fingerprint, PIN, or QR. Members never queue at the desk." },
    { icon: "credit-card", h: "Recovers failed payments", p: "GoCardless retries, dunning, and Stripe — all automatic." },
    { icon: "calendar", h: "Classes that fill themselves", p: "Waitlists, reminders, and no-show fees baked in." },
    { icon: "trending-up", h: "Live owner reporting", p: "Revenue, attendance, and risk — refreshed every minute." },
  ];
  return (
    <section className="mk-section" style={{ paddingTop: 24 }}>
      <div className="mk-container">
        <div className="mk-outcome-bar">
          {items.map((it, i) => (
            <div key={i} className="mk-outcome">
              <div className="mk-icon-tile"><Icon name={it.icon} /></div>
              <div>
                <h3>{it.h}</h3>
                <p>{it.p}</p>
              </div>
            </div>
          ))}
        </div>
      </div>
    </section>
  );
}

window.OutcomesStrip = OutcomesStrip;
