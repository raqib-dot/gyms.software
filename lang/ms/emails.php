<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => 'E-mel',

    'scheduled_report' => [
        'subject' => 'Laporan gim: :name',
        'csv_note' => '{1}Fail CSV yang dilampirkan mengandungi satu gim dalam laporan ini.|[2,*]Fail CSV yang dilampirkan mengandungi kesemua :count gim dalam laporan ini, satu baris bagi setiap gim.',
        'filters' => 'Penapis: :summary',
        'open_report' => 'Buka laporan langsung',
        'footer' => 'Anda menerima e-mel ini kerana alamat anda berada dalam jadual ":name". Mana-mana admin perisian boleh menukar atau menghentikannya di bawah Laporan → Laporan Gim → Jadualkan laporan.',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => 'Terlalu banyak PIN pengurus yang salah di :till',
        'title' => 'Terlalu banyak PIN pengurus yang salah',
        'greeting' => 'Helo :name,',
        'staff_one_till' => ':name telah memasukkan :count PIN pengurus yang salah hari ini. Orang ini tidak boleh mendapat kelulusan pengurus di :till selama :duration.',
        'staff_every_till' => ':name telah memasukkan :count PIN pengurus yang salah hari ini, yang terakhir di :till. Orang ini tidak boleh mendapat kelulusan pengurus di mana-mana kaunter selama :duration.',
        'tablet' => 'Hari ini :count PIN pengurus yang salah telah dimasukkan pada tablet di :till. Tablet itu tidak akan menerima PIN pengurus selama :duration.',
        'tablet_device' => 'Hari ini :count PIN pengurus yang salah telah dimasukkan pada tablet di :till (ID peranti :device). Tablet itu tidak akan menerima PIN pengurus selama :duration.',
        'sales_still_work' => 'Kaunter masih boleh membuat jualan.',
        'next_step' => 'Jika anda rasa seseorang cuba meneka PIN pengurus, semak siapa yang berada di kaunter. Pengurus itu boleh menetapkan PIN kaunter baharu di halaman profil mereka.',
        'minutes' => ':count minit',
        'hours' => ':count jam',
    ],
]);
