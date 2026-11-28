<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => '用户',
    'search' => [
        'placeholder_admin' => '按姓名或邮箱搜索用户……',
        'placeholder_staff' => '搜索会员（例如：class: yoga、plan: premium）',
        'hint' => '可使用 class: 和 plan: 等前缀进行精确搜索',
    ],
    'actions' => [
        'search' => '搜索',
    ],
    'aria' => [
        'toggle_navigation' => '切换导航',
        'collapse_sidebar' => '收起侧边栏',
        'toggle_theme' => '切换主题',
    ],
    'notifications' => [
        'title' => '通知',
        'unread_updates' => '{1} :count 条未读更新|[2,*] :count 条未读更新',
        'caught_up' => '暂无新消息。',
        'open_support_inbox' => '打开支持收件箱',
        'open_member_support_inbox' => '打开会员支持收件箱',
        'open_support_tickets' => '打开支持工单',
        'notification_settings' => '通知设置',
    ],
    'quick_add' => [
        'label' => '快速添加',
        'add_gym' => '添加健身房',
        'add_package' => '添加套餐',
        'add_user' => '添加用户',
        'add_member' => '添加会员',
        'schedule_class' => '安排课程',
    ],
    'account' => [
        'my_profile' => '我的资料',
        'settings' => '设置',
        'sign_out' => '退出登录',
    ],
]);
