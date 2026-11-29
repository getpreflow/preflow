<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/de/block-library.php.
return [
    'groups' => [
        'content' => 'Inhalt',
        'layout' => 'Layout',
    ],
    'columns' => [
        'label' => 'Spalten',
        'columns' => 'Spalten',
        // One column of a layout; :n is its number (1, 2, …).
        'column' => 'Spalte :n',
    ],
    'layouts' => [
        'full' => 'Volle Breite',
    ],
    'text' => [
        'label' => 'Text',
        'description' => 'Formatierter Text: Absätze, Überschriften, Listen und Links.',
        'fields' => [
            'text' => ['label' => 'Text'],
        ],
    ],
    'quote' => [
        'label' => 'Zitat',
        // Between the author and the source in the caption ("Ada Lovelace, Notes").
        'separator' => ', ',
        'description' => 'Ein Zitat, mit Urheber und Quelle.',
        'fields' => [
            'quote' => ['label' => 'Zitat'],
            'author' => ['label' => 'Autor'],
            'source' => ['label' => 'Quelle', 'help' => 'Woher es stammt, zum Beispiel ein Buch, ein Vortrag oder eine Website.'],
        ],
    ],
    'divider' => [
        'label' => 'Trenner',
        'description' => 'Eine Linie oder etwas Abstand zwischen zwei Abschnitten.',
        'fields' => [
            'kind' => ['label' => 'Art', 'help' => 'Eine Linie ist sichtbar; ein Abstand schafft nur Raum.'],
            'size' => ['label' => 'Größe', 'help' => 'Wie viel Raum er einnimmt.'],
        ],
        'options' => [
            'kind' => ['line' => 'Linie', 'space' => 'Abstand'],
            'size' => ['s' => 'Klein', 'm' => 'Mittel', 'l' => 'Groß'],
        ],
    ],
];
