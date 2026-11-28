/* global React, KioskIcon */

function SignInGrid({ onPath }) {
  const tiles = [
    { id: "fingerprint", icon: "fingerprint", label: "Fingerprint", sub: "Fastest sign-in",  primary: true  },
    { id: "qr",          icon: "qr-code",     label: "Member QR",   sub: "Scan your code",   primary: false },
    { id: "pin",         icon: "keypad",      label: "PIN",         sub: "4-digit member PIN", primary: false },
    { id: "guest",       icon: "user-plus",   label: "Register",    sub: "Sign up here", primary: false },
  ];
  return (
    <div className="kiosk-body">
      <h1 className="kiosk-title">Welcome to Iron Paradise.</h1>
      <p className="kiosk-subtitle">Place your finger on the reader to sign in. New here? Tap Register.</p>
      <div className="kiosk-grid">
        {tiles.map(t => (
          <button key={t.id} className={"kiosk-tile" + (t.primary ? " is-primary" : "")} onClick={() => onPath(t.id)}>
            <KioskIcon name={t.icon} size={68} />
            <div>
              {t.label}
              <div className="kiosk-tile-sub" style={{ marginTop: 4 }}>{t.sub}</div>
            </div>
          </button>
        ))}
      </div>
    </div>
  );
}

window.SignInGrid = SignInGrid;
