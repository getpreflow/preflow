<?php

// Admin-Texte der Analytics-Seite (preflow/analytics in Folio). Eine Site ändert einzelne Schlüssel in ihrer eigenen lang/de/analytics-admin.php.
return [
    'screen' => ['label' => 'Analytics'],
    'off' => 'Analytics ist aus. Zum Einschalten setze \'enabled\' => true in config/analytics.php.',
    'not_migrated' => 'Die Analytics-Tabellen gibt es noch nicht. Lege sie mit php preflow migrate an.',
    'period' => [
        'label' => 'Zeitraum',
        'from' => 'Von',
        'to' => 'Bis',
        'apply' => 'Anwenden',
        'today' => 'Heute',
        '7d' => 'Letzte 7 Tage',
        '30d' => 'Letzte 30 Tage',
        'month' => 'Dieser Monat',
        'last-month' => 'Letzter Monat',
        '12m' => 'Letzte 12 Monate',
        'custom' => 'Eigener Zeitraum',
        'problem' => [
            'order' => 'Das Startdatum liegt nach dem Enddatum. Gezeigt werden die letzten 30 Tage.',
            'length' => 'Ein Zeitraum darf höchstens 366 Tage lang sein. Gezeigt werden die letzten 30 Tage.',
            'date' => 'Gib die Daten als Jahr-Monat-Tag ein. Gezeigt werden die letzten 30 Tage.',
            'future' => 'Das Enddatum liegt in der Zukunft. Gezeigt werden die letzten 30 Tage.',
        ],
    ],
    'metric' => [
        'label' => 'Zählung',
        'visitors' => 'Besucher',
        'visits' => 'Besuche',
        'page_views' => 'Seitenaufrufe',
    ],
    'chart' => [
        'title' => 'Verlauf',
        'label' => 'Besucher pro Tag vom :from bis :to; die gestrichelte Linie ist der Zeitraum davor.',
        'legend_period' => 'Dieser Zeitraum',
        'legend_previous' => 'Zeitraum davor',
        'unit' => ['visitors' => 'Besucher', 'visits' => 'Besuche', 'page_views' => 'Seitenaufrufe'],
        'bar' => ':day: :value :unit',
        'bar_provisional' => ':day: :value :unit (kann sich noch ändern)',
    ],
    'extension' => ['label' => 'Analytics'],
];
