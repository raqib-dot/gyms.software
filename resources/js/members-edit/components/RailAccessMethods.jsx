import React from 'react';
import { Fingerprint, IdCard, KeyRound, MonitorSmartphone } from 'lucide-react';

function MethodRow({ icon: Icon, label, on, onLabel, offLabel, onTone = 'is-green' }) {
    return (
        <div className="mc-rail-row">
            <span className="mc-rail-row-label">
                <Icon size={14} aria-hidden="true" /> {label}
            </span>
            <span className={`mc-badge ${on ? onTone : 'is-gray'}`}>{on ? onLabel : offLabel}</span>
        </div>
    );
}

export default function RailAccessMethods({ access }) {
    return (
        <section className="mc-card">
            <h2 className="me-rail-title">Access Methods</h2>
            <div className="mc-rail-rows">
                <MethodRow icon={KeyRound} label="PIN Access" on={access.pin} onLabel="Enabled" offLabel="Disabled" />
                <MethodRow icon={Fingerprint} label="Fingerprint" on={access.fingerprint} onLabel="Enrolled" offLabel="Not Enrolled" />
                <MethodRow icon={IdCard} label="Photo ID" on={access.photoId} onLabel="On File" offLabel="Missing" />
                <MethodRow icon={MonitorSmartphone} label="Kiosk Ready" on={access.kioskReady} onLabel="Ready" offLabel="Not Ready" onTone="is-blue" />
            </div>
        </section>
    );
}
