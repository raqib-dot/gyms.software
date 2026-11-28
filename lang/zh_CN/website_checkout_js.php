<?php

return array_replace_recursive(require __DIR__ . '/../en/website_checkout_js.php', [
    'loading' => '正在加载结账页面……',
    'error' => '无法启动结账流程，请重试。',
    'email_exists' => '该邮箱已注册账户。',
]);
