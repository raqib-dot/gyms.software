<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => '帳號或密碼不正確，請重新確認。',
    'password' => '您輸入的密碼不正確。',
    'throttle' => '登入嘗試次數過多，請於 :seconds 秒後再試一次。',
    'sign_in' => '登入',
    'sign_out' => '登出',
    'email' => '電子郵件',
    'password' => '密碼',
    'forgot_password' => '忘記密碼？',
    'remember_me' => '記住我',
    'code' => '驗證碼',
    'verify' => '驗證',
    'back_to_login' => '返回登入頁',
    'two_factor' => [
        'prompt' => '請輸入您驗證器應用程式提供的驗證碼，以確認您有權存取此帳號。',
        'recovery_hint' => '若無法使用驗證器應用程式，可改用其中一組復原碼。',
        'recovery_code' => '復原碼',
    ],
]);
