<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => '結帳頁面載入中……',
    'error' => '無法啟動結帳程序，請再試一次。',
    'email_exists' => '此電子郵件地址已註冊帳號。',
]);
