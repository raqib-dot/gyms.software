<?php

return array_replace_recursive(require __DIR__ . '/../en/dashboard_js.php', [
    'just_now' => 'अभी-अभी',
    'synced' => ':time (:timezone) पर सिंक हुआ',
    'offline_last_sync' => 'ऑफ़लाइन, अंतिम सिंक :time (:timezone)',
    'failed_sign_in_attempt' => 'साइन-इन करने का असफल प्रयास',
    'invalid_pin_entry' => 'गलत PIN दर्ज किया गया',
    'invalid_fingerprint' => 'अमान्य फिंगरप्रिंट',
    'invalid_qr_entry' => 'अमान्य QR प्रविष्टि',
    'manual_code_entered' => 'कोड मैन्युअल रूप से दर्ज किया गया',
    'scanned_code' => 'स्कैन किया गया कोड',
    'entered_code' => 'दर्ज किया गया कोड',
]);
