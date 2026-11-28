/* global React, KioskIcon */

function FingerprintPrompt({ onSuccess }) {
  React.useEffect(() => {
    const t = setTimeout(onSuccess, 2200);
    return () => clearTimeout(t);
  }, [onSuccess]);
  return (
    <div className="kiosk-body">
      <h1 className="kiosk-title">Place your finger on the reader.</h1>
      <p className="kiosk-subtitle">Hold steady for a second. We'll sign you in automatically.</p>
      <div className="kiosk-print-card">
        <div className="kiosk-print-circle">
          <KioskIcon name="fingerprint" size={120} strokeWidth={1.3} />
        </div>
      </div>
    </div>
  );
}

window.FingerprintPrompt = FingerprintPrompt;
