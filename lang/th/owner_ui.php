<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'ผู้ใช้',
    'search' => [
        'placeholder_admin' => 'ค้นหาผู้ใช้ตามชื่อหรืออีเมล...',
        'placeholder_staff' => 'ค้นหาสมาชิก (ลองใช้: class: yoga, plan: premium)',
        'hint' => 'ใช้คำนำหน้าเช่น class: และ plan: เพื่อค้นหาแบบเจาะจง',
    ],
    'actions' => [
        'search' => 'ค้นหา',
    ],
    'aria' => [
        'toggle_navigation' => 'สลับการนำทาง',
        'collapse_sidebar' => 'ย่อแถบด้านข้าง',
        'toggle_theme' => 'สลับธีม',
    ],
    'notifications' => [
        'title' => 'การแจ้งเตือน',
        'unread_updates' => '{1} มีการอัปเดตที่ยังไม่ได้อ่าน :count รายการ|[2,*] มีการอัปเดตที่ยังไม่ได้อ่าน :count รายการ',
        'caught_up' => 'คุณอ่านครบทุกรายการแล้ว',
        'open_support_inbox' => 'เปิดกล่องข้อความฝ่ายสนับสนุน',
        'open_member_support_inbox' => 'เปิดกล่องข้อความสนับสนุนสมาชิก',
        'open_support_tickets' => 'เปิดตั๋วการสนับสนุน',
        'notification_settings' => 'การตั้งค่าการแจ้งเตือน',
    ],
    'quick_add' => [
        'label' => 'เพิ่มด่วน',
        'add_gym' => 'เพิ่มยิม',
        'add_package' => 'เพิ่มแพ็กเกจ',
        'add_user' => 'เพิ่มผู้ใช้',
        'add_member' => 'เพิ่มสมาชิก',
        'schedule_class' => 'กำหนดตารางคลาส',
    ],
    'account' => [
        'my_profile' => 'โปรไฟล์ของฉัน',
        'settings' => 'การตั้งค่า',
        'sign_out' => 'ออกจากระบบ',
    ],
]);
