import React from 'react';
import {
    BadgePoundSterling,
    Box,
    CreditCard,
    Fingerprint,
    Globe,
    QrCode,
    Radio,
    ShieldCheck,
    Smartphone,
    Tablet,
} from 'lucide-react';

const iconMap = {
    addon: Box,
    box: Box,
    fingerprint: Fingerprint,
    globe: Globe,
    kiosk: Tablet,
    mobile: Smartphone,
    pos: CreditCard,
    pound: BadgePoundSterling,
    qr: QrCode,
    rfid: Radio,
    shield: ShieldCheck,
};

export function AddonIcon({ icon, size = 20 }) {
    const Icon = iconMap[icon] || Box;

    return <Icon size={size} aria-hidden="true" />;
}
