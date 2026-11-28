<?php

return array_replace_recursive(require __DIR__ . '/../en/emails.php', [
    'title' => 'メール',

    'scheduled_report' => [
        'subject' => 'ジムレポート: :name',
        'csv_note' => '{1}添付のCSVには、このレポート対象のジムが1件含まれています。|[2,*]添付のCSVには、このレポート対象の:count件すべてのジムが1行ずつ含まれています。',
        'filters' => 'フィルター: :summary',
        'open_report' => 'ライブレポートを開く',
        'footer' => 'このメールは、あなたのアドレスが「:name」スケジュールに登録されているため送信されています。ソフトウェア管理者であれば、レポート → ジムレポート → レポートのスケジュールからいつでも変更・停止できます。',
    ],

    'pos_manager_pin_lockout' => [
        'subject' => ':till でマネージャーPINの誤入力が多すぎます',
        'title' => 'マネージャーPINの誤入力が多すぎます',
        'greeting' => ':name 様',
        'staff_one_till' => ':name さんが今日、誤ったマネージャーPINを:count回入力しました。:duration の間、:till でマネージャーの承認を受けられません。',
        'staff_every_till' => ':name さんが今日、誤ったマネージャーPINを:count回入力しました（最後は :till）。:duration の間、どのレジでもマネージャーの承認を受けられません。',
        'tablet' => '今日、:till のタブレットで誤ったマネージャーPINが:count回入力されました。:duration の間、このタブレットはマネージャーPINを受け付けません。',
        'tablet_device' => '今日、:till のタブレット（デバイスID :device）で誤ったマネージャーPINが:count回入力されました。:duration の間、このタブレットはマネージャーPINを受け付けません。',
        'sales_still_work' => 'レジでの販売はこれまでどおり行えます。',
        'next_step' => '誰かがマネージャーのPINを推測しようとしていると思われる場合は、レジに誰がいたかを確認してください。マネージャーはプロフィールページで新しいレジ用PINを設定できます。',
        'minutes' => ':count分',
        'hours' => ':count時間',
    ],
]);
