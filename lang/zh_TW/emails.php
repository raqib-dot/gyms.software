<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => '電子郵件',

    'scheduled_report' => [
        'subject' => '健身房報表：:name',
        'csv_note' => '{1}附件的 CSV 檔案包含此報表中的 1 間健身房。|[2,*]附件的 CSV 檔案包含此報表中所有 :count 間健身房，每間各一列。',
        'filters' => '篩選條件：:summary',
        'open_report' => '開啟即時報表',
        'footer' => '您收到此郵件是因為您的電子郵件地址已加入「:name」排程。任何系統管理員皆可至「報表 → 健身房報表 → 排程報表」變更或停止此排程。',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => ':till 輸錯經理 PIN 次數過多',
        'title' => '輸錯經理 PIN 次數過多',
        'greeting' => ':name，您好：',
        'staff_one_till' => ':name 今天輸錯了 :count 次經理 PIN。在 :duration 內，此人無法在 :till 取得經理核准。',
        'staff_every_till' => ':name 今天輸錯了 :count 次經理 PIN，最後一次在 :till。在 :duration 內，此人無法在任何收銀台取得經理核准。',
        'tablet' => '今天 :till 的平板電腦上輸錯了 :count 次經理 PIN。在 :duration 內，這台平板電腦不會接受經理 PIN。',
        'tablet_device' => '今天 :till 的平板電腦（裝置 ID :device）上輸錯了 :count 次經理 PIN。在 :duration 內，這台平板電腦不會接受經理 PIN。',
        'sales_still_work' => '收銀台仍可正常銷售。',
        'next_step' => '如果您認為有人在猜測經理的 PIN，請查看當時誰在收銀台。該經理可以在個人檔案頁面設定新的收銀 PIN。',
        'minutes' => ':count 分鐘',
        'hours' => ':count 小時',
    ],
]);
