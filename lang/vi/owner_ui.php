<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Người dùng',
    'search' => [
        'placeholder_admin' => 'Tìm người dùng theo tên hoặc email...',
        'placeholder_staff' => 'Tìm hội viên (thử: class: yoga, plan: premium)',
        'hint' => 'Dùng tiền tố như class: và plan: để tìm kiếm có mục tiêu',
    ],
    'actions' => [
        'search' => 'Tìm kiếm',
    ],
    'aria' => [
        'toggle_navigation' => 'Bật/tắt điều hướng',
        'collapse_sidebar' => 'Thu gọn thanh bên',
        'toggle_theme' => 'Bật/tắt giao diện',
    ],
    'notifications' => [
        'title' => 'Thông báo',
        'unread_updates' => '{1} :count cập nhật chưa đọc|[2,*] :count cập nhật chưa đọc',
        'caught_up' => 'Bạn đã xem hết thông báo.',
        'open_support_inbox' => 'Mở hộp thư hỗ trợ',
        'open_member_support_inbox' => 'Mở hộp thư hỗ trợ hội viên',
        'open_support_tickets' => 'Mở phiếu hỗ trợ',
        'notification_settings' => 'Cài đặt thông báo',
    ],
    'quick_add' => [
        'label' => 'Thêm nhanh',
        'add_gym' => 'Thêm phòng gym',
        'add_package' => 'Thêm gói',
        'add_user' => 'Thêm người dùng',
        'add_member' => 'Thêm hội viên',
        'schedule_class' => 'Lên lịch lớp học',
    ],
    'account' => [
        'my_profile' => 'Hồ sơ của tôi',
        'settings' => 'Cài đặt',
        'sign_out' => 'Đăng xuất',
    ],
]);
