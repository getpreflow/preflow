<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Fixtures\RichText;

use Preflow\Blocks\Block;
use Preflow\Blocks\BlockField;

/** A data-only block with rich text in one language and in every language, and nested cards. */
#[Block(key: 'rich_card', label: 'Rich card')]
final class RichCard
{
    #[BlockField(type: 'string')]
    public string $title = '';

    #[BlockField(type: 'richtext')]
    public string $body = '';

    #[BlockField(type: 'richtext', translatable: true)]
    public array $lead = [];

    #[BlockField(type: 'blocks', allowed: ['rich_card'])]
    public array $children = [];
}
