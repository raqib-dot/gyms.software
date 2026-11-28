<?php

return array_replace_recursive(require __DIR__ . '/../en/owner_ui.php', [
    'user' => 'Usuario',
    'search' => [
        'placeholder_admin' => 'Buscar usuarios por nombre o correo...',
        'placeholder_staff' => 'Buscar miembros (prueba: class: yoga, plan: premium)',
        'hint' => 'Usa prefijos como class: y plan: para una búsqueda más precisa',
    ],
    'actions' => [
        'search' => 'Buscar',
    ],
    'aria' => [
        'toggle_navigation' => 'Alternar navegación',
        'collapse_sidebar' => 'Contraer barra lateral',
        'toggle_theme' => 'Cambiar tema',
    ],
    'notifications' => [
        'title' => 'Notificaciones',
        'unread_updates' => '{1} :count actualización sin leer|[2,*] :count actualizaciones sin leer',
        'caught_up' => 'Estás al día.',
        'open_support_inbox' => 'Abrir bandeja de soporte',
        'open_member_support_inbox' => 'Abrir bandeja de soporte de miembros',
        'open_support_tickets' => 'Abrir tickets de soporte',
        'notification_settings' => 'Configuración de notificaciones',
    ],
    'quick_add' => [
        'label' => 'Añadir rápido',
        'add_gym' => 'Añadir gimnasio',
        'add_package' => 'Añadir paquete',
        'add_user' => 'Añadir usuario',
        'add_member' => 'Añadir miembro',
        'schedule_class' => 'Programar clase',
    ],
    'account' => [
        'my_profile' => 'Mi perfil',
        'settings' => 'Configuración',
        'sign_out' => 'Cerrar sesión',
    ],
]);
