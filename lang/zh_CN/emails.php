<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => '邮件',

    'scheduled_report' => [
        'subject' => '健身房报表：:name',
        'csv_note' => '{1}附件CSV中包含本报表的这一家健身房。|[2,*]附件CSV中包含本报表全部 :count 家健身房，每家一行。',
        'filters' => '筛选条件：:summary',
        'open_report' => '打开在线报表',
        'footer' => '您收到此邮件是因为您的地址在“:name”的发送计划中。任何软件管理员都可以在“报表 → 健身房报表 → 计划报表”中更改或停止此计划。',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => ':till 输错经理 PIN 次数过多',
        'title' => '输错经理 PIN 次数过多',
        'greeting' => ':name，您好：',
        'staff_one_till' => ':name 今天输错了 :count 次经理 PIN。在 :duration 内，此人无法在 :till 获得经理批准。',
        'staff_every_till' => ':name 今天输错了 :count 次经理 PIN，最后一次在 :till。在 :duration 内，此人无法在任何收银台获得经理批准。',
        'tablet' => '今天 :till 的平板电脑上输错了 :count 次经理 PIN。在 :duration 内，这台平板电脑不会接受经理 PIN。',
        'tablet_device' => '今天 :till 的平板电脑（设备 ID :device）上输错了 :count 次经理 PIN。在 :duration 内，这台平板电脑不会接受经理 PIN。',
        'sales_still_work' => '收银台仍可正常销售。',
        'next_step' => '如果您认为有人在猜测经理的 PIN，请查看当时谁在收银台。该经理可以在个人资料页面设置新的收银 PIN。',
        'minutes' => ':count 分钟',
        'hours' => ':count 小时',
    ],
]);
