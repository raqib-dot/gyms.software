export const ADDON_DEFINITIONS = {
    extra_kiosk: {
        name: 'Extra Kiosks',
        category: 'Operations',
        description: 'Add more kiosk terminal capacity without changing your package.',
        icon: 'kiosk',
        unitLabel: '/month/kiosk',
        tone: 'blue',
    },
    pos: {
        name: 'POS Terminal',
        category: 'Sales',
        description: 'Enable a dedicated point-of-sale terminal for reception and cashier workflows.',
        icon: 'pos',
        unitLabel: '/month',
        tone: 'purple',
    },
    qr_access: {
        name: 'QR Access',
        category: 'Access',
        description: 'QR code access method add-on.',
        icon: 'qr',
        unitLabel: '/month',
        tone: 'green',
    },
    fingerprint_access: {
        name: 'Fingerprint Access',
        category: 'Access',
        description: 'Fingerprint access method add-on.',
        icon: 'fingerprint',
        unitLabel: '/month',
        tone: 'green',
    },
    rfid_access: {
        name: 'RFID Access',
        category: 'Access',
        description: 'RFID card or fob access method add-on.',
        icon: 'rfid',
        unitLabel: '/month',
        tone: 'green',
    },
    branded_app: {
        name: 'Branded Android + iOS App',
        category: 'Engagement',
        description: 'Recurring branded mobile app add-on.',
        icon: 'mobile',
        unitLabel: '/month',
        tone: 'pink',
    },
};

// Row order now comes from the server catalogue; these definitions only
// backfill presentation fields for the six shipped add-ons.
