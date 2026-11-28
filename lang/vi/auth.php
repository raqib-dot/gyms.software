<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => 'Thông tin đăng nhập không khớp với dữ liệu của chúng tôi.',
    'password' => 'Mật khẩu bạn nhập không đúng.',
    'throttle' => 'Bạn đã đăng nhập sai quá nhiều lần. Vui lòng thử lại sau :seconds giây.',
    'sign_in' => 'Đăng nhập',
    'sign_out' => 'Đăng xuất',
    'email' => 'Email',
    'password' => 'Mật khẩu',
    'forgot_password' => 'Quên mật khẩu?',
    'remember_me' => 'Ghi nhớ đăng nhập',
    'code' => 'Mã',
    'verify' => 'Xác minh',
    'back_to_login' => 'Quay lại đăng nhập',
    'two_factor' => [
        'prompt' => 'Vui lòng xác nhận quyền truy cập tài khoản của bạn bằng cách nhập mã xác thực từ ứng dụng xác thực của bạn.',
        'recovery_hint' => 'Hoặc nhập một trong các mã khôi phục của bạn nếu bạn không thể truy cập ứng dụng xác thực.',
        'recovery_code' => 'Mã khôi phục',
    ],
]);
