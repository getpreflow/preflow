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
        'media' => 'Media',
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
    'hero' => [
        'label' => 'Hero',
        'description' => 'A section\'s opening: a title, a short text, a button and an image beside them.',
        'fields' => [
            'title' => ['label' => 'Title'],
            'text' => ['label' => 'Text'],
            'image' => ['label' => 'Image', 'help' => 'Beside the text on wide screens, above it on narrow ones. Its alt text comes from the media library.'],
            'button' => ['label' => 'Button', 'help' => 'Shown when the link has a label.'],
        ],
    ],
    'text' => [
        'label' => 'Text',
        'description' => 'Formatted text: paragraphs, headings, lists and links.',
        'fields' => [
            'text' => ['label' => 'Text'],
        ],
    ],
    'image' => [
        'label' => 'Image',
        'description' => 'An image from the media library, with a caption.',
        'fields' => [
            'image' => ['label' => 'Image', 'help' => 'Its alt text comes from the media library.'],
            'caption' => ['label' => 'Caption'],
            'width' => ['label' => 'Width', 'help' => 'As wide as the text, wider, or the whole width.'],
        ],
        'options' => [
            'width' => ['content' => 'As wide as the text', 'wide' => 'Wide', 'full' => 'Full width'],
        ],
    ],
    'gallery' => [
        'label' => 'Gallery',
        'description' => 'Several images in a grid; each opens large.',
        'fields' => [
            'images' => ['label' => 'Images', 'help' => 'Their alt texts come from the media library.'],
            'columns' => ['label' => 'Columns'],
            'lightbox' => ['label' => 'Open in a lightbox', 'help' => 'A click shows the image large on the page, with buttons to the previous and next one. Off: a click opens the image\'s file.'],
        ],
        'options' => [
            'columns' => ['2' => '2 columns', '3' => '3 columns', '4' => '4 columns'],
        ],
        // A thumbnail's name when its image has no alt text in the page's language, and the
        // lightbox's position as it moves; :n is the image's number, :count how many there are.
        'open' => 'Image :n of :count',
        // The lightbox's dialog and its buttons, as a screen reader announces them.
        'lightbox' => [
            'label' => 'Image viewer',
            'close' => 'Close',
            'previous' => 'Previous image',
            'next' => 'Next image',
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
