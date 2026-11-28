<?php

return [
    'title' => 'Controllo accessi cloud per palestre | gyms.software',
    'description' => 'Proteggi l’ingresso in palestra con PIN, QR, impronta digitale e RFID. Gestisci le regole di accesso, controlla le foto d’ingresso e scopri chi è presente da un’unica dashboard cloud.',
    'featuresLabel' => 'Funzionalità di controllo accessi',
    'hero' => [
        'eyebrow' => 'Funzionalità',
        'title' => 'Controllo accessi cloud',
        'highlight' => '',
        'subtitle' => 'Ingresso sicuro.',
        'accent' => 'Accesso più intelligente.',
        'body' => 'Accedi con PIN, QR, impronta digitale o RFID al tornello. Ogni ingresso scatta una foto da confrontare con quella registrata dell’iscritto, così puoi individuare prima gli abbonamenti condivisi.',
        'cta' => 'Inizia la prova di 14 giorni',
        'notes' => [
            0 => 'Nessun costo di configurazione',
            1 => 'Compatibile con i tornelli',
            2 => 'Monitoraggio dell’attività in tempo reale',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Accesso con PIN',
            'body' => 'Ingresso sicuro con codici PIN personali',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Accesso con QR',
            'body' => 'Scansiona i codici QR degli iscritti dall’app',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Impronta digitale',
            'body' => 'Accesso biometrico con impronta digitale',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'Avvicina una tessera o un portachiavi RFID ed entra',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Integrazione con i tornelli',
            'body' => 'Collega tornelli e dispositivi di accesso compatibili',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Foto d’ingresso',
            'body' => 'Scatta una foto a ogni ingresso',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Chi è presente in tempo reale',
            'body' => 'Scopri chi è nella struttura in tempo reale',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Regole di accesso',
            'body' => 'Imposta regole, limiti e autorizzazioni',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Controllo semplice, visibilità completa',
            'title' => 'Controlla ogni ingresso',
            'highlight' => 'da un’unica dashboard.',
            'body' => 'Gestisci punti di accesso, ingressi in tempo reale, presenze e sicurezza in un solo posto. Scopri chi entra e chi esce, monitora i tentativi negati e ottieni una visione completa della struttura in tempo reale.',
            'bullets' => [
                0 => 'Flusso degli ingressi e monitoraggio dell’attività in tempo reale',
                1 => 'Gestisci più punti di accesso e sedi',
                2 => 'Visualizza le foto degli iscritti e il metodo di ingresso',
                3 => 'Monitora i tentativi negati e gli avvisi di sicurezza',
                4 => 'Accedi ovunque, da qualsiasi dispositivo',
            ],
            'link' => 'Guardalo in azione',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Diversi metodi di accesso',
            'title' => 'Supporta tutti i metodi di accesso.',
            'body' => 'Offri ai tuoi iscritti modi flessibili e sicuri per entrare nella struttura, tutti gestiti da un unico sistema.',
            'bullets' => [
                0 => 'Codici PIN per iscritti e personale',
                1 => 'Codici QR dall’app degli iscritti o da pass stampati',
                2 => 'Accesso rapido e sicuro con impronta digitale',
                3 => 'Tessere, portachiavi o braccialetti RFID',
            ],
            'link' => 'Scopri il controllo accessi',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Accesso con PIN',
                    'body' => 'Codici PIN univoci per iscritti e personale',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Accesso con codice QR',
                    'body' => 'Scansiona dall’app degli iscritti o da pass stampati',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Accesso con impronta digitale',
                    'body' => 'Ingresso biometrico rapido e sicuro',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Accesso RFID',
                    'body' => 'Avvicina tessere, portachiavi o braccialetti',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Regole intelligenti',
            'title' => 'Regole di accesso che funzionano automaticamente.',
            'body' => 'Configura regole e autorizzazioni per controllare chi può entrare, quando e dove. Il sistema verifica la validità dell’abbonamento, i limiti di visita e altro ancora.',
            'bullets' => [
                0 => 'Verifica la validità dell’abbonamento',
                1 => 'Imposta giorni e orari consentiti',
                2 => 'Controlla i limiti di visita',
                3 => 'Gestisci l’accesso in base al piano di abbonamento',
            ],
            'link' => 'Scopri le regole di accesso',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Validità dell’abbonamento',
                    'body' => 'Possono entrare solo gli iscritti con abbonamenti attivi',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Orari consentiti',
                    'body' => 'Imposta orari e giorni di ingresso',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Limiti di visita',
                    'body' => 'Controlla la frequenza degli ingressi degli iscritti',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Livelli di accesso',
                    'body' => 'Regole diverse per diversi piani di abbonamento',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Evita la condivisione degli abbonamenti',
            'title' => 'Una foto a ogni ingresso.',
            'body' => 'Ogni check-in scatta una foto in tempo reale che il team può confrontare con quella registrata dell’iscritto. Individua abbonamenti condivisi e accessi non autorizzati per proteggere la tua attività e garantirne un uso corretto.',
            'bullets' => [
                0 => 'Scatto automatico della foto all’ingresso',
                1 => 'Confrontala con la foto registrata',
                2 => 'Individua gli abbonamenti condivisi',
                3 => 'Visualizza le foto d’ingresso nella dashboard',
            ],
            'link' => 'Scopri di più',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Vista della struttura in tempo reale',
            'title' => 'Dashboard delle presenze in tempo reale.',
            'body' => 'Scopri esattamente chi è presente nella struttura, con l’orario d’ingresso, il metodo di accesso e la sede. Mantieni il team informato e gli iscritti al sicuro.',
            'bullets' => [
                0 => 'Presenze degli iscritti in tempo reale',
                1 => 'Orari d’ingresso e metodi di accesso',
                2 => 'Capienza e stato dei punti di accesso',
            ],
            'link' => 'Guarda la demo dal vivo',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flessibile per ogni configurazione',
            'title' => 'Controllo accessi per ogni attività.',
            'body' => 'Che tu gestisca una palestra, più sedi o abbia bisogno di accesso 24/7, gyms.software risponde alle tue esigenze.',
            'bullets' => [
                0 => 'Strutture con una sola sede',
                1 => 'Palestre collegate con più sedi',
                2 => 'Accesso flessibile per gli iscritti 24/7',
            ],
            'link' => 'Vedi tutte le soluzioni',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Una sola sede',
            'body' => 'Ideale per palestre e studi indipendenti.',
            'bullets' => [
                0 => '1 sede',
                1 => 'Tutti i metodi di accesso',
                2 => 'Una dashboard connessa',
            ],
        ],
        1 => [
            'title' => 'Più sedi',
            'body' => 'Gestisci più sedi da un’unica piattaforma.',
            'bullets' => [
                0 => 'Sedi collegate',
                1 => 'Gestione centralizzata',
                2 => 'Regole specifiche per ogni sede',
            ],
        ],
        2 => [
            'title' => 'Accesso 24/7',
            'body' => 'Ideale per palestre senza personale e accessi flessibili.',
            'bullets' => [
                0 => 'Ingresso autonomo degli iscritti',
                1 => 'Regole di accesso automatizzate',
                2 => 'Monitoraggio in tempo reale',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Progettato per un accesso sicuro alle palestre',
        'title' => 'Una struttura più sicura, intelligente ed efficiente.',
        'body' => 'Rendi l’ingresso sicuro una parte naturale di ogni visita.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Più sicurezza',
                'body' => 'Individua accessi non autorizzati e abbonamenti condivisi',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Check-in più rapido',
                'body' => 'Gli iscritti entrano in modo rapido e semplice',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Meno burocrazia',
                'body' => 'Automatizza il controllo accessi e risparmia tempo',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Responsabilità degli iscritti',
                'body' => 'Mantieni una comunità corretta e responsabile',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Pensato per i proprietari di palestre',
        'title' => 'Un’accoglienza calorosa. Un ingresso sorvegliato.',
        'body' => 'Offri ai tuoi iscritti la libertà di allenarsi come preferiscono, con regole d’ingresso chiare e la visibilità necessaria al team. Un arrivo più semplice per loro. Più tranquillità per te.',
        'signature' => 'La tua struttura. Le tue regole.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 modi',
                'label' => 'per effettuare il check-in',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Ogni ingresso',
                'label' => 'una foto registrata',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'accesso flessibile',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Un unico posto',
                'label' => 'visibilità completa',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Un’esperienza connessa',
        'title' => 'Dalla porta alla dashboard.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identifica',
                'body' => 'Gli iscritti usano PIN, codice QR, impronta digitale o tessera RFID.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Verifica',
                'body' => 'Vengono verificate le regole relative ad abbonamento, orari di accesso e limiti di visita.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Scatta',
                'body' => 'Una foto d’ingresso viene salvata per la verifica del team.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Accogli',
                'body' => 'L’ingresso autorizzato apre il tornello e aggiorna le presenze.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Inizia con il controllo accessi cloud',
        'highlight' => '',
        'body' => 'Esplora la piattaforma con una prova di 14 giorni. Scopri un modo più intelligente per accogliere i tuoi iscritti.',
    ],
];
