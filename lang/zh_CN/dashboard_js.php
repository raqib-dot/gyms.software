<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => '刚刚',
    'synced' => '已同步 :time（:timezone）',
    'offline_last_sync' => '离线，上次同步 :time（:timezone）',
    'failed_sign_in_attempt' => '登录尝试失败',
    'invalid_pin_entry' => 'PIN码输入错误',
    'invalid_fingerprint' => '指纹无效',
    'invalid_qr_entry' => 'QR码无效',
    'manual_code_entered' => '手动输入了代码',
    'scanned_code' => '已扫描代码',
    'entered_code' => '已输入代码',
]);
