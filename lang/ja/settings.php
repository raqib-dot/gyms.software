<?php

return array_replace_recursive(require __DIR__ . '/../en/settings.php', [
    'title' => '設定',
    'gym' => [
        'title' => 'ジム設定',
        'subtitle' => 'ジムの基本情報と設定を管理します',
        'default_language' => 'デフォルト言語',
    ],
    'profile' => [
        'title' => 'マイプロフィール',
        'subtitle' => '個人情報と設定を管理します',
        'preferred_language' => '優先言語',
    ],
    'integration' => [
        'statuses' => [
            'not_connected' => '未接続',
            'setup_required' => 'セットアップが必要です',
            'reconnect_required' => '再接続が必要です',
            'setup_pending' => 'セットアップ保留中',
            'connected' => '接続済み',
            'verification_in_review' => '確認審査中',
            'needs_credentials' => '認証情報が必要です',
            'credentials_set' => '認証情報を設定済み (:environment)',
        ],
        'providers' => [
            'gocardless' => [
                'name' => 'GoCardless',
                'description' => '公開チェックアウト、メンバー請求、キオスクでの電話対応の口座振替に対応します。',
                'experience' => 'リモート口座振替',
                'mode' => 'リモート + 電話対応',
            ],
            'stripe' => [
                'name' => 'Stripe',
                'description' => 'キオスク登録やスタッフ対応の支払いポイントでの対面カード決済に対応します。',
                'experience' => '対面カード決済',
                'mode' => '対面決済',
            ],
            'paypal' => [
                'name' => 'PayPal',
                'description' => '公開ウェブサイトとメンバーセルフサービス画面でのリモートチェックアウト専用です。',
                'experience' => 'リモートウォレット決済',
                'mode' => 'リモート専用',
            ],
        ],
        'surface_labels' => [
            'public_website' => '公開ウェブサイト',
            'member_portal' => 'メンバーポータル',
            'kiosk_handoff' => 'キオスク電話対応',
            'customer_present' => '対面',
            'remote_only' => 'リモート専用',
        ],
        'surface_reasons' => [
            'stripe_remote_or_terminal' => 'Stripeはリモート画面での非対面チェックアウトと、端末での対面カード決済の両方に対応しています。',
            'paypal_remote_only' => 'PayPalはキオスク登録端末では意図的に除外されています。',
        ],
        'issues' => [
            'billing_storage_unavailable' => 'このノードでは請求接続の保存機能がまだ利用できません。',
            'platform_gocardless_oauth_incomplete' => 'プラットフォームパートナーのOAuth設定がまだ管理者による設定を必要としています。',
            'platform_stripe_oauth_incomplete' => 'プラットフォームStripeパートナーのOAuth設定がまだ管理者による設定を必要としています。',
            'gym_gocardless_not_connected' => 'このジムはまだ自分のGoCardlessアカウントを接続していません。',
            'gym_stripe_not_connected' => 'このジムはまだ自分のStripeアカウントを接続していません。',
            'gocardless_missing_access_token' => '接続済みアカウントにアクセストークンがありません。',
            'gocardless_missing_creditor_id' => '接続済みアカウントに債権者識別子がありません。',
            'stripe_missing_account_id' => '接続済みのStripeアカウントにアカウントIDがありません。',
            'stripe_missing_access_token' => '接続済みのStripeアカウントにアクセストークンがありません。',
            'paypal_disabled' => 'このジムではPayPalが全体的に無効になっています。',
            'paypal_missing_credentials' => 'PayPalのクライアントIDとシークレットの両方が必要です。',
        ],
        'verification_messages' => [
            'gocardless_missing_access_token' => 'GoCardlessの接続情報にアクセストークンがありません。このジムアカウントを再接続してください。',
            'gocardless_missing_creditor_id' => 'GoCardlessの接続情報に債権者IDがありません。このジムアカウントを再接続してください。',
            'gocardless_pending' => 'GoCardlessアカウントのセットアップはまだ保留中です。支払いを受け付ける前にGoCardless側でオンボーディングを完了してください。',
            'gocardless_additional_onboarding' => 'GoCardlessは接続済みですが、支払いを開始する前に追加のオンボーディング手順が必要です。',
            'gocardless_no_active_scheme_identifiers' => 'GoCardlessは接続済みですが、このアカウントにはまだ有効な口座振替スキーム識別子がありません。',
            'gocardless_in_review' => 'GoCardlessはこのアカウントの確認審査を継続しています。承認後に支払いが有効になります。',
            'gocardless_more_details_required' => 'このGoCardlessアカウントは、支払いを開始する前に追加のオンボーディング情報がまだ必要です。',
            'stripe_incomplete_record' => 'Stripeの接続情報が不完全です。このジムのStripeを再接続してください。',
            'stripe_access_revoked' => 'Stripeはこの接続で保存されているアクセス情報を拒否しました。古いプラットフォームキーのものです。このジムのStripeを再接続してください。',
            'stripe_incomplete_setup' => 'Stripeアカウントのセットアップが未完了です。支払いを受け付ける前にStripe側でオンボーディングを完了してください。',
            'stripe_reported_reason' => 'Stripeからの報告: :reason',
        ],
        'other_integrations' => [
            'biometric_engine' => [
                'name' => '生体認証エンジン',
                'description' => 'ジムごとのエンジンエンドポイントによる指紋照合と重複検出です。',
            ],
            'byod' => [
                'name' => 'BYOD',
                'description' => '公開ジムURLとメンバー向けサインインページに自前のドメインを使用できます。',
            ],
            'tide_banking' => [
                'name' => 'Tide Banking',
                'description' => '英国向けビジネスバンキング連携です。',
            ],
            'mailchimp' => [
                'name' => 'Mailchimp',
                'description' => 'メールマーケティングとニュースレターです。',
            ],
            'google_calendar' => [
                'name' => 'Google Calendar',
                'description' => 'クラスとスケジュールの同期です。',
            ],
        ],
    ],
    'notifications_page' => [
        'title' => '通知設定',
        'js_required' => 'このページにはJavaScriptが必要です。有効にして再読み込みすると、スタッフ通知を管理できます。',
        'back' => '設定に戻る',
    ],
    'localization_page' => [
        'title' => 'ローカライズ設定',
        'js_required' => 'このページにはJavaScriptが必要です。有効にして再読み込みすると、言語とフォーマットの設定を管理できます。',
        'back' => '設定に戻る',
    ],
]);
