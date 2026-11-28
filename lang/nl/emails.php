<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Te veel verkeerde manager-pincodes op :till',
        'title' => 'Te veel verkeerde manager-pincodes',
        'greeting' => 'Hallo :name,',
        'staff_one_till' => ':name heeft vandaag :count verkeerde manager-pincodes ingevoerd. Op :till krijgt deze persoon :duration lang geen goedkeuring van een manager.',
        'staff_every_till' => ':name heeft vandaag :count verkeerde manager-pincodes ingevoerd, de laatste op :till. Op geen enkele kassa krijgt deze persoon :duration lang goedkeuring van een manager.',
        'tablet' => 'Op de tablet bij :till zijn vandaag :count verkeerde manager-pincodes ingevoerd. De tablet accepteert :duration lang geen manager-pincode.',
        'tablet_device' => 'Op de tablet bij :till zijn vandaag :count verkeerde manager-pincodes ingevoerd (apparaat-ID :device). De tablet accepteert :duration lang geen manager-pincode.',
        'sales_still_work' => 'De kassa kan gewoon verkopen afrekenen.',
        'next_step' => 'Denk je dat iemand de pincode van een manager probeert te raden? Kijk dan wie er bij de kassa was. De manager kan op zijn profielpagina een nieuwe kassapincode instellen.',
        'minutes' => '{1}1 minuut|[2,*]:count minuten',
        'hours' => '{1}1 uur|[2,*]:count uur',
    ],
];
