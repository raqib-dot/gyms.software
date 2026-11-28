<?php

return [
    // Kiosk service (kiosk-service/) fingerprint capture WebSocket endpoint
    // For local development: ws://127.0.0.1:8765
    // For remote deployment: ws://YOUR_LOCAL_IP:8765 (e.g., ws://192.168.1.100:8765)
    'fingerprint_ws_url' => env('KIOSK_FINGERPRINT_WS_URL', 'ws://127.0.0.1:8765'),
    
    // Enable remote bridge mode (false = local mode, true = remote mode with browser bridge)
    // In remote mode, the kiosk uses the JavaScript bridge to communicate
    // between the local USB device and the remote server
    'use_remote_bridge' => env('KIOSK_USE_REMOTE_BRIDGE', false),

    // Membership eligibility
    // Used across kiosk + staff + POS flows to ensure we never sell/activate a membership
    // for members under the minimum age.
    'min_member_age_years' => env('KIOSK_MIN_MEMBER_AGE_YEARS', 16),

    // Optional override for member QR signing. Falls back to APP_KEY when empty.
    'qr_signature_key' => env('KIOSK_QR_SIGNATURE_KEY', ''),

];
