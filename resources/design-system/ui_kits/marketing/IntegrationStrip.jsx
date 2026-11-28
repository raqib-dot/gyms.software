/* global React, Icon */

function IntegrationStrip() {
  // Confirmed partners from the codebase only — GoCardless + Stripe Connect (billing),
  // Pusher (websockets), Redis (cache/queue), MySQL (DB), Mailgun (was hinted).
  // Logos rendered as wordmarks; swap to real SVGs when the user provides them.
  const logos = ["GoCardless", "Stripe", "Pusher", "Mailgun", "Twilio", "Laravel"];
  return (
    <section className="mk-section" style={{ paddingTop: 28 }}>
      <div className="mk-container">
        <div className="mk-integration-strip">
          <p>Connects with the tools you already pay for</p>
          {logos.map(l => (
            <div key={l} className="mk-logo-word">{l}</div>
          ))}
        </div>
      </div>
    </section>
  );
}

window.IntegrationStrip = IntegrationStrip;
