<?php

return [
    'title' => 'Emails',

    'pos_manager_pin_lockout' => [
        'subject' => 'Muitos PINs de gerente incorretos em :till',
        'title' => 'Muitos PINs de gerente incorretos',
        'greeting' => 'Olá, :name,',
        'staff_one_till' => ':name digitou :count PINs de gerente incorretos hoje. Essa pessoa não pode obter a aprovação de um gerente em :till por :duration.',
        'staff_every_till' => ':name digitou :count PINs de gerente incorretos hoje, o último em :till. Essa pessoa não pode obter a aprovação de um gerente em nenhum caixa por :duration.',
        'tablet' => ':count PINs de gerente incorretos foram digitados hoje no tablet de :till. O tablet não vai aceitar PIN de gerente por :duration.',
        'tablet_device' => ':count PINs de gerente incorretos foram digitados hoje no tablet de :till (ID do dispositivo :device). O tablet não vai aceitar PIN de gerente por :duration.',
        'sales_still_work' => 'O caixa continua registrando vendas normalmente.',
        'next_step' => 'Se você acha que alguém está tentando adivinhar o PIN de um gerente, veja quem estava no caixa. O gerente pode definir um novo PIN de caixa na página de perfil dele.',
        'minutes' => '{1}1 minuto|[2,*]:count minutos',
        'hours' => '{1}1 hora|[2,*]:count horas',
    ],
];
