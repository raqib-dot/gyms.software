/* global React, Icon */

function FinalCTA() {
  return (
    <section className="mk-section" id="trial">
      <div className="mk-container">
        <div className="mk-final-card">
          <span className="mk-eyebrow">14-day free trial</span>
          <h2 className="mk-h2">Stop bolting on tools. <span className="mk-gradient">Start running the business.</span></h2>
          <p>
            Move your member list across in minutes. Keep your billing connection. The whole gym, in one screen,
            from your first sign-in.
          </p>
          <a href="#start" className="mk-btn mk-btn-primary" style={{ minHeight: 56, padding: "0 26px", fontSize: 16 }}>
            Start 14-day trial
            <Icon name="arrow-right" size={18} />
          </a>
        </div>
      </div>
    </section>
  );
}

function Footer() {
  const cols = [
    { h: "Product", items: ["Member CRM", "Class booking", "Kiosk", "POS", "Reporting"] },
    { h: "Solutions", items: ["Independent gyms", "Boutique studios", "Multi-location", "Strength & conditioning"] },
    { h: "Resources", items: ["Help centre", "Customer stories", "Pricing", "Status"] },
    { h: "Company", items: ["About", "Careers", "Contact", "Legal"] },
  ];
  return (
    <footer className="mk-footer">
      <div className="mk-container">
        <div className="mk-footer-grid">
          <div>
            <img src="../../assets/logo/gymsoftware-logo.png" alt="gyms.software" style={{ height: 36 }} />
            <p style={{ marginTop: 14, color: "var(--gs-muted)", fontSize: 14, lineHeight: 1.55, maxWidth: 320 }}>
              The all-in-one gym platform — built for owners who'd rather run the gym than the software.
            </p>
          </div>
          {cols.map(c => (
            <div key={c.h} className="mk-footer-col">
              <h4>{c.h}</h4>
              <ul>{c.items.map(it => <li key={it}><a href={"#" + it.toLowerCase().replace(/\s+/g, "-")}>{it}</a></li>)}</ul>
            </div>
          ))}
        </div>
        <div className="mk-footer-bottom">
          <span>© {new Date().getFullYear()} gyms.software</span>
          <span>Made for serious gym operators · UK · EU · US</span>
        </div>
      </div>
    </footer>
  );
}

window.FinalCTA = FinalCTA;
window.Footer = Footer;
