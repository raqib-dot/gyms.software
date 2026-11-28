<?php

return [
    'title' => 'Kawalan Akses Awan untuk Gim | gyms.software',
    'description' => 'Kemasukan gim yang selamat dengan PIN, QR, cap jari dan RFID. Urus peraturan akses, semak foto kemasukan dan lihat siapa berada di premis melalui satu papan pemuka awan.',
    'featuresLabel' => 'Ciri kawalan akses',
    'hero' => [
        'eyebrow' => 'Ciri',
        'title' => 'Kawalan akses awan',
        'highlight' => '',
        'subtitle' => 'Kemasukan selamat.',
        'accent' => 'Akses lebih pintar.',
        'body' => 'Daftar masuk menggunakan PIN, QR, cap jari atau RFID di pintu putar. Setiap kemasukan merakam foto untuk dibandingkan dengan foto berdaftar ahli, supaya perkongsian keahlian dapat dikesan lebih awal.',
        'cta' => 'Mulakan percubaan 14 hari',
        'notes' => [
            0 => 'Tiada yuran persediaan',
            1 => 'Sedia untuk pintu putar',
            2 => 'Penjejakan aktiviti langsung',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Akses PIN',
            'body' => 'Kemasukan selamat dengan kod PIN peribadi',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Akses QR',
            'body' => 'Imbas kod QR ahli daripada aplikasi',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Cap jari',
            'body' => 'Akses biometrik cap jari',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Sentuh dan masuk dengan kad atau tag RFID',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integrasi pintu putar',
            'body' => 'Sambungkan pintu putar dan perkakasan akses yang serasi',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Foto kemasukan',
            'body' => 'Rakam foto setiap kali',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Kehadiran langsung',
            'body' => 'Lihat siapa berada di premis anda dalam masa nyata',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Peraturan akses',
            'body' => 'Tetapkan peraturan, had dan kebenaran',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Kawalan mudah, gambaran menyeluruh',
            'title' => 'Kawal setiap kemasukan',
            'highlight' => 'daripada satu papan pemuka.',
            'body' => 'Urus titik akses, kemasukan langsung, kehadiran dan keselamatan di satu tempat. Lihat siapa keluar masuk, pantau cubaan yang ditolak dan dapatkan gambaran lengkap premis anda dalam masa nyata.',
            'bullets' => [
                0 => 'Suapan kemasukan langsung dan penjejakan aktiviti',
                1 => 'Urus berbilang titik akses dan lokasi',
                2 => 'Lihat foto ahli dan kaedah kemasukan',
                3 => 'Pantau cubaan yang ditolak dan amaran keselamatan',
                4 => 'Akses dari mana-mana sahaja pada sebarang peranti',
            ],
            'link' => 'Lihat cara ia berfungsi',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Pelbagai kaedah akses',
            'title' => 'Sokong setiap kaedah akses.',
            'body' => 'Berikan ahli cara yang fleksibel dan selamat untuk memasuki premis, semuanya diurus dalam satu sistem.',
            'bullets' => [
                0 => 'Kod PIN untuk ahli dan kakitangan',
                1 => 'Kod QR daripada aplikasi ahli atau pas bercetak',
                2 => 'Akses cap jari yang pantas dan selamat',
                3 => 'Kad, tag atau gelang RFID',
            ],
            'link' => 'Terokai kawalan akses',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Akses PIN',
                    'body' => 'Kod PIN unik untuk ahli dan kakitangan',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Akses kod QR',
                    'body' => 'Imbas daripada aplikasi ahli atau pas bercetak',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Akses cap jari',
                    'body' => 'Kemasukan biometrik yang pantas dan selamat',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Akses RFID',
                    'body' => 'Sentuh menggunakan kad, tag atau gelang',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Peraturan pintar',
            'title' => 'Peraturan akses yang berfungsi secara automatik.',
            'body' => 'Tetapkan peraturan dan kebenaran untuk mengawal siapa boleh masuk, bila dan di mana. Sistem menyemak status keahlian, had lawatan dan banyak lagi.',
            'bullets' => [
                0 => 'Semak kesahan keahlian',
                1 => 'Tetapkan hari dan waktu yang dibenarkan',
                2 => 'Kawal had lawatan',
                3 => 'Urus akses mengikut pelan keahlian',
            ],
            'link' => 'Terokai peraturan akses',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Kesahan keahlian',
                    'body' => 'Hanya keahlian aktif boleh masuk',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Waktu dibenarkan',
                    'body' => 'Tetapkan waktu dan hari kemasukan',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Had lawatan',
                    'body' => 'Kawal kekerapan ahli boleh masuk',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Tahap akses',
                    'body' => 'Peraturan berbeza untuk pelan keahlian berbeza',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Hentikan perkongsian keahlian',
            'title' => 'Foto pada setiap kemasukan.',
            'body' => 'Setiap daftar masuk merakam imej langsung untuk dibandingkan oleh pasukan anda dengan foto berdaftar ahli. Kesan perkongsian keahlian dan akses tanpa kebenaran demi perniagaan yang selamat dan adil.',
            'bullets' => [
                0 => 'Rakaman foto automatik semasa masuk',
                1 => 'Semak bersebelahan foto berdaftar',
                2 => 'Kesan perkongsian keahlian',
                3 => 'Lihat foto kemasukan pada papan pemuka',
            ],
            'link' => 'Ketahui lebih lanjut',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Paparan premis langsung',
            'title' => 'Papan pemuka kehadiran masa nyata.',
            'body' => 'Lihat dengan tepat siapa berada di premis sekarang, termasuk waktu daftar masuk, kaedah akses dan lokasi. Pastikan pasukan sentiasa dimaklumkan dan ahli selamat.',
            'bullets' => [
                0 => 'Kehadiran ahli secara langsung',
                1 => 'Waktu kemasukan dan kaedah akses',
                2 => 'Kapasiti dan status titik akses',
            ],
            'link' => 'Lihat demo langsung',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Fleksibel untuk sebarang persediaan',
            'title' => 'Kawalan akses untuk setiap perniagaan.',
            'body' => 'Sama ada anda mengendalikan satu gim, berbilang lokasi atau memerlukan akses 24/7, gyms.software sedia membantu.',
            'bullets' => [
                0 => 'Premis satu lokasi',
                1 => 'Gim berbilang lokasi yang terhubung',
                2 => 'Akses ahli 24/7 yang fleksibel',
            ],
            'link' => 'Lihat semua penyelesaian',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Satu lokasi',
            'body' => 'Sesuai untuk gim dan studio bebas.',
            'bullets' => [
                0 => '1 lokasi',
                1 => 'Semua kaedah akses',
                2 => 'Satu papan pemuka terhubung',
            ],
        ],
        1 => [
            'title' => 'Berbilang lokasi',
            'body' => 'Urus berbilang lokasi daripada satu platform.',
            'bullets' => [
                0 => 'Lokasi terhubung',
                1 => 'Pengurusan berpusat',
                2 => 'Peraturan khusus lokasi',
            ],
        ],
        2 => [
            'title' => 'Akses 24/7',
            'body' => 'Sesuai untuk gim tanpa kakitangan dan akses fleksibel.',
            'bullets' => [
                0 => 'Kemasukan kendiri ahli',
                1 => 'Peraturan akses automatik',
                2 => 'Pemantauan masa nyata',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Dibina untuk akses kecergasan yang selamat',
        'title' => 'Premis yang lebih selamat, pintar dan cekap.',
        'body' => 'Jadikan kemasukan selamat sebahagian biasa dalam setiap lawatan.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Keselamatan lebih baik',
                'body' => 'Kesan akses tanpa kebenaran dan perkongsian keahlian',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Daftar masuk lebih pantas',
                'body' => 'Ahli masuk dengan cepat dan mudah',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Kurang pentadbiran',
                'body' => 'Automatikkan kawalan akses dan jimatkan masa',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Tanggungjawab ahli',
                'body' => 'Pastikan komuniti anda adil dan bertanggungjawab',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Dibuat untuk pemilik gim',
        'title' => 'Sambutan mesra. Pintu yang terjaga.',
        'body' => 'Berikan ahli kebebasan berlatih mengikut kesesuaian mereka, dengan peraturan kemasukan yang jelas dan maklumat yang diperlukan pasukan anda. Ketibaan lebih lancar untuk mereka. Lebih ketenangan untuk anda.',
        'signature' => 'Premis anda. Peraturan anda.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 cara',
                'label' => 'untuk daftar masuk',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Setiap kemasukan',
                'label' => 'rekod foto',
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
        'title' => 'Dari pintu ke papan pemuka anda.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Kenal pasti',
                'body' => 'Ahli menggunakan PIN, kod QR, cap jari atau kad RFID mereka.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Semak',
                'body' => 'Peraturan keahlian, waktu akses dan had lawatan anda disemak.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Rakam',
                'body' => 'Foto kemasukan disimpan untuk semakan pasukan anda.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Selamat datang',
                'body' => 'Kemasukan yang diluluskan membuka pintu putar dan mengemas kini kehadiran.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Mulakan dengan kawalan akses awan',
        'highlight' => '',
        'body' => 'Terokai platform dengan percubaan 14 hari. Temukan cara lebih pintar untuk menyambut ahli anda.',
    ],
];
