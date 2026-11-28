<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Pengguna',
    'search' => [
        'placeholder_admin' => 'Cari pengguna mengikut nama atau e-mel...',
        'placeholder_staff' => 'Cari ahli (contoh: class: yoga, plan: premium)',
        'hint' => 'Guna prefix seperti class: dan plan: untuk carian yang disasarkan',
    ],
    'actions' => [
        'search' => 'Cari',
    ],
    'aria' => [
        'toggle_navigation' => 'Togol navigasi',
        'collapse_sidebar' => 'Kuncupkan bar sisi',
        'toggle_theme' => 'Togol tema',
    ],
    'notifications' => [
        'title' => 'Pemberitahuan',
        'unread_updates' => '{1} :count kemas kini belum dibaca|[2,*] :count kemas kini belum dibaca',
        'caught_up' => 'Semuanya sudah dikemas kini.',
        'open_support_inbox' => 'Buka peti masuk sokongan',
        'open_member_support_inbox' => 'Buka peti masuk sokongan ahli',
        'open_support_tickets' => 'Buka tiket sokongan',
        'notification_settings' => 'Tetapan pemberitahuan',
    ],
    'quick_add' => [
        'label' => 'Tambah Pantas',
        'add_gym' => 'Tambah Gim',
        'add_package' => 'Tambah Pakej',
        'add_user' => 'Tambah Pengguna',
        'add_member' => 'Tambah Ahli',
        'schedule_class' => 'Jadualkan Kelas',
    ],
    'account' => [
        'my_profile' => 'Profil Saya',
        'settings' => 'Tetapan',
        'sign_out' => 'Log Keluar',
    ],
]);
