<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'ユーザー',
    'search' => [
        'placeholder_admin' => '名前またはメールアドレスでユーザーを検索...',
        'placeholder_staff' => 'メンバーを検索 (例: class: yoga, plan: premium)',
        'hint' => 'class: や plan: のようなプレフィックスで絞り込み検索できます',
    ],
    'actions' => [
        'search' => '検索',
    ],
    'aria' => [
        'toggle_navigation' => 'ナビゲーションの切り替え',
        'collapse_sidebar' => 'サイドバーを折りたたむ',
        'toggle_theme' => 'テーマの切り替え',
    ],
    'notifications' => [
        'title' => '通知',
        'unread_updates' => '{1} 未読の更新が:count件|[2,*] 未読の更新が:count件',
        'caught_up' => 'すべて確認済みです。',
        'open_support_inbox' => 'サポート受信箱を開く',
        'open_member_support_inbox' => 'メンバーサポート受信箱を開く',
        'open_support_tickets' => 'サポートチケットを開く',
        'notification_settings' => '通知設定',
    ],
    'quick_add' => [
        'label' => 'クイック追加',
        'add_gym' => 'ジムを追加',
        'add_package' => 'パッケージを追加',
        'add_user' => 'ユーザーを追加',
        'add_member' => 'メンバーを追加',
        'schedule_class' => 'クラスをスケジュール',
    ],
    'account' => [
        'my_profile' => 'マイプロフィール',
        'settings' => '設定',
        'sign_out' => 'サインアウト',
    ],
]);
