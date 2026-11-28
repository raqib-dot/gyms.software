/* global React, KioskIcon */

function WelcomeBack({ onNext }) {
  return (
    <div className="kiosk-body">
      <div className="kiosk-welcome">
        <div className="kiosk-welcome-check">
          <KioskIcon name="check" size={84} strokeWidth={2.4}/>
        </div>
        <div className="kiosk-welcome-name">Welcome back, Olivia.</div>
        <div className="kiosk-welcome-plan">● Premium member · Checked in at 07:14</div>
        <button className="kiosk-back" onClick={onNext} style={{ marginTop: 14, padding: "16px 28px", fontSize: 15 }}>
          Tap to continue
        </button>
      </div>
    </div>
  );
}

const ratings = [
  { emoji: "😞", v: 1 },
  { emoji: "🙁", v: 2 },
  { emoji: "😐", v: 3 },
  { emoji: "🙂", v: 4 },
  { emoji: "😄", v: 5 },
];

function FeedbackPrompt({ onDone }) {
  const [chosen, setChosen] = React.useState(null);
  const pick = (v) => {
    setChosen(v);
    setTimeout(onDone, 800);
  };
  return (
    <div className="kiosk-body">
      <h1 className="kiosk-title">How was your session?</h1>
      <p className="kiosk-subtitle">One tap, anonymous. Helps the team improve the experience.</p>
      <div className="kiosk-feedback">
        <div className="kiosk-feedback-row">
          {ratings.map(r => (
            <button key={r.v}
              className={"kiosk-feedback-btn" + (chosen === r.v ? " is-chosen" : "")}
              onClick={() => pick(r.v)}>
              {r.emoji}
            </button>
          ))}
        </div>
        {chosen && <div style={{ color: "#22c55e", fontSize: 16, fontWeight: 700 }}>Thanks for the feedback.</div>}
      </div>
    </div>
  );
}

window.WelcomeBack = WelcomeBack;
window.FeedbackPrompt = FeedbackPrompt;
