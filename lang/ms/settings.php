<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => 'Tetapan',
    'gym' => [
        'title' => 'Tetapan Gim',
        'subtitle' => 'Uruskan maklumat asas dan tetapan gim anda',
        'default_language' => 'Bahasa Lalai',
    ],
    'profile' => [
        'title' => 'Profil Saya',
        'subtitle' => 'Uruskan maklumat peribadi dan tetapan anda',
        'preferred_language' => 'Bahasa Pilihan',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'Tidak disambungkan',
            'setup_required' => 'Persediaan diperlukan',
            'reconnect_required' => 'Sambung semula diperlukan',
            'setup_pending' => 'Persediaan belum selesai',
            'connected' => 'Disambungkan',
            'verification_in_review' => 'Pengesahan sedang disemak',
            'needs_credentials' => 'Memerlukan kelayakan',
            'credentials_set' => 'Kelayakan ditetapkan (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'Debit Terus untuk daftar keluar awam, pengebilan ahli, dan serah alih telefon kiosk.',
                'experience' => 'Debit bank jarak jauh',
                'mode' => 'Jarak jauh + serah alih',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'Kutipan kad secara bersemuka untuk pendaftaran kiosk dan titik pembayaran yang dikendalikan kakitangan.',
                'experience' => 'Kad bersemuka pelanggan',
                'mode' => 'Bersemuka pelanggan',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'Daftar keluar jarak jauh sahaja untuk laman web awam dan ruang layan diri ahli.',
                'experience' => 'Daftar keluar dompet jarak jauh',
                'mode' => 'Jarak jauh sahaja',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'Laman web awam',
            'member_portal' => 'Portal ahli',
            'kiosk_handoff' => 'Serah alih kiosk',
            'customer_present' => 'Bersemuka pelanggan',
            'remote_only' => 'Jarak jauh sahaja',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe menyokong daftar keluar tanpa kehadiran pelanggan di ruang jarak jauh dan kutipan kad di terminal.',
            'paypal_remote_only' => 'PayPal sengaja tidak disertakan dalam terminal pendaftaran kiosk.',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'Storan sambungan pengebilan belum tersedia di nod ini lagi.',
            'platform_gocardless_oauth_incomplete' => 'OAuth rakan kongsi platform masih memerlukan persediaan admin.',
            'platform_stripe_oauth_incomplete' => 'OAuth rakan kongsi Stripe platform masih memerlukan persediaan admin.',
            'gym_gocardless_not_connected' => 'Gim ini belum menyambungkan akaun GoCardless sendiri lagi.',
            'gym_stripe_not_connected' => 'Gim ini belum menyambungkan akaun Stripe sendiri lagi.',
            'gocardless_missing_access_token' => 'Akaun yang disambungkan tiada token akses.',
            'gocardless_missing_creditor_id' => 'Akaun yang disambungkan tiada pengecam pemiutang.',
            'stripe_missing_account_id' => 'Akaun Stripe yang disambungkan tiada ID akaun.',
            'stripe_missing_access_token' => 'Akaun Stripe yang disambungkan tiada token akses.',
            'paypal_disabled' => 'PayPal dilumpuhkan secara global untuk gim ini.',
            'paypal_missing_credentials' => 'ID klien dan rahsia PayPal kedua-duanya diperlukan.',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'Rekod sambungan GoCardless tiada token akses. Sambung semula akaun gim ini.',
            'gocardless_missing_creditor_id' => 'Rekod sambungan GoCardless tiada ID pemiutang. Sambung semula akaun gim ini.',
            'gocardless_pending' => 'Persediaan akaun GoCardless masih belum selesai. Selesaikan onboarding di GoCardless sebelum mengutip pembayaran.',
            'gocardless_additional_onboarding' => 'GoCardless telah disambungkan, tetapi langkah onboarding tambahan masih diperlukan sebelum pembayaran boleh bermula.',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless telah disambungkan, tetapi akaun ini masih tiada pengecam skim Debit Terus yang aktif.',
            'gocardless_in_review' => 'GoCardless masih menyemak pengesahan akaun ini. Pembayaran akan dibuka selepas diluluskan.',
            'gocardless_more_details_required' => 'Akaun GoCardless ini masih memerlukan butiran onboarding tambahan sebelum pembayaran boleh bermula.',
            'stripe_incomplete_record' => 'Rekod sambungan Stripe tidak lengkap. Sambung semula Stripe untuk gim ini.',
            'stripe_access_revoked' => 'Stripe menolak akses yang disimpan untuk sambungan ini — ia dikaitkan dengan set kunci platform yang lama. Sambung semula Stripe untuk gim ini.',
            'stripe_incomplete_setup' => 'Persediaan akaun Stripe tidak lengkap. Lengkapkan onboarding di Stripe sebelum mengutip pembayaran.',
            'stripe_reported_reason' => 'Stripe melaporkan: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'Enjin Biometrik',
                'description' => 'Padanan cap jari dan pengesanan pendua melalui titik akhir enjin khusus gim anda.',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'Bawa domain sendiri untuk URL gim awam dan halaman log masuk ahli anda.',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'Integrasi perbankan perniagaan UK.',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'Pemasaran e-mel dan surat berita.',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'Penyegerakan kelas dan jadual.',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'Tetapan Pemberitahuan',
        'js_required' => 'Halaman ini memerlukan JavaScript. Hidupkannya dan muat semula untuk menguruskan pemberitahuan kakitangan.',
        'back' => 'Kembali ke tetapan',
    ],
    'localization_page' => [
        'title' => 'Tetapan Penyetempatan',
        'js_required' => 'Halaman ini memerlukan JavaScript. Hidupkannya dan muat semula untuk menguruskan tetapan bahasa dan format.',
        'back' => 'Kembali ke tetapan',
    ],
]);
