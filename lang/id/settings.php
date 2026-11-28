<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => 'Pengaturan',
    'gym' => [
        'title' => 'Pengaturan Gym',
        'subtitle' => 'Kelola informasi dasar dan pengaturan gym Anda',
        'default_language' => 'Bahasa Default',
    ],
    'profile' => [
        'title' => 'Profil Saya',
        'subtitle' => 'Kelola informasi pribadi dan pengaturan Anda',
        'preferred_language' => 'Bahasa Pilihan',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => 'Belum terhubung',
            'setup_required' => 'Perlu pengaturan',
            'reconnect_required' => 'Perlu sambungkan ulang',
            'setup_pending' => 'Pengaturan tertunda',
            'connected' => 'Terhubung',
            'verification_in_review' => 'Verifikasi sedang ditinjau',
            'needs_credentials' => 'Perlu kredensial',
            'credentials_set' => 'Kredensial telah diatur (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => 'Direct Debit untuk checkout publik, penagihan anggota, dan pengalihan telepon di kiosk.',
                'experience' => 'Debit bank jarak jauh',
                'mode' => 'Jarak jauh + pengalihan',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'Pengumpulan kartu dengan pelanggan hadir langsung untuk pendaftaran di kiosk dan titik pembayaran yang dioperasikan staf.',
                'experience' => 'Kartu dengan pelanggan hadir langsung',
                'mode' => 'Pelanggan hadir langsung',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => 'Hanya checkout jarak jauh untuk situs web publik dan halaman swalayan anggota.',
                'experience' => 'Checkout dompet jarak jauh',
                'mode' => 'Hanya jarak jauh',
            ],
        ],
        'surface_labels' => [
            'public_website' => 'Situs web publik',
            'member_portal' => 'Portal anggota',
            'kiosk_handoff' => 'Pengalihan kiosk',
            'customer_present' => 'Pelanggan hadir langsung',
            'remote_only' => 'Hanya jarak jauh',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe mendukung checkout tanpa kehadiran pelanggan pada platform jarak jauh dan pengumpulan kartu di terminal.',
            'paypal_remote_only' => 'PayPal sengaja tidak disertakan pada terminal pendaftaran kiosk.',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'Penyimpanan koneksi tagihan belum tersedia di node ini.',
            'platform_gocardless_oauth_incomplete' => 'OAuth mitra platform masih memerlukan pengaturan oleh admin.',
            'platform_stripe_oauth_incomplete' => 'OAuth mitra Stripe platform masih memerlukan pengaturan oleh admin.',
            'gym_gocardless_not_connected' => 'Gym ini belum menghubungkan akun GoCardless miliknya sendiri.',
            'gym_stripe_not_connected' => 'Gym ini belum menghubungkan akun Stripe miliknya sendiri.',
            'gocardless_missing_access_token' => 'Akun yang terhubung tidak memiliki token akses.',
            'gocardless_missing_creditor_id' => 'Akun yang terhubung tidak memiliki identifier kreditur.',
            'stripe_missing_account_id' => 'Akun Stripe yang terhubung tidak memiliki ID akun.',
            'stripe_missing_access_token' => 'Akun Stripe yang terhubung tidak memiliki token akses.',
            'paypal_disabled' => 'PayPal dinonaktifkan secara global untuk gym ini.',
            'paypal_missing_credentials' => 'ID klien dan secret PayPal keduanya wajib diisi.',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'Data koneksi GoCardless tidak memiliki token akses. Sambungkan ulang akun gym ini.',
            'gocardless_missing_creditor_id' => 'Data koneksi GoCardless tidak memiliki ID kreditur. Sambungkan ulang akun gym ini.',
            'gocardless_pending' => 'Pengaturan akun GoCardless masih tertunda. Selesaikan onboarding di GoCardless sebelum menerima pembayaran.',
            'gocardless_additional_onboarding' => 'GoCardless sudah terhubung, tetapi masih diperlukan langkah onboarding tambahan sebelum pembayaran dapat dimulai.',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless sudah terhubung, tetapi akun ini masih belum memiliki identifier skema Direct Debit yang aktif.',
            'gocardless_in_review' => 'GoCardless masih meninjau verifikasi akun ini. Pembayaran akan aktif setelah disetujui.',
            'gocardless_more_details_required' => 'Akun GoCardless ini masih memerlukan detail onboarding tambahan sebelum pembayaran dapat dimulai.',
            'stripe_incomplete_record' => 'Data koneksi Stripe belum lengkap. Sambungkan ulang Stripe untuk gym ini.',
            'stripe_access_revoked' => 'Stripe menolak akses tersimpan untuk koneksi ini — akses tersebut berasal dari kumpulan kunci platform yang lama. Sambungkan ulang Stripe untuk gym ini.',
            'stripe_incomplete_setup' => 'Pengaturan akun Stripe belum lengkap. Selesaikan onboarding di Stripe sebelum menerima pembayaran.',
            'stripe_reported_reason' => 'Stripe melaporkan: :reason.',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => 'Mesin Biometrik',
                'description' => 'Pencocokan sidik jari dan deteksi duplikat melalui endpoint mesin khusus gym Anda.',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => 'Gunakan domain Anda sendiri untuk URL gym publik dan halaman masuk yang dilihat anggota.',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => 'Integrasi perbankan bisnis Inggris (UK).',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'Pemasaran email dan newsletter.',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'Sinkronisasi kelas dan jadwal.',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => 'Pengaturan Notifikasi',
        'js_required' => 'Halaman ini memerlukan JavaScript. Aktifkan dan muat ulang halaman untuk mengelola notifikasi staf.',
        'back' => 'Kembali ke pengaturan',
    ],
    'localization_page' => [
        'title' => 'Pengaturan Lokalisasi',
        'js_required' => 'Halaman ini memerlukan JavaScript. Aktifkan dan muat ulang halaman untuk mengelola pengaturan bahasa dan format.',
        'back' => 'Kembali ke pengaturan',
    ],
]);
