<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => '用户名或密码不正确，请重试。',
    'password' => '密码不正确。',
    'throttle' => '登录尝试次数过多，请在 :seconds 秒后重试。',
    'sign_in' => '登录',
    'sign_out' => '退出登录',
    'email' => '邮箱',
    'password' => '密码',
    'forgot_password' => '忘记密码？',
    'remember_me' => '记住我',
    'code' => '验证码',
    'verify' => '验证',
    'back_to_login' => '返回登录',
    'two_factor' => [
        'prompt' => '请输入身份验证器应用生成的验证码，以确认您对账户的访问权限。',
        'recovery_hint' => '如果无法访问身份验证器应用，也可以输入一个恢复代码。',
        'recovery_code' => '恢复代码',
    ],
]);
