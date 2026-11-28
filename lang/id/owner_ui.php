<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Pengguna',
    'search' => [
        'placeholder_admin' => 'Cari pengguna berdasarkan nama atau email...',
        'placeholder_staff' => 'Cari anggota (coba: class: yoga, plan: premium)',
        'hint' => 'Gunakan awalan seperti class: dan plan: untuk pencarian yang lebih spesifik',
    ],
    'actions' => [
        'search' => 'Cari',
    ],
    'aria' => [
        'toggle_navigation' => 'Alihkan navigasi',
        'collapse_sidebar' => 'Ciutkan bilah sisi',
        'toggle_theme' => 'Alihkan tema',
    ],
    'notifications' => [
        'title' => 'Notifikasi',
        'unread_updates' => '{1} :count pembaruan belum dibaca|[2,*] :count pembaruan belum dibaca',
        'caught_up' => 'Anda sudah membaca semuanya.',
        'open_support_inbox' => 'Buka kotak masuk dukungan',
        'open_member_support_inbox' => 'Buka kotak masuk dukungan anggota',
        'open_support_tickets' => 'Buka tiket dukungan',
        'notification_settings' => 'Pengaturan notifikasi',
    ],
    'quick_add' => [
        'label' => 'Tambah Cepat',
        'add_gym' => 'Tambah Gym',
        'add_package' => 'Tambah Paket',
        'add_user' => 'Tambah Pengguna',
        'add_member' => 'Tambah Anggota',
        'schedule_class' => 'Jadwalkan Kelas',
    ],
    'account' => [
        'my_profile' => 'Profil Saya',
        'settings' => 'Pengaturan',
        'sign_out' => 'Keluar',
    ],
]);
