<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => 'Kelayakan ini tidak sepadan dengan rekod kami.',
    'password' => 'Kata Laluan',
    'throttle' => 'Terlalu banyak percubaan log masuk. Sila cuba lagi dalam :seconds saat.',
    'sign_in' => 'Log masuk',
    'sign_out' => 'Log keluar',
    'email' => 'E-mel',
    'forgot_password' => 'Lupa kata laluan?',
    'remember_me' => 'Ingat saya',
    'code' => 'Kod',
    'verify' => 'Sahkan',
    'back_to_login' => 'Kembali ke Log Masuk',
    'two_factor' => [
        'prompt' => 'Sila sahkan akses ke akaun anda dengan memasukkan kod pengesahan yang diberikan oleh aplikasi pengesah anda.',
        'recovery_hint' => 'Atau masukkan salah satu kod pemulihan anda jika anda tidak dapat mengakses aplikasi pengesah anda.',
        'recovery_code' => 'Kod pemulihan',
    ],
]);
