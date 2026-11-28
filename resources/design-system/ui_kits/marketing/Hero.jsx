/* global React, Icon */

function Hero() {
  return (
    <section className="mk-hero" id="top">
      <div className="mk-container">
        <div className="mk-hero-grid">
          <div className="mk-hero-copy">
            <span className="mk-eyebrow">The all-in-one gym platform</span>
            <h1 className="mk-h1">
              Run the entire gym from{" "}
              <span className="mk-gradient">one screen.</span>
            </h1>
            <p className="mk-lede">
              Fingerprint check-in, direct-debit billing, self-service kiosk registration,
              class scheduling, and live owner reporting — one platform, built for serious gym operators.
            </p>
            <div className="mk-hero-actions">
              <a href="#trial" className="mk-btn mk-btn-primary">
                Start 14-day trial
                <Icon name="arrow-right" size={16} />
              </a>
              <a href="#demo" className="mk-btn mk-btn-secondary">See it live</a>
            </div>
            <div className="mk-trust">
              <div className="mk-avatars">
                {["IP","FC","BX","RG"].map((s,i) => <div key={i} className="mk-avatar">{s}</div>)}
              </div>
              <span>Trusted by 800+ gyms across the UK, EU, and US</span>
            </div>
          </div>
          <div className="mk-device-wrap">
            <div className="mk-laptop">
              <div className="mk-laptop-bar">
                <div className="mk-dots"><span/><span/><span/></div>
                <span>gyms.software/dashboard</span>
                <span style={{opacity: 0.6}}>Iron Paradise</span>
              </div>
              <div className="mk-laptop-screen">
                <img src="../../assets/screenshots/dashboard-hero.png" alt="Owner dashboard" />
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>
  );
}

window.Hero = Hero;
