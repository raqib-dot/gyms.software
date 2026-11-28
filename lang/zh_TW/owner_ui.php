<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => '使用者',
    'search' => [
        'placeholder_admin' => '依姓名或電子郵件搜尋使用者……',
        'placeholder_staff' => '搜尋會員（例如：class: yoga、plan: premium）',
        'hint' => '可使用 class: 及 plan: 等前綴進行精準搜尋',
    ],
    'actions' => [
        'search' => '搜尋',
    ],
    'aria' => [
        'toggle_navigation' => '切換導覽選單',
        'collapse_sidebar' => '收合側邊欄',
        'toggle_theme' => '切換主題',
    ],
    'notifications' => [
        'title' => '通知',
        'unread_updates' => '{1} :count 則未讀通知|[2,*] :count 則未讀通知',
        'caught_up' => '目前沒有新通知。',
        'open_support_inbox' => '開啟客服信箱',
        'open_member_support_inbox' => '開啟會員客服信箱',
        'open_support_tickets' => '開啟支援工單',
        'notification_settings' => '通知設定',
    ],
    'quick_add' => [
        'label' => '快速新增',
        'add_gym' => '新增健身房',
        'add_package' => '新增方案',
        'add_user' => '新增使用者',
        'add_member' => '新增會員',
        'schedule_class' => '排定課程',
    ],
    'account' => [
        'my_profile' => '我的個人資料',
        'settings' => '設定',
        'sign_out' => '登出',
    ],
]);
