import React, { useRef, useState } from 'react';
import { Check, Copy, Eye, EyeOff, FileText } from 'lucide-react';

export default function ApiAccessCard({ apiAccess }) {
    const [revealed, setRevealed] = useState(false);
    const [copied, setCopied] = useState(false);
    const inputRef = useRef(null);

    if (!apiAccess) {
        return null;
    }

    const copyKey = () => {
        navigator.clipboard?.writeText(apiAccess.maskedKey).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        });
    };

    return (
        <article className="si-api-card">
            <div className="si-toggle-row">
                <div>
                    <p className="si-head-kicker">{apiAccess.kicker}</p>
                    <h3>{apiAccess.title}</h3>
                    <p>{apiAccess.subtitle}</p>
                </div>
                <button type="button" className="si-api-btn">{apiAccess.generateLabel}</button>
            </div>

            <div className="si-api-key-box">
                <p className="si-head-kicker">{apiAccess.maskedKeyLabel}</p>
                <div className="si-api-key-row">
                    <input
                        ref={inputRef}
                        type={revealed ? 'text' : 'password'}
                        value={apiAccess.maskedKey}
                        readOnly
                    />
                    <button
                        type="button"
                        className="si-api-btn"
                        onClick={() => setRevealed((current) => !current)}
                        aria-label={revealed ? 'Hide key' : 'Reveal key'}
                    >
                        {revealed ? <EyeOff size={15} aria-hidden="true" /> : <Eye size={15} aria-hidden="true" />}
                    </button>
                    <button type="button" className="si-api-btn" onClick={copyKey} aria-label="Copy key">
                        {copied ? <Check size={15} aria-hidden="true" /> : <Copy size={15} aria-hidden="true" />}
                    </button>
                </div>
                <p style={{ marginTop: 8 }}>{apiAccess.helper}</p>
            </div>

            <a href="#" className="si-api-btn" style={{ alignSelf: 'flex-start' }}>
                <FileText size={15} aria-hidden="true" />
                {apiAccess.docsLabel}
            </a>
        </article>
    );
}
