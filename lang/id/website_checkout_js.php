<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => 'Memuat checkout...',
    'error' => 'Tidak dapat memulai checkout. Silakan coba lagi.',
    'email_exists' => 'Email ini sudah memiliki akun.',
]);
