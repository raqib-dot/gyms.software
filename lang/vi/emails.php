<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => 'Email',

    'scheduled_report' => [
        'subject' => 'Báo cáo phòng gym: :name',
        'csv_note' => '{1}Tệp CSV đính kèm có một phòng gym trong báo cáo này.|[2,*]Tệp CSV đính kèm có tất cả :count phòng gym trong báo cáo này, mỗi phòng gym một dòng.',
        'filters' => 'Bộ lọc: :summary',
        'open_report' => 'Mở báo cáo trực tiếp',
        'footer' => 'Bạn nhận được email này vì địa chỉ của bạn có trong lịch ":name". Bất kỳ quản trị viên phần mềm nào cũng có thể thay đổi hoặc dừng lịch này trong mục Báo cáo → Báo cáo phòng gym → Lên lịch báo cáo.',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => 'Nhập sai mã PIN quản lý quá nhiều lần tại :till',
        'title' => 'Nhập sai mã PIN quản lý quá nhiều lần',
        'greeting' => 'Xin chào :name,',
        'staff_one_till' => 'Hôm nay :name đã nhập sai mã PIN quản lý :count lần. Người này không thể được quản lý duyệt tại :till trong :duration.',
        'staff_every_till' => 'Hôm nay :name đã nhập sai mã PIN quản lý :count lần, lần cuối tại :till. Người này không thể được quản lý duyệt tại bất kỳ quầy thu ngân nào trong :duration.',
        'tablet' => 'Hôm nay đã có :count lần nhập sai mã PIN quản lý trên máy tính bảng tại :till. Máy tính bảng này sẽ không nhận mã PIN quản lý trong :duration.',
        'tablet_device' => 'Hôm nay đã có :count lần nhập sai mã PIN quản lý trên máy tính bảng tại :till (mã thiết bị :device). Máy tính bảng này sẽ không nhận mã PIN quản lý trong :duration.',
        'sales_still_work' => 'Quầy thu ngân vẫn bán hàng bình thường.',
        'next_step' => 'Nếu bạn nghĩ có người đang đoán mã PIN của quản lý, hãy kiểm tra xem ai đã ở quầy thu ngân. Người quản lý có thể đặt mã PIN thu ngân mới trên trang hồ sơ của họ.',
        'minutes' => ':count phút',
        'hours' => ':count giờ',
    ],
]);
