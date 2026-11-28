<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => 'กำลังโหลดการชำระเงิน...',
    'error' => 'ไม่สามารถเริ่มการชำระเงินได้ กรุณาลองใหม่อีกครั้ง',
    'email_exists' => 'อีเมลนี้มีบัญชีอยู่แล้ว',
]);
