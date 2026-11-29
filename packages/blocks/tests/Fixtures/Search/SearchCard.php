<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\Search;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/**
 * A data-only block with every kind of field the search text reads or leaves out: text kinds
 * (string translatable, text, rich text), code (never), a structured value that gives words
 * ("label"), a field that leaves itself out ("searchable": false), one declared hidden, one its
 * show_when hides while "has_extra" is off, and nested cards.
 */
#[Block(key: 'search_card', label: 'Search card')]
final class SearchCard
{
    #[BlockField(type: 'string', translatable: true)]
    public string $heading = '';

    #[BlockField(type: 'text')]
    public string $intro = '';

    #[BlockField(type: 'richtext')]
    public string $body = '';

    #[BlockField(type: 'code')]
    public string $snippet = '';

    #[BlockField(type: 'label')]
    public array $more = [];

    #[BlockField(type: 'string', config: ['searchable' => false])]
    public string $aside = '';

    #[BlockField(type: 'string', config: ['hidden' => true])]
    public string $secret = '';

    #[BlockField(type: 'boolean')]
    public bool $has_extra = false;

    #[BlockField(type: 'string', config: ['show_when' => ['field' => 'has_extra', '=' => true]])]
    public string $extra = '';

    #[BlockField(type: 'blocks', allowed: ['search_card'])]
    public array $children = [];
}
