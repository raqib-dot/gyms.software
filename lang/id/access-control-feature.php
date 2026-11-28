<?php

return [
    'title' => 'Kontrol Akses Cloud untuk Gym | gyms.software',
    'description' => 'Amankan pintu masuk gym dengan PIN, QR, sidik jari, dan RFID. Kelola aturan akses, tinjau foto masuk, dan lihat siapa yang ada di fasilitas Anda dari satu dasbor cloud.',
    'featuresLabel' => 'Fitur kontrol akses',
    'hero' => [
        'eyebrow' => 'Fitur',
        'title' => 'Kontrol akses cloud',
        'highlight' => '',
        'subtitle' => 'Masuk dengan aman.',
        'accent' => 'Akses lebih cerdas.',
        'body' => 'Masuk menggunakan PIN, QR, sidik jari, atau RFID di gerbang putar. Foto diambil setiap kali masuk agar Anda dapat membandingkannya dengan foto terdaftar anggota dan lebih cepat mengetahui penggunaan keanggotaan bersama.',
        'cta' => 'Mulai uji coba 14 hari',
        'notes' => [
            0 => 'Tanpa biaya penyiapan',
            1 => 'Siap terhubung dengan gerbang putar',
            2 => 'Pelacakan aktivitas langsung',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Akses PIN',
            'body' => 'Masuk dengan aman menggunakan kode PIN pribadi',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Akses QR',
            'body' => 'Pindai kode QR anggota dari aplikasi',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Sidik jari',
            'body' => 'Akses biometrik dengan sidik jari',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Tempelkan kartu atau gantungan RFID lalu masuk',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integrasi gerbang putar',
            'body' => 'Hubungkan gerbang putar dan perangkat akses yang kompatibel',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Foto masuk',
            'body' => 'Ambil foto setiap kali masuk',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Lihat siapa yang ada di dalam',
            'body' => 'Lihat siapa yang ada di fasilitas Anda secara langsung',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Aturan akses',
            'body' => 'Tetapkan aturan, batas, dan izin',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Mudah dikendalikan, terlihat menyeluruh',
            'title' => 'Kendalikan setiap akses masuk',
            'highlight' => 'dari satu dasbor.',
            'body' => 'Kelola titik akses, aktivitas masuk langsung, kehadiran, dan keamanan di satu tempat. Lihat siapa yang datang dan pergi, pantau percobaan masuk yang ditolak, dan dapatkan gambaran lengkap fasilitas Anda secara langsung.',
            'bullets' => [
                0 => 'Informasi masuk langsung dan pelacakan aktivitas',
                1 => 'Kelola beberapa titik akses dan cabang',
                2 => 'Lihat foto anggota dan metode masuk',
                3 => 'Pantau percobaan masuk yang ditolak dan peringatan keamanan',
                4 => 'Akses dari mana saja, di perangkat apa pun',
            ],
            'link' => 'Lihat cara kerjanya',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Beragam metode akses',
            'title' => 'Dukung setiap metode akses.',
            'body' => 'Berikan anggota cara masuk yang fleksibel dan aman, semuanya dikelola dalam satu sistem.',
            'bullets' => [
                0 => 'Kode PIN untuk anggota dan staf',
                1 => 'Kode QR dari aplikasi anggota atau kartu masuk cetak',
                2 => 'Akses sidik jari yang cepat dan aman',
                3 => 'Kartu, gantungan, atau gelang RFID',
            ],
            'link' => 'Jelajahi kontrol akses',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Akses PIN',
                    'body' => 'Kode PIN unik untuk anggota dan staf',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Akses kode QR',
                    'body' => 'Pindai dari aplikasi anggota atau kartu masuk cetak',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Akses sidik jari',
                    'body' => 'Akses masuk biometrik yang cepat dan aman',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Akses RFID',
                    'body' => 'Tempelkan kartu, gantungan, atau gelang',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Aturan cerdas',
            'title' => 'Aturan akses yang bekerja otomatis.',
            'body' => 'Atur aturan dan izin untuk mengendalikan siapa yang boleh masuk, kapan, dan di mana. Sistem memeriksa status keanggotaan, batas kunjungan, dan lainnya.',
            'bullets' => [
                0 => 'Periksa masa berlaku keanggotaan',
                1 => 'Tetapkan hari dan jam yang diizinkan',
                2 => 'Kendalikan batas kunjungan',
                3 => 'Kelola akses berdasarkan paket keanggotaan',
            ],
            'link' => 'Jelajahi aturan akses',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Masa berlaku keanggotaan',
                    'body' => 'Hanya keanggotaan aktif yang boleh masuk',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Jam yang diizinkan',
                    'body' => 'Tetapkan jam dan hari masuk',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Batas kunjungan',
                    'body' => 'Kendalikan seberapa sering anggota boleh masuk',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Tingkat akses',
                    'body' => 'Aturan berbeda untuk paket keanggotaan yang berbeda',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Hentikan penggunaan keanggotaan bersama',
            'title' => 'Foto setiap kali masuk.',
            'body' => 'Setiap check-in mengambil foto langsung untuk dibandingkan tim Anda dengan foto terdaftar anggota. Kenali penggunaan keanggotaan bersama dan akses tanpa izin agar bisnis tetap aman dan adil.',
            'bullets' => [
                0 => 'Pengambilan foto otomatis saat masuk',
                1 => 'Tinjau berdampingan dengan foto terdaftar',
                2 => 'Kenali penggunaan keanggotaan bersama',
                3 => 'Lihat foto masuk di dasbor Anda',
            ],
            'link' => 'Pelajari lebih lanjut',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Tampilan fasilitas langsung',
            'title' => 'Dasbor langsung untuk melihat siapa yang ada di dalam.',
            'body' => 'Lihat dengan tepat siapa yang ada di fasilitas Anda saat ini, termasuk waktu check-in, metode akses, dan cabang. Pastikan tim mendapat informasi dan anggota tetap aman.',
            'bullets' => [
                0 => 'Kehadiran anggota langsung',
                1 => 'Waktu masuk dan metode akses',
                2 => 'Kapasitas dan status titik akses',
            ],
            'link' => 'Lihat demo langsung',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Fleksibel untuk setiap pengaturan',
            'title' => 'Kontrol akses untuk setiap bisnis.',
            'body' => 'Baik Anda mengelola satu gym, beberapa cabang, atau membutuhkan akses 24/7, gyms.software siap membantu.',
            'bullets' => [
                0 => 'Fasilitas satu cabang',
                1 => 'Gym beberapa cabang yang terhubung',
                2 => 'Akses anggota 24/7 yang fleksibel',
            ],
            'link' => 'Lihat semua solusi',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Satu cabang',
            'body' => 'Cocok untuk gym dan studio independen.',
            'bullets' => [
                0 => '1 cabang',
                1 => 'Semua metode akses',
                2 => 'Satu dasbor terhubung',
            ],
        ],
        1 => [
            'title' => 'Beberapa cabang',
            'body' => 'Kelola beberapa cabang dari satu platform.',
            'bullets' => [
                0 => 'Cabang yang terhubung',
                1 => 'Pengelolaan terpusat',
                2 => 'Aturan khusus per cabang',
            ],
        ],
        2 => [
            'title' => 'Akses 24/7',
            'body' => 'Ideal untuk gym tanpa staf dan akses fleksibel.',
            'bullets' => [
                0 => 'Anggota masuk secara mandiri',
                1 => 'Aturan akses otomatis',
                2 => 'Pemantauan langsung',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Dirancang untuk akses fasilitas kebugaran yang aman',
        'title' => 'Fasilitas yang lebih aman, cerdas, dan efisien.',
        'body' => 'Jadikan akses masuk yang aman bagian alami setiap kunjungan.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Keamanan lebih baik',
                'body' => 'Kenali akses tanpa izin dan penggunaan keanggotaan bersama',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Check-in lebih cepat',
                'body' => 'Anggota masuk dengan cepat dan mudah',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Lebih sedikit administrasi',
                'body' => 'Otomatiskan kontrol akses dan hemat waktu',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Tanggung jawab anggota',
                'body' => 'Jaga komunitas Anda tetap adil dan bertanggung jawab',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Dibuat untuk pemilik gym',
        'title' => 'Sambutan hangat. Pintu yang terjaga.',
        'body' => 'Berikan anggota kebebasan berlatih sesuai kebutuhan mereka, dengan aturan masuk yang jelas dan informasi yang dibutuhkan tim. Kedatangan lebih lancar bagi mereka. Lebih tenang bagi Anda.',
        'signature' => 'Fasilitas Anda. Aturan Anda.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 cara',
                'label' => 'untuk check-in',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Setiap masuk',
                'label' => 'tercatat dalam foto',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'akses fleksibel',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Satu tempat',
                'label' => 'gambaran menyeluruh',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Satu pengalaman terhubung',
        'title' => 'Dari pintu ke dasbor Anda.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identifikasi',
                'body' => 'Anggota menggunakan PIN, kode QR, sidik jari, atau kartu RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Periksa',
                'body' => 'Aturan keanggotaan, jam akses, dan batas kunjungan Anda diperiksa.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Ambil foto',
                'body' => 'Foto masuk disimpan untuk ditinjau tim Anda.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Sambut',
                'body' => 'Akses yang disetujui membuka gerbang putar dan memperbarui kehadiran.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Mulai gunakan kontrol akses cloud',
        'highlight' => '',
        'body' => 'Jelajahi platform dengan uji coba 14 hari. Temukan cara lebih cerdas untuk menyambut anggota Anda.',
    ],
];
