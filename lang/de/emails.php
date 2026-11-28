<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Zu viele falsche Manager-PINs an :till',
        'title' => 'Zu viele falsche Manager-PINs',
        'greeting' => 'Hallo :name,',
        'staff_one_till' => ':name hat heute :count falsche Manager-PINs eingegeben. An :till bekommt diese Person :duration lang keine Freigabe durch einen Manager.',
        'staff_every_till' => ':name hat heute :count falsche Manager-PINs eingegeben, die letzte an :till. An keiner Kasse bekommt diese Person :duration lang eine Freigabe durch einen Manager.',
        'tablet' => 'Am Tablet an :till wurden heute :count falsche Manager-PINs eingegeben. Das Tablet nimmt :duration lang keine Manager-PIN an.',
        'tablet_device' => 'Am Tablet an :till wurden heute :count falsche Manager-PINs eingegeben (Geräte-ID :device). Das Tablet nimmt :duration lang keine Manager-PIN an.',
        'sales_still_work' => 'An der Kasse kann weiterhin verkauft werden.',
        'next_step' => 'Wenn Sie vermuten, dass jemand die PIN eines Managers errät, prüfen Sie, wer an der Kasse war. Der Manager kann auf seiner Profilseite eine neue Kassen-PIN festlegen.',
        'minutes' => '{1}1 Minute|[2,*]:count Minuten',
        'hours' => '{1}1 Stunde|[2,*]:count Stunden',
    ],
];
