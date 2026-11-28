<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => 'Đang tải trang thanh toán...',
    'error' => 'Không thể bắt đầu thanh toán. Vui lòng thử lại.',
    'email_exists' => 'Email này đã có tài khoản.',
]);
