<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => 'Email',

    'scheduled_report' => [
        'subject' => 'Laporan gym: :name',
        'csv_note' => '{1}CSV terlampir berisi satu gym dalam laporan ini.|[2,*]CSV terlampir berisi semua :count gym dalam laporan ini, masing-masing satu baris.',
        'filters' => 'Filter: :summary',
        'open_report' => 'Buka laporan langsung',
        'footer' => 'Anda menerima email ini karena alamat Anda terdaftar pada jadwal ":name". Admin perangkat lunak mana pun dapat mengubah atau menghentikannya di Laporan → Laporan gym → Jadwalkan laporan.',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => 'Terlalu banyak PIN manajer yang salah di :till',
        'title' => 'Terlalu banyak PIN manajer yang salah',
        'greeting' => 'Halo :name,',
        'staff_one_till' => ':name sudah memasukkan :count PIN manajer yang salah hari ini. Orang ini tidak bisa mendapat persetujuan manajer di :till selama :duration.',
        'staff_every_till' => ':name sudah memasukkan :count PIN manajer yang salah hari ini, yang terakhir di :till. Orang ini tidak bisa mendapat persetujuan manajer di kasir mana pun selama :duration.',
        'tablet' => 'Hari ini :count PIN manajer yang salah dimasukkan di tablet :till. Tablet ini tidak akan menerima PIN manajer selama :duration.',
        'tablet_device' => 'Hari ini :count PIN manajer yang salah dimasukkan di tablet :till (ID perangkat :device). Tablet ini tidak akan menerima PIN manajer selama :duration.',
        'sales_still_work' => 'Kasir tetap bisa melayani penjualan.',
        'next_step' => 'Jika Anda merasa ada yang mencoba menebak PIN manajer, periksa siapa yang ada di kasir. Manajer tersebut bisa mengatur PIN kasir baru di halaman profilnya.',
        'minutes' => ':count menit',
        'hours' => ':count jam',
    ],
]);
