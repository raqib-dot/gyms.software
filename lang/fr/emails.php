<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Trop de codes PIN de manager erronés sur :till',
        'title' => 'Trop de codes PIN de manager erronés',
        'greeting' => 'Bonjour :name,',
        'staff_one_till' => ":name a saisi :count codes PIN de manager erronés aujourd'hui. Cette personne ne peut pas obtenir la validation d'un manager sur :till pendant :duration.",
        'staff_every_till' => ":name a saisi :count codes PIN de manager erronés aujourd'hui, le dernier sur :till. Cette personne ne peut obtenir la validation d'un manager sur aucune caisse pendant :duration.",
        'tablet' => ":count codes PIN de manager erronés ont été saisis aujourd'hui sur la tablette de :till. La tablette n'acceptera aucun code PIN de manager pendant :duration.",
        'tablet_device' => ":count codes PIN de manager erronés ont été saisis aujourd'hui sur la tablette de :till (identifiant de l'appareil : :device). La tablette n'acceptera aucun code PIN de manager pendant :duration.",
        'sales_still_work' => 'La caisse peut toujours encaisser des ventes.',
        'next_step' => "Si vous pensez que quelqu'un essaie de deviner le code PIN d'un manager, vérifiez qui était à la caisse. Le manager peut définir un nouveau code PIN de caisse sur sa page de profil.",
        'minutes' => '{1}1 minute|[2,*]:count minutes',
        'hours' => '{1}1 heure|[2,*]:count heures',
    ],
];
