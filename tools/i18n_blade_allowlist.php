<?php

declare(strict_types=1);

return [
    // Existing UI libraries / framework classnames can contain words.
    '/class=/"',
    // Brand/product literals that are intentionally not translated.
    '/Gyms?\.Software/i',
    '/GoCardless/i',
    '/Stripe/i',
    '/PayPal/i',
    '/Cloudflare/i',
    '/API/i',
    '/QR/i',
    '/PIN/i',
    '/WebAuthn/i',
];

