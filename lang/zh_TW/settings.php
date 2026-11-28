<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => '設定',
    'gym' => [
        'title' => '健身房設定',
        'subtitle' => '管理您健身房的基本資訊與設定',
        'default_language' => '預設語言',
    ],
    'profile' => [
        'title' => '我的個人資料',
        'subtitle' => '管理您的個人資訊與設定',
        'preferred_language' => '偏好語言',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => '尚未連結',
            'setup_required' => '需要設定',
            'reconnect_required' => '需要重新連結',
            'setup_pending' => '設定處理中',
            'connected' => '已連結',
            'verification_in_review' => '審核中',
            'needs_credentials' => '需要憑證資訊',
            'credentials_set' => '已設定憑證（:environment）',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => '用於公開結帳、會員帳務與自助服務機電話轉接的直接扣款服務。',
                'experience' => '遠端銀行扣款',
                'mode' => '遠端＋電話轉接',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => '用於自助服務機註冊及員工操作付款點的當面刷卡收款。',
                'experience' => '當面刷卡收款',
                'mode' => '當面收款',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => '僅供公開網站及會員自助服務頁面使用的遠端結帳方式。',
                'experience' => '遠端電子錢包結帳',
                'mode' => '僅限遠端',
            ],
        ],
        'surface_labels' => [
            'public_website' => '公開網站',
            'member_portal' => '會員專區',
            'kiosk_handoff' => '自助服務機轉接',
            'customer_present' => '當面收款',
            'remote_only' => '僅限遠端',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripe 支援遠端非當面結帳，也支援終端機當面刷卡收款。',
            'paypal_remote_only' => 'PayPal 依設計不適用於自助服務機的註冊終端機。',
        ],
        'issues' => [
            'billing_storage_unavailable' => '此節點目前尚未提供帳務連線儲存功能。',
            'platform_gocardless_oauth_incomplete' => '平台合作夥伴的 OAuth 設定仍需管理員完成。',
            'platform_stripe_oauth_incomplete' => '平台 Stripe 合作夥伴的 OAuth 設定仍需管理員完成。',
            'gym_gocardless_not_connected' => '此健身房尚未連結自己的 GoCardless 帳戶。',
            'gym_stripe_not_connected' => '此健身房尚未連結自己的 Stripe 帳戶。',
            'gocardless_missing_access_token' => '已連結的帳戶缺少存取權杖（access token）。',
            'gocardless_missing_creditor_id' => '已連結的帳戶缺少債權人識別碼（creditor ID）。',
            'stripe_missing_account_id' => '已連結的 Stripe 帳戶缺少帳戶 ID。',
            'stripe_missing_access_token' => '已連結的 Stripe 帳戶缺少存取權杖（access token）。',
            'paypal_disabled' => '此健身房已全域停用 PayPal。',
            'paypal_missing_credentials' => 'PayPal 的客戶端 ID 與密鑰皆為必填。',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardless 連線紀錄缺少存取權杖，請重新連結此健身房帳戶。',
            'gocardless_missing_creditor_id' => 'GoCardless 連線紀錄缺少債權人 ID，請重新連結此健身房帳戶。',
            'gocardless_pending' => 'GoCardless 帳戶設定仍在處理中，請先於 GoCardless 完成導入流程後再收款。',
            'gocardless_additional_onboarding' => 'GoCardless 已連結，但仍需完成其他導入步驟才能開始收款。',
            'gocardless_no_active_scheme_identifiers' => 'GoCardless 已連結，但此帳戶目前尚無有效的直接扣款方案識別碼。',
            'gocardless_in_review' => 'GoCardless 仍在審核此帳戶的驗證資料，核准後即可解鎖付款功能。',
            'gocardless_more_details_required' => '此 GoCardless 帳戶仍需補齊額外的導入資訊才能開始收款。',
            'stripe_incomplete_record' => 'Stripe 連線紀錄不完整，請為此健身房重新連結 Stripe。',
            'stripe_access_revoked' => 'Stripe 已拒絕此連線儲存的存取權限——該權限屬於舊版平台金鑰，請為此健身房重新連結 Stripe。',
            'stripe_incomplete_setup' => 'Stripe 帳戶設定尚未完成，請先於 Stripe 完成導入流程後再收款。',
            'stripe_reported_reason' => 'Stripe 回報原因：:reason。',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => '生物辨識引擎',
                'description' => '透過您各健身房專屬的引擎端點進行指紋比對與重複偵測。',
            ],
            'byod' => [
                'name' => '自訂網域',
                'description' => '為您的公開健身房網址與會員登入頁面套用自有網域。',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => '英國商業銀行整合服務。',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => '電子郵件行銷與電子報。',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => '課程與課表同步。',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => '通知設定',
        'js_required' => '此頁面需要啟用 JavaScript。請開啟後重新整理，即可管理員工通知設定。',
        'back' => '返回設定',
    ],
    'localization_page' => [
        'title' => '在地化設定',
        'js_required' => '此頁面需要啟用 JavaScript。請開啟後重新整理，即可管理語言與格式設定。',
        'back' => '返回設定',
    ],
]);
