<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'vừa xong',
    'synced' => 'Đã đồng bộ :time (:timezone)',
    'offline_last_sync' => 'Ngoại tuyến, lần đồng bộ cuối :time (:timezone)',
    'failed_sign_in_attempt' => 'Lần đăng nhập thất bại',
    'invalid_pin_entry' => 'Nhập mã PIN không đúng',
    'invalid_fingerprint' => 'Vân tay không hợp lệ',
    'invalid_qr_entry' => 'Mã QR không hợp lệ',
    'manual_code_entered' => 'Đã nhập mã thủ công',
    'scanned_code' => 'Mã đã quét',
    'entered_code' => 'Mã đã nhập',
]);
