<?php

return [
    'title' => 'Control de acceso en la nube para gimnasios | gyms.software',
    'description' => 'Protege la entrada de tu gimnasio con PIN, QR, huella dactilar y RFID. Gestiona las reglas de acceso, revisa las fotos de entrada y consulta quién está dentro desde un panel en la nube.',
    'featuresLabel' => 'Funciones de control de acceso',
    'hero' => [
        'eyebrow' => 'Funciones',
        'title' => 'Control de acceso en la nube',
        'highlight' => '',
        'subtitle' => 'Entrada segura.',
        'accent' => 'Acceso más inteligente.',
        'body' => 'Accede con PIN, QR, huella dactilar o RFID en el torno. Cada entrada captura una foto para que puedas compararla con la foto registrada del socio y detectar antes las membresías compartidas.',
        'cta' => 'Comenzar prueba de 14 días',
        'notes' => [
            0 => 'Sin gastos de configuración',
            1 => 'Compatible con tornos',
            2 => 'Seguimiento de actividad en directo',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Acceso con PIN',
            'body' => 'Entrada segura con códigos PIN personales',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Acceso con QR',
            'body' => 'Escanea los códigos QR de los socios desde la aplicación',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Huella dactilar',
            'body' => 'Acceso biométrico con huella dactilar',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Acerca tu tarjeta o llavero RFID y entra',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integración con tornos',
            'body' => 'Conecta tornos y dispositivos de acceso compatibles',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Fotos de entrada',
            'body' => 'Captura una foto en cada entrada',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Quién está dentro',
            'body' => 'Consulta quién está en tus instalaciones en tiempo real',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Reglas de acceso',
            'body' => 'Define reglas, límites y permisos',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Control sencillo, visibilidad completa',
            'title' => 'Controla cada entrada',
            'highlight' => 'desde un único panel.',
            'body' => 'Gestiona puntos de acceso, entradas en directo, asistencia y seguridad en un solo lugar. Consulta quién entra y sale, supervisa los intentos denegados y obtén una visión completa de tus instalaciones en tiempo real.',
            'bullets' => [
                0 => 'Registro de entradas en directo y seguimiento de actividad',
                1 => 'Gestiona varios puntos de acceso y centros',
                2 => 'Consulta las fotos de los socios y el método de acceso',
                3 => 'Supervisa los intentos denegados y las alertas de seguridad',
                4 => 'Accede desde cualquier lugar y dispositivo',
            ],
            'link' => 'Descubre cómo funciona',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Varios métodos de acceso',
            'title' => 'Admite todos los métodos de acceso.',
            'body' => 'Ofrece a tus socios formas flexibles y seguras de entrar en tus instalaciones, todas gestionadas desde un mismo sistema.',
            'bullets' => [
                0 => 'Códigos PIN para socios y personal',
                1 => 'Códigos QR desde la aplicación del socio o pases impresos',
                2 => 'Acceso rápido y seguro con huella dactilar',
                3 => 'Tarjetas, llaveros o pulseras RFID',
            ],
            'link' => 'Explorar el control de acceso',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Acceso con PIN',
                    'body' => 'Códigos PIN únicos para socios y personal',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Acceso con código QR',
                    'body' => 'Escanea desde la aplicación del socio o pases impresos',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Acceso con huella dactilar',
                    'body' => 'Entrada biométrica rápida y segura',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Acceso con RFID',
                    'body' => 'Acerca una tarjeta, un llavero o una pulsera',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Reglas inteligentes',
            'title' => 'Reglas de acceso que funcionan automáticamente.',
            'body' => 'Configura reglas y permisos para controlar quién puede entrar, cuándo y dónde. El sistema comprueba el estado de la membresía, los límites de visitas y mucho más.',
            'bullets' => [
                0 => 'Comprueba la validez de la membresía',
                1 => 'Define los días y horarios permitidos',
                2 => 'Controla los límites de visitas',
                3 => 'Gestiona el acceso según el plan de membresía',
            ],
            'link' => 'Explorar las reglas de acceso',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Validez de la membresía',
                    'body' => 'Solo pueden entrar los socios con membresías activas',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Horarios permitidos',
                    'body' => 'Define los horarios y días de entrada',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Límites de visitas',
                    'body' => 'Controla con qué frecuencia pueden entrar los socios',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Niveles de acceso',
                    'body' => 'Reglas distintas para cada plan de membresía',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Evita que se compartan las membresías',
            'title' => 'Una foto en cada entrada.',
            'body' => 'Cada registro de entrada captura una imagen en directo para que tu equipo la compare con la foto registrada del socio. Detecta las membresías compartidas y los accesos no autorizados para proteger tu negocio y garantizar un uso justo.',
            'bullets' => [
                0 => 'Captura automática de fotos al entrar',
                1 => 'Revisa la imagen junto a la foto registrada',
                2 => 'Detecta las membresías compartidas',
                3 => 'Consulta las fotos de entrada en tu panel',
            ],
            'link' => 'Más información',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Vista de las instalaciones en directo',
            'title' => 'Panel en tiempo real de quién está dentro.',
            'body' => 'Consulta exactamente quién está ahora en tus instalaciones, con la hora de entrada, el método de acceso y el centro. Mantén informado a tu equipo y protege a tus socios.',
            'bullets' => [
                0 => 'Asistencia de socios en directo',
                1 => 'Horarios de entrada y métodos de acceso',
                2 => 'Aforo y estado de los puntos de acceso',
            ],
            'link' => 'Ver demostración en directo',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flexible para cualquier configuración',
            'title' => 'Control de acceso para cualquier negocio.',
            'body' => 'Tanto si gestionas un gimnasio como varios centros o necesitas acceso 24/7, gyms.software tiene lo que necesitas.',
            'bullets' => [
                0 => 'Instalaciones con un solo centro',
                1 => 'Gimnasios conectados con varios centros',
                2 => 'Acceso flexible para socios 24/7',
            ],
            'link' => 'Ver todas las soluciones',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Un solo centro',
            'body' => 'Ideal para gimnasios y estudios independientes.',
            'bullets' => [
                0 => '1 centro',
                1 => 'Todos los métodos de acceso',
                2 => 'Un panel conectado',
            ],
        ],
        1 => [
            'title' => 'Varios centros',
            'body' => 'Gestiona varios centros desde una sola plataforma.',
            'bullets' => [
                0 => 'Centros conectados',
                1 => 'Gestión centralizada',
                2 => 'Reglas específicas para cada centro',
            ],
        ],
        2 => [
            'title' => 'Acceso 24/7',
            'body' => 'Ideal para gimnasios sin personal y acceso flexible.',
            'bullets' => [
                0 => 'Entrada autónoma de socios',
                1 => 'Reglas de acceso automatizadas',
                2 => 'Supervisión en tiempo real',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Diseñado para un acceso seguro a tu gimnasio',
        'title' => 'Un centro más seguro, inteligente y eficiente.',
        'body' => 'Haz que la entrada segura forme parte de cada visita.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Mayor seguridad',
                'body' => 'Detecta accesos no autorizados y membresías compartidas',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Registro de entrada más rápido',
                'body' => 'Los socios entran de forma rápida y sencilla',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Menos tareas administrativas',
                'body' => 'Automatiza el control de acceso y ahorra tiempo',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Responsabilidad de los socios',
                'body' => 'Mantén una comunidad justa y responsable',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Diseñado para propietarios de gimnasios',
        'title' => 'Una cálida bienvenida. Una puerta vigilada.',
        'body' => 'Da a tus socios libertad para entrenar a su manera, con reglas de entrada claras y la visibilidad que tu equipo necesita. Una llegada más fluida para ellos. Más tranquilidad para ti.',
        'signature' => 'Tu centro. Tus reglas.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 formas',
                'label' => 'de registrar la entrada',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Cada entrada',
                'label' => 'un registro fotográfico',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'acceso flexible',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Un solo lugar',
                'label' => 'visibilidad completa',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Una experiencia conectada',
        'title' => 'De la puerta a tu panel.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identificar',
                'body' => 'Los socios utilizan su PIN, código QR, huella dactilar o tarjeta RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Comprobar',
                'body' => 'Se comprueban las reglas de membresía, horarios de acceso y límites de visitas.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Capturar',
                'body' => 'Se guarda una foto de entrada para que tu equipo la revise.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Dar la bienvenida',
                'body' => 'Cuando se autoriza la entrada, se abre el torno y se actualiza la asistencia.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Empieza con el control de acceso en la nube',
        'highlight' => '',
        'body' => 'Explora la plataforma con una prueba de 14 días. Descubre una forma más inteligente de recibir a tus socios.',
    ],
];
