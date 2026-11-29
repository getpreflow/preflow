<?php

// The block library's texts: block names, descriptions and groups, field labels, help texts and
// select options, column layouts and column labels, in the editor and in a site's own use. A site
// changes single keys in its own lang/en/block-library.php.
//
// A block's keys: <block>.label and <block>.description (the picker), <block>.fields.<field>.label
// and .help, <block>.options.<field>.<value> (a select option). The columns block keeps its 0.92 keys.
return [
    'groups' => [
        'content' => 'Content',
        'layout' => 'Layout',
    ],
    'columns' => [
        'label' => 'Columns',
        'columns' => 'Columns',
        // One column of a layout; :n is its number (1, 2, …).
        'column' => 'Column :n',
    ],
    'layouts' => [
        'full' => 'Full width',
    ],
    'text' => [
        'label' => 'Text',
        'description' => 'Formatted text: paragraphs, headings, lists and links.',
        'fields' => [
            'text' => ['label' => 'Text'],
        ],
    ],
    'quote' => [
        'label' => 'Quote',
        // Between the author and the source in the caption ("Ada Lovelace, Notes").
        'separator' => ', ',
        'description' => 'A quotation, with who said it and where.',
        'fields' => [
            'quote' => ['label' => 'Quote'],
            'author' => ['label' => 'Author'],
            'source' => ['label' => 'Source', 'help' => 'Where it comes from, such as a book, a talk or a website.'],
        ],
    ],
    'divider' => [
        'label' => 'Divider',
        'description' => 'A line or some space between two sections.',
        'fields' => [
            'kind' => ['label' => 'Kind', 'help' => 'A line shows; a space only adds room.'],
            'size' => ['label' => 'Size', 'help' => 'How much room it takes.'],
        ],
        'options' => [
            'kind' => ['line' => 'Line', 'space' => 'Space'],
            'size' => ['s' => 'Small', 'm' => 'Medium', 'l' => 'Large'],
        ],
    ],
];
