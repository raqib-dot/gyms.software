<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => '사용자',
    'search' => [
        'placeholder_admin' => '이름 또는 이메일로 사용자 검색...',
        'placeholder_staff' => '회원 검색 (예: class: yoga, plan: premium)',
        'hint' => 'class: 및 plan: 같은 접두사를 사용해 세부 검색을 할 수 있습니다',
    ],
    'actions' => [
        'search' => '검색',
    ],
    'aria' => [
        'toggle_navigation' => '내비게이션 전환',
        'collapse_sidebar' => '사이드바 접기',
        'toggle_theme' => '테마 전환',
    ],
    'notifications' => [
        'title' => '알림',
        'unread_updates' => '{1} 읽지 않은 업데이트 :count개|[2,*] 읽지 않은 업데이트 :count개',
        'caught_up' => '모든 알림을 확인했습니다.',
        'open_support_inbox' => '지원 받은메일함 열기',
        'open_member_support_inbox' => '회원 지원 받은메일함 열기',
        'open_support_tickets' => '지원 티켓 열기',
        'notification_settings' => '알림 설정',
    ],
    'quick_add' => [
        'label' => '빠른 추가',
        'add_gym' => '체육관 추가',
        'add_package' => '패키지 추가',
        'add_user' => '사용자 추가',
        'add_member' => '회원 추가',
        'schedule_class' => '클래스 일정 추가',
    ],
    'account' => [
        'my_profile' => '내 프로필',
        'settings' => '설정',
        'sign_out' => '로그아웃',
    ],
]);
