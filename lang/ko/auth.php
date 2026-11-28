<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => '입력하신 정보와 일치하는 계정을 찾을 수 없습니다.',
    'password' => '입력하신 비밀번호가 올바르지 않습니다.',
    'throttle' => '로그인 시도가 너무 많습니다. :seconds초 후에 다시 시도해 주세요.',
    'sign_in' => '로그인',
    'sign_out' => '로그아웃',
    'email' => '이메일',
    'password' => '비밀번호',
    'forgot_password' => '비밀번호를 잊으셨나요?',
    'remember_me' => '로그인 상태 유지',
    'code' => '코드',
    'verify' => '확인',
    'back_to_login' => '로그인으로 돌아가기',
    'two_factor' => [
        'prompt' => '인증 앱에서 제공하는 인증 코드를 입력하여 계정 접근을 확인해 주세요.',
        'recovery_hint' => '인증 앱을 사용할 수 없는 경우 복구 코드 중 하나를 입력해 주세요.',
        'recovery_code' => '복구 코드',
    ],
]);
