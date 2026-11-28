<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => '결제를 준비하는 중...',
    'error' => '결제를 시작할 수 없습니다. 다시 시도해 주세요.',
    'email_exists' => '이 이메일로 이미 계정이 있습니다.',
]);
