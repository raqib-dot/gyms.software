<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'sebentar tadi',
    'synced' => 'Disegerakkan :time (:timezone)',
    'offline_last_sync' => 'Luar talian, penyegerakan terakhir :time (:timezone)',
    'failed_sign_in_attempt' => 'Percubaan log masuk gagal',
    'invalid_pin_entry' => 'Kemasukan PIN salah',
    'invalid_fingerprint' => 'Cap jari tidak sah',
    'invalid_qr_entry' => 'Kemasukan QR tidak sah',
    'manual_code_entered' => 'Kod dimasukkan secara manual',
    'scanned_code' => 'Kod diimbas',
    'entered_code' => 'Kod dimasukkan',
]);
