/* global React, KioskIcon */
const { useState: useStatePin } = React;

function PinPad({ onSuccess }) {
  const [pin, setPin] = useStatePin("");
  const press = (v) => {
    if (v === "del") setPin(p => p.slice(0, -1));
    else if (v === "ok") { if (pin.length === 4) onSuccess(); }
    else if (pin.length < 4) {
      const next = pin + v;
      setPin(next);
      if (next.length === 4) setTimeout(onSuccess, 400);
    }
  };

  const keys = ["1","2","3","4","5","6","7","8","9","del","0","ok"];

  return (
    <div className="kiosk-body">
      <h1 className="kiosk-title">Enter your PIN.</h1>
      <p className="kiosk-subtitle">Four digits. We won't show them on screen.</p>
      <div className="kiosk-pin">
        <div className="kiosk-pin-dots">
          {[0,1,2,3].map(i => (
            <div key={i} className={"kiosk-pin-dot" + (pin.length > i ? " is-filled" : "")} />
          ))}
        </div>
        <div className="kiosk-pad">
          {keys.map(k => (
            <button key={k}
              className={"kiosk-pad-key" + (k === "del" || k === "ok" ? " is-action" : "") + (k === "ok" ? " is-primary" : "")}
              onClick={() => press(k)}>
              {k === "del" ? <KioskIcon name="backspace" size={28} strokeWidth={1.8}/> :
               k === "ok"  ? "Sign in" : k}
            </button>
          ))}
        </div>
      </div>
    </div>
  );
}

window.PinPad = PinPad;
