<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'เมื่อสักครู่',
    'synced' => 'ซิงค์แล้ว :time (:timezone)',
    'offline_last_sync' => 'ออฟไลน์ ซิงค์ล่าสุด :time (:timezone)',
    'failed_sign_in_attempt' => 'พยายามเข้าสู่ระบบไม่สำเร็จ',
    'invalid_pin_entry' => 'กรอกรหัส PIN ไม่ถูกต้อง',
    'invalid_fingerprint' => 'ลายนิ้วมือไม่ถูกต้อง',
    'invalid_qr_entry' => 'รหัส QR ไม่ถูกต้อง',
    'manual_code_entered' => 'กรอกรหัสด้วยตนเอง',
    'scanned_code' => 'รหัสที่สแกน',
    'entered_code' => 'รหัสที่กรอก',
]);
