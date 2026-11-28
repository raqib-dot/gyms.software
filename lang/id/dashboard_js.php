<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'baru saja',
    'synced' => 'Disinkronkan :time (:timezone)',
    'offline_last_sync' => 'Offline, sinkronisasi terakhir :time (:timezone)',
    'failed_sign_in_attempt' => 'Percobaan masuk gagal',
    'invalid_pin_entry' => 'PIN yang dimasukkan salah',
    'invalid_fingerprint' => 'Sidik jari tidak valid',
    'invalid_qr_entry' => 'Kode QR tidak valid',
    'manual_code_entered' => 'Kode dimasukkan secara manual',
    'scanned_code' => 'Kode dipindai',
    'entered_code' => 'Kode dimasukkan',
]);
