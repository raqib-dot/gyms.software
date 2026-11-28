<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Demasiados PIN de gerente incorrectos en :till',
        'title' => 'Demasiados PIN de gerente incorrectos',
        'greeting' => 'Hola, :name:',
        'staff_one_till' => ':name ha introducido hoy :count PIN de gerente incorrectos. No podrá obtener la aprobación de un gerente en :till durante :duration.',
        'staff_every_till' => ':name ha introducido hoy :count PIN de gerente incorrectos, el último en :till. No podrá obtener la aprobación de un gerente en ninguna caja durante :duration.',
        'tablet' => 'Hoy se han introducido :count PIN de gerente incorrectos en la tableta de :till. La tableta no aceptará ningún PIN de gerente durante :duration.',
        'tablet_device' => 'Hoy se han introducido :count PIN de gerente incorrectos en la tableta de :till (ID del dispositivo :device). La tableta no aceptará ningún PIN de gerente durante :duration.',
        'sales_still_work' => 'La caja puede seguir cobrando ventas.',
        'next_step' => 'Si crees que alguien intenta adivinar el PIN de un gerente, comprueba quién estaba en la caja. El gerente puede poner un PIN de caja nuevo en su página de perfil.',
        'minutes' => '{1}1 minuto|[2,*]:count minutos',
        'hours' => '{1}1 hora|[2,*]:count horas',
    ],
];
