<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/de/block-library.php.
return [
    'groups' => [
        'content' => 'Inhalt',
        'media' => 'Medien',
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
    'hero' => [
        'label' => 'Hero',
        'description' => 'Der Auftakt eines Abschnitts: ein Titel, ein kurzer Text, ein Button und ein Bild daneben.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'text' => ['label' => 'Text'],
            'image' => ['label' => 'Bild', 'help' => 'Auf breiten Bildschirmen neben dem Text, auf schmalen darüber. Der Alternativtext kommt aus der Mediathek.'],
            'button' => ['label' => 'Button', 'help' => 'Erscheint, wenn der Link eine Beschriftung hat.'],
        ],
    ],
    'text' => [
        'label' => 'Text',
        'description' => 'Formatierter Text: Absätze, Überschriften, Listen und Links.',
        'fields' => [
            'text' => ['label' => 'Text'],
        ],
    ],
    'image' => [
        'label' => 'Bild',
        'description' => 'Ein Bild aus der Mediathek, mit Bildunterschrift.',
        'fields' => [
            'image' => ['label' => 'Bild', 'help' => 'Der Alternativtext kommt aus der Mediathek.'],
            'caption' => ['label' => 'Bildunterschrift'],
            'width' => ['label' => 'Breite', 'help' => 'So breit wie der Text, breiter oder die ganze Breite.'],
        ],
        'options' => [
            'width' => ['content' => 'So breit wie der Text', 'wide' => 'Breit', 'full' => 'Volle Breite'],
        ],
    ],
    'gallery' => [
        'label' => 'Galerie',
        'description' => 'Mehrere Bilder in einem Raster; jedes öffnet sich groß.',
        'fields' => [
            'images' => ['label' => 'Bilder', 'help' => 'Die Alternativtexte kommen aus der Mediathek.'],
            'columns' => ['label' => 'Spalten'],
            'lightbox' => ['label' => 'In einer Lightbox öffnen', 'help' => 'Ein Klick zeigt das Bild groß auf der Seite, mit Buttons zum vorherigen und nächsten. Aus: Ein Klick öffnet die Bilddatei.'],
        ],
        'options' => [
            'columns' => ['2' => '2 Spalten', '3' => '3 Spalten', '4' => '4 Spalten'],
        ],
        // A thumbnail's name when its image has no alt text in the page's language, and the
        // lightbox's position as it moves; :n is the image's number, :count how many there are.
        'open' => 'Bild :n von :count',
        // The lightbox's dialog and its buttons, as a screen reader announces them.
        'lightbox' => [
            'label' => 'Bildansicht',
            'close' => 'Schließen',
            'previous' => 'Vorheriges Bild',
            'next' => 'Nächstes Bild',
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
    'quotes' => [
        'label' => 'Zitate',
        'description' => 'Mehrere Zitate nebeneinander, in einer bis drei Spalten.',
        'fields' => [
            'quotes' => ['label' => 'Zitate'],
            'columns' => ['label' => 'Spalten'],
        ],
        'options' => [
            'columns' => ['1' => '1 Spalte', '2' => '2 Spalten', '3' => '3 Spalten'],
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
    'call_to_action' => [
        'label' => 'Handlungsaufruf',
        'description' => 'Ein Titel, ein kurzer Text und ein Button, auf Wunsch mit einem zweiten Button.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'text' => ['label' => 'Text'],
            'button' => ['label' => 'Button', 'help' => 'Wohin er führt und was er sagt. Ohne Beschriftung wird der Block nicht angezeigt.'],
            'has_second' => ['label' => 'Zweiter Button'],
            'second_button' => ['label' => 'Zweiter Button', 'help' => 'Neben dem ersten, weniger auffällig.'],
        ],
    ],
    'cards' => [
        'label' => 'Karten',
        'description' => 'Karten in einem Raster, jede mit Titel, Text, Bild und Link.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'cards' => ['label' => 'Karten'],
            'columns' => ['label' => 'Spalten'],
            'image_style' => ['label' => 'Bildstil', 'help' => 'Logos zeigen das ganze Bild, nicht zugeschnitten.'],
        ],
        'options' => [
            'columns' => ['2' => '2 Spalten', '3' => '3 Spalten', '4' => '4 Spalten'],
            'image_style' => ['cover' => 'Füllend (zugeschnitten)', 'logo' => 'Logo (ganzes Bild)'],
        ],
    ],
    'card' => [
        'label' => 'Karte',
        'description' => 'Eine Karte: Titel, Text, Bild und Link.',
        'fields' => [
            'title' => ['label' => 'Titel', 'help' => 'Leer: der Titel der verlinkten Seite. Eine Karte ohne Titel wird nicht angezeigt.'],
            'text' => ['label' => 'Text'],
            'body' => ['label' => 'Inhalt', 'help' => 'Formatierter Text unter dem Text: fett, Links, Listen.'],
            'image' => ['label' => 'Bild', 'help' => 'Über dem Titel. Der Alternativtext kommt aus der Mediathek.'],
            'link' => ['label' => 'Link', 'help' => 'Ein Klick irgendwo auf die Karte folgt ihm. Der Titel der Karte benennt den Link; die eigene Beschriftung des Links wird nicht angezeigt.'],
        ],
        'needs_title' => 'Eine Karte braucht einen Titel oder einen Link auf eine Seite, deren Titel sie zeigt.',
    ],
    'video' => [
        'label' => 'Video',
        'description' => 'Ein Video von YouTube oder Vimeo, mit Bildunterschrift. Es wird erst geladen, wenn jemand es startet.',
        'fields' => [
            'video' => ['label' => 'Video', 'help' => 'Die Adresse des Videos auf YouTube oder Vimeo. Von dort wird nichts geladen, bis jemand auf Abspielen klickt.'],
            'caption' => ['label' => 'Bildunterschrift'],
        ],
    ],
    'table' => [
        'label' => 'Tabelle',
        'description' => 'Eine Tabelle mit Text, mit Kopfzeile und Beschriftung nach Wunsch.',
        'fields' => [
            'table' => ['label' => 'Tabelle', 'help' => 'Die Kopfzeile benennt die Spalten.'],
            'caption' => ['label' => 'Beschriftung', 'help' => 'Über der Tabelle; sie sagt, was die Tabelle zeigt.'],
        ],
    ],
    'faq' => [
        'label' => 'FAQ',
        'description' => 'Fragen und Antworten; ein Klick auf eine Frage öffnet ihre Antwort.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'items' => ['label' => 'Fragen'],
        ],
    ],
    'faq_item' => [
        'label' => 'Frage',
        'description' => 'Eine Frage und ihre Antwort.',
        'fields' => [
            'question' => ['label' => 'Frage'],
            'answer' => ['label' => 'Antwort'],
        ],
    ],
    'section' => [
        'label' => 'Abschnitt',
        'description' => 'Ein Abschnitt der Seite mit Titel, Blöcken und Hintergrund; mit einer Menübezeichnung erscheint er im Menü der Seite.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'anchor' => ['label' => 'Anker', 'help' => 'Steht in der Adresse nach #. Leer: aus dem Titel gebildet.'],
            'menu_label' => ['label' => 'Menübezeichnung', 'help' => 'Leer: nicht im Menü.'],
            'background' => ['label' => 'Hintergrund', 'help' => 'Eine Farbe, die deine Website für Abschnitte anbietet. Ein Bild darunter liegt darüber.'],
            'image' => ['label' => 'Hintergrundbild', 'help' => 'Hinter dem Inhalt, auf den Abschnitt zugeschnitten. Wähle eines mit Platz für den Text.'],
            'parallax' => ['label' => 'Bild beim Scrollen bewegen', 'help' => 'Das Bild scrollt langsamer als der Inhalt. Aus für Besucher, die ihr Gerät um weniger Bewegung gebeten haben.'],
            'blocks' => ['label' => 'Inhalt'],
        ],
        'options' => [
            'background' => ['none' => 'Keiner'],
        ],
    ],
    'icon_list' => [
        'label' => 'Icon-Liste',
        'description' => 'Kurze Einträge mit je einem Icon und einem Text, in einer bis vier Spalten.',
        'fields' => [
            'title' => ['label' => 'Titel'],
            'items' => ['label' => 'Einträge'],
            'columns' => ['label' => 'Spalten'],
        ],
        'options' => [
            'columns' => ['1' => '1 Spalte', '2' => '2 Spalten', '3' => '3 Spalten', '4' => '4 Spalten'],
        ],
    ],
    'icon_list_item' => [
        'label' => 'Eintrag',
        'description' => 'Ein Eintrag: ein Icon und ein kurzer Text.',
        'fields' => [
            'icon' => ['label' => 'Icon'],
            'text' => ['label' => 'Text', 'help' => 'Ein Eintrag ohne Text wird nicht angezeigt.'],
        ],
    ],
    'flip_cards' => [
        'label' => 'Wendekarten',
        'description' => 'Karten, die sich drehen und eine kurze Einleitung zeigen und mit einem Klick ihre Details öffnen, in einer bis drei Spalten.',
        // A card's hint on its back when the editor leaves it empty, and the details' close button.
        'hint' => 'Klicken für Details',
        'close' => 'Schließen',
        'fields' => [
            'cards' => ['label' => 'Karten'],
            'columns' => ['label' => 'Spalten'],
        ],
        'options' => [
            'columns' => ['1' => '1 Spalte', '2' => '2 Spalten', '3' => '3 Spalten'],
        ],
    ],
    'flip_card' => [
        'label' => 'Wendekarte',
        'description' => 'Eine Karte: vorne ein Bild und ein Titel, hinten eine Einleitung, dazu Details.',
        'fields' => [
            'icon' => ['label' => 'Icon', 'help' => 'Vorne groß, hinten klein.'],
            'image' => ['label' => 'Bild', 'help' => 'Wird gezeigt, wenn die Karte kein Icon hat.'],
            'title' => ['label' => 'Titel'],
            'intro' => ['label' => 'Einleitung', 'help' => 'Ein paar Sätze auf der Rückseite der Karte.'],
            'details' => ['label' => 'Details', 'help' => 'Öffnen sich mit einem Klick. Ohne Details öffnet die Karte nichts und zeigt keinen Hinweis.'],
            'hint' => ['label' => 'Hinweis', 'help' => 'Unter der Einleitung. Leer: „Klicken für Details“.'],
        ],
    ],
];
