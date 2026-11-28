<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'たった今',
    'synced' => ':time (:timezone) に同期しました',
    'offline_last_sync' => 'オフライン、最終同期 :time (:timezone)',
    'failed_sign_in_attempt' => 'サインイン試行に失敗しました',
    'invalid_pin_entry' => 'PINの入力が正しくありません',
    'invalid_fingerprint' => '指紋が無効です',
    'invalid_qr_entry' => 'QRコードが無効です',
    'manual_code_entered' => '手動でコードが入力されました',
    'scanned_code' => 'スキャンされたコード',
    'entered_code' => '入力されたコード',
]);
