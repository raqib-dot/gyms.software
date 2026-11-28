<?php

return array_replace_recursive(require __DIR__ . '/../en/auth.php', [
    'failed' => 'Kredensial ini tidak cocok dengan data kami.',
    'password' => 'Kata sandi yang Anda masukkan salah.',
    'throttle' => 'Terlalu banyak percobaan masuk. Silakan coba lagi dalam :seconds detik.',
    'sign_in' => 'Masuk',
    'sign_out' => 'Keluar',
    'email' => 'Email',
    'password' => 'Kata Sandi',
    'forgot_password' => 'Lupa kata sandi?',
    'remember_me' => 'Ingat saya',
    'code' => 'Kode',
    'verify' => 'Verifikasi',
    'back_to_login' => 'Kembali ke Halaman Masuk',
    'two_factor' => [
        'prompt' => 'Konfirmasikan akses ke akun Anda dengan memasukkan kode autentikasi dari aplikasi autentikator Anda.',
        'recovery_hint' => 'Atau masukkan salah satu kode pemulihan Anda jika Anda tidak dapat mengakses aplikasi autentikator.',
        'recovery_code' => 'Kode pemulihan',
    ],
]);
