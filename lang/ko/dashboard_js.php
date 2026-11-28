<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => '방금 전',
    'synced' => ':time에 동기화됨 (:timezone)',
    'offline_last_sync' => '오프라인, 마지막 동기화 :time (:timezone)',
    'failed_sign_in_attempt' => '로그인 시도 실패',
    'invalid_pin_entry' => '잘못된 PIN 입력',
    'invalid_fingerprint' => '유효하지 않은 지문',
    'invalid_qr_entry' => '유효하지 않은 QR 입력',
    'manual_code_entered' => '수동 코드 입력됨',
    'scanned_code' => '스캔된 코드',
    'entered_code' => '입력된 코드',
]);
