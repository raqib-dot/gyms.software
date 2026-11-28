<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => 'チェックアウトを準備しています...',
    'error' => 'チェックアウトを開始できませんでした。もう一度お試しください。',
    'email_exists' => 'このメールアドレスは既に登録されています。',
]);
