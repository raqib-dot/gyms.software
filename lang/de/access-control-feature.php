<?php

return [
    'title' => 'Cloudbasierte Zutrittskontrolle für Fitnessstudios | gyms.software',
    'description' => 'Sicherer Studiozutritt per PIN, QR-Code, Fingerabdruck und RFID. Verwalten Sie Zutrittsregeln, prüfen Sie Einlassfotos und sehen Sie in einer Cloud-Übersicht, wer gerade im Studio ist.',
    'featuresLabel' => 'Funktionen zur Zutrittskontrolle',
    'hero' => [
        'eyebrow' => 'Funktionen',
        'title' => 'Cloudbasierte Zutrittskontrolle',
        'highlight' => '',
        'subtitle' => 'Sicherer Einlass.',
        'accent' => 'Intelligenter Zutritt.',
        'body' => 'Anmeldung am Drehkreuz per PIN, QR-Code, Fingerabdruck oder RFID. Bei jedem Einlass wird ein Foto aufgenommen, das Sie mit dem hinterlegten Mitgliedsfoto vergleichen können — so erkennen Sie gemeinsam genutzte Mitgliedschaften früher.',
        'cta' => '14 Tage testen',
        'notes' => [
            0 => 'Keine Einrichtungsgebühren',
            1 => 'Für Drehkreuze geeignet',
            2 => 'Aktivitäten in Echtzeit verfolgen',
        ],
    ],
    'features' => [
        0 => [
            'icon' => 'keypad',
            'title' => 'Zutritt per PIN',
            'body' => 'Sicherer Einlass mit persönlichen PIN-Codes',
            'target' => 'methods',
        ],
        1 => [
            'icon' => 'qr',
            'title' => 'Zutritt per QR-Code',
            'body' => 'Mitglieder-QR-Codes aus der App scannen',
            'target' => 'methods',
        ],
        2 => [
            'icon' => 'finger',
            'title' => 'Fingerabdruck',
            'body' => 'Biometrischer Zutritt per Fingerabdruck',
            'target' => 'methods',
        ],
        3 => [
            'icon' => 'rfid',
            'title' => 'RFID',
            'body' => 'RFID-Karte oder Schlüsselanhänger vorhalten und eintreten',
            'target' => 'methods',
        ],
        4 => [
            'icon' => 'turnstile',
            'title' => 'Drehkreuzanbindung',
            'body' => 'Kompatible Drehkreuze und Zutrittshardware anbinden',
            'target' => 'dashboard',
        ],
        5 => [
            'icon' => 'camera',
            'title' => 'Einlassfotos',
            'body' => 'Bei jedem Einlass ein Foto aufnehmen',
            'target' => 'verification',
        ],
        6 => [
            'icon' => 'users',
            'title' => 'Anwesende in Echtzeit',
            'body' => 'In Echtzeit sehen, wer sich im Studio aufhält',
            'target' => 'live',
        ],
        7 => [
            'icon' => 'shield',
            'title' => 'Zutrittsregeln',
            'body' => 'Regeln, Grenzen und Berechtigungen festlegen',
            'target' => 'rules',
        ],
    ],
    'sections' => [
        0 => [
            'id' => 'dashboard',
            'eyebrow' => 'Einfache Steuerung, voller Überblick',
            'title' => 'Jeden Einlass steuern',
            'highlight' => 'über eine zentrale Übersicht.',
            'body' => 'Verwalten Sie Zutrittspunkte, aktuelle Eintritte, Anwesenheit und Sicherheit an einem Ort. Sehen Sie, wer kommt und geht, verfolgen Sie abgewiesene Versuche und behalten Sie Ihr Studio in Echtzeit im Blick.',
            'bullets' => [
                0 => 'Live-Einlassprotokoll und Aktivitätsübersicht',
                1 => 'Mehrere Zutrittspunkte und Standorte verwalten',
                2 => 'Mitgliedsfotos und Zutrittsmethode anzeigen',
                3 => 'Abgewiesene Versuche und Sicherheitsmeldungen verfolgen',
                4 => 'Von überall und mit jedem Gerät zugreifen',
            ],
            'link' => 'In Aktion erleben',
            'anchor' => 'feat-access',
        ],
        1 => [
            'id' => 'methods',
            'eyebrow' => 'Mehrere Zutrittsmethoden',
            'title' => 'Alle Zutrittsmethoden unterstützen.',
            'body' => 'Bieten Sie Ihren Mitgliedern flexible und sichere Möglichkeiten zum Studiozutritt — zentral in einem System verwaltet.',
            'bullets' => [
                0 => 'PIN-Codes für Mitglieder und Mitarbeitende',
                1 => 'QR-Codes aus der Mitglieder-App oder von gedruckten Pässen',
                2 => 'Schneller und sicherer Zutritt per Fingerabdruck',
                3 => 'RFID-Karten, Schlüsselanhänger oder Armbänder',
            ],
            'link' => 'Zutrittskontrolle entdecken',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'keypad',
                    'title' => 'Zutritt per PIN',
                    'body' => 'Individuelle PIN-Codes für Mitglieder und Mitarbeitende',
                ],
                1 => [
                    'icon' => 'qr',
                    'title' => 'Zutritt per QR-Code',
                    'body' => 'Aus der Mitglieder-App oder von gedruckten Pässen scannen',
                ],
                2 => [
                    'icon' => 'finger',
                    'title' => 'Zutritt per Fingerabdruck',
                    'body' => 'Schneller und sicherer biometrischer Einlass',
                ],
                3 => [
                    'icon' => 'rfid',
                    'title' => 'Zutritt per RFID',
                    'body' => 'Karten, Schlüsselanhänger oder Armbänder vorhalten',
                ],
            ],
        ],
        2 => [
            'id' => 'rules',
            'eyebrow' => 'Intelligente Regeln',
            'title' => 'Zutrittsregeln, die automatisch greifen.',
            'body' => 'Legen Sie Regeln und Berechtigungen fest, um zu steuern, wer wann und wo eintreten darf. Das System prüft den Mitgliedschaftsstatus, Besuchslimits und weitere Vorgaben.',
            'bullets' => [
                0 => 'Gültigkeit der Mitgliedschaft prüfen',
                1 => 'Erlaubte Tage und Uhrzeiten festlegen',
                2 => 'Besuchslimits steuern',
                3 => 'Zutritt nach Mitgliedschaftstarif verwalten',
            ],
            'link' => 'Zutrittsregeln entdecken',
            'anchor' => 'feat-access',
            'items' => [
                0 => [
                    'icon' => 'lock',
                    'title' => 'Gültigkeit der Mitgliedschaft',
                    'body' => 'Einlass nur mit aktiver Mitgliedschaft',
                ],
                1 => [
                    'icon' => 'clock',
                    'title' => 'Erlaubte Zeiten',
                    'body' => 'Einlasszeiten und -tage festlegen',
                ],
                2 => [
                    'icon' => 'scan',
                    'title' => 'Besuchslimits',
                    'body' => 'Steuern, wie oft Mitglieder eintreten können',
                ],
                3 => [
                    'icon' => 'users',
                    'title' => 'Zutrittsstufen',
                    'body' => 'Unterschiedliche Regeln für verschiedene Mitgliedschaftstarife',
                ],
            ],
        ],
        3 => [
            'id' => 'verification',
            'eyebrow' => 'Geteilte Mitgliedschaften verhindern',
            'title' => 'Ein Foto bei jedem Einlass.',
            'body' => 'Bei jedem Check-in entsteht ein aktuelles Bild, das Ihr Team mit dem hinterlegten Mitgliedsfoto vergleichen kann. Erkennen Sie gemeinsam genutzte Mitgliedschaften und unbefugten Zutritt — für einen sicheren und fairen Studiobetrieb.',
            'bullets' => [
                0 => 'Automatische Fotoaufnahme beim Einlass',
                1 => 'Mit dem hinterlegten Foto vergleichen',
                2 => 'Gemeinsam genutzte Mitgliedschaften erkennen',
                3 => 'Einlassfotos in Ihrer Übersicht ansehen',
            ],
            'link' => 'Mehr erfahren',
            'anchor' => 'feat-access',
        ],
        4 => [
            'id' => 'live',
            'eyebrow' => 'Studioübersicht in Echtzeit',
            'title' => 'Eine Live-Übersicht aller Anwesenden.',
            'body' => 'Sehen Sie genau, wer gerade im Studio ist — mit Check-in-Zeit, Zutrittsmethode und Standort. Halten Sie Ihr Team auf dem Laufenden und Ihre Mitglieder sicher.',
            'bullets' => [
                0 => 'Mitgliederanwesenheit in Echtzeit',
                1 => 'Einlasszeiten und Zutrittsmethoden',
                2 => 'Auslastung und Status der Zutrittspunkte',
            ],
            'link' => 'Live-Demo ansehen',
            'anchor' => 'feat-access',
        ],
        5 => [
            'id' => 'setup',
            'eyebrow' => 'Flexibel für jeden Betrieb',
            'title' => 'Zutrittskontrolle für jedes Unternehmen.',
            'body' => 'Ob Sie ein einzelnes Studio oder mehrere Standorte betreiben oder 24/7-Zutritt benötigen – gyms.software unterstützt Sie dabei.',
            'bullets' => [
                0 => 'Studios mit einem Standort',
                1 => 'Vernetzte Studios mit mehreren Standorten',
                2 => 'Flexibler 24/7-Mitgliederzutritt',
            ],
            'link' => 'Alle Lösungen ansehen',
            'anchor' => 'feat-access',
        ],
    ],
    'setups' => [
        0 => [
            'title' => 'Ein Standort',
            'body' => 'Ideal für unabhängige Fitnessstudios und Kursstudios.',
            'bullets' => [
                0 => '1 Standort',
                1 => 'Alle Zutrittsmethoden',
                2 => 'Eine zentrale, vernetzte Übersicht',
            ],
        ],
        1 => [
            'title' => 'Mehrere Standorte',
            'body' => 'Mehrere Standorte über eine Plattform verwalten.',
            'bullets' => [
                0 => 'Vernetzte Standorte',
                1 => 'Zentrale Verwaltung',
                2 => 'Standortspezifische Regeln',
            ],
        ],
        2 => [
            'title' => '24/7-Zutritt',
            'body' => 'Ideal für unbesetzte Studios und flexible Zutrittszeiten.',
            'bullets' => [
                0 => 'Selbstständiger Mitgliederzutritt',
                1 => 'Automatische Zutrittsregeln',
                2 => 'Überwachung in Echtzeit',
            ],
        ],
    ],
    'benefits' => [
        'eyebrow' => 'Für sicheren Studiozutritt entwickelt',
        'title' => 'Ein sichereres, intelligenteres und effizienteres Studio.',
        'body' => 'Machen Sie sicheren Einlass zum selbstverständlichen Teil jedes Besuchs.',
        'items' => [
            0 => [
                'icon' => 'shield',
                'title' => 'Mehr Sicherheit',
                'body' => 'Unbefugten Zutritt und gemeinsam genutzte Mitgliedschaften erkennen',
            ],
            1 => [
                'icon' => 'clock',
                'title' => 'Schnellerer Check-in',
                'body' => 'Mitglieder kommen schnell und unkompliziert hinein',
            ],
            2 => [
                'icon' => 'scan',
                'title' => 'Weniger Verwaltung',
                'body' => 'Zutrittskontrolle automatisieren und Zeit sparen',
            ],
            3 => [
                'icon' => 'users',
                'title' => 'Verantwortungsbewusste Mitglieder',
                'body' => 'Eine faire und verantwortungsvolle Gemeinschaft fördern',
            ],
        ],
    ],
    'proof' => [
        'eyebrow' => 'Für Studiobetreiber entwickelt',
        'title' => 'Ein herzlicher Empfang. Ein wachsamer Einlass.',
        'body' => 'Geben Sie Ihren Mitgliedern die Freiheit, nach ihren Bedürfnissen zu trainieren — mit klaren Zutrittsregeln und dem Überblick, den Ihr Team braucht. Für Ihre Mitglieder wird das Ankommen einfacher. Für Sie wird der Betrieb entspannter.',
        'signature' => 'Ihr Studio. Ihre Regeln.',
        'stats' => [
            0 => [
                'icon' => 'keypad',
                'value' => '4 Möglichkeiten',
                'label' => 'zum Check-in',
            ],
            1 => [
                'icon' => 'camera',
                'value' => 'Jeder Einlass',
                'label' => 'mit Fotoprotokoll',
            ],
            2 => [
                'icon' => 'clock',
                'value' => '24/7',
                'label' => 'flexibler Zutritt',
            ],
            3 => [
                'icon' => 'shield',
                'value' => 'Ein zentraler Ort',
                'label' => 'voller Überblick',
            ],
        ],
    ],
    'workflows' => [
        'eyebrow' => 'Ein durchgängig vernetztes Erlebnis',
        'title' => 'Von der Eingangstür bis zu Ihrer Übersicht.',
        'items' => [
            0 => [
                'time' => '01',
                'title' => 'Identifizieren',
                'body' => 'Mitglieder verwenden PIN, QR-Code, Fingerabdruck oder RFID-Karte.',
            ],
            1 => [
                'time' => '02',
                'title' => 'Prüfen',
                'body' => 'Ihre Regeln zu Mitgliedschaft, Zutrittszeiten und Besuchslimits werden geprüft.',
            ],
            2 => [
                'time' => '03',
                'title' => 'Aufnehmen',
                'body' => 'Ein Einlassfoto wird zur Prüfung durch Ihr Team gespeichert.',
            ],
            3 => [
                'time' => '04',
                'title' => 'Willkommen heißen',
                'body' => 'Bei genehmigtem Zutritt öffnet sich das Drehkreuz und die Anwesenheit wird aktualisiert.',
            ],
        ],
    ],
    'closing' => [
        'title' => 'Mit cloudbasierter Zutrittskontrolle starten',
        'highlight' => '',
        'body' => 'Entdecken Sie die Plattform mit einer 14-tägigen Testphase. Begrüßen Sie Ihre Mitglieder auf intelligentere Weise.',
    ],
];
