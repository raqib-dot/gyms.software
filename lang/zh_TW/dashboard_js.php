<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => '剛剛',
    'synced' => '已同步 :time（:timezone）',
    'offline_last_sync' => '離線中，上次同步 :time（:timezone）',
    'failed_sign_in_attempt' => '登入嘗試失敗',
    'invalid_pin_entry' => 'PIN 輸入錯誤',
    'invalid_fingerprint' => '指紋辨識無效',
    'invalid_qr_entry' => 'QR Code 無效',
    'manual_code_entered' => '已手動輸入代碼',
    'scanned_code' => '已掃描代碼',
    'entered_code' => '已輸入代碼',
]);
