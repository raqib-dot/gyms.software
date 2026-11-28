<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Troppi PIN manager errati su :till',
        'title' => 'Troppi PIN manager errati',
        'greeting' => 'Ciao :name,',
        'staff_one_till' => ":name ha inserito oggi :count PIN manager errati. Non potrà ottenere l'approvazione di un manager su :till per :duration.",
        'staff_every_till' => ":name ha inserito oggi :count PIN manager errati, l'ultimo su :till. Non potrà ottenere l'approvazione di un manager su nessuna cassa per :duration.",
        'tablet' => 'Oggi sono stati inseriti :count PIN manager errati sul tablet di :till. Il tablet non accetterà PIN manager per :duration.',
        'tablet_device' => 'Oggi sono stati inseriti :count PIN manager errati sul tablet di :till (ID dispositivo :device). Il tablet non accetterà PIN manager per :duration.',
        'sales_still_work' => 'La cassa può comunque registrare le vendite.',
        'next_step' => 'Se pensi che qualcuno stia cercando di indovinare il PIN di un manager, controlla chi era alla cassa. Il manager può impostare un nuovo PIN di cassa dalla sua pagina profilo.',
        'minutes' => '{1}1 minuto|[2,*]:count minuti',
        'hours' => '{1}1 ora|[2,*]:count ore',
    ],
];
