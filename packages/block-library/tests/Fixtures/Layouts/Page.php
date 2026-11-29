<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests\Fixtures\Layouts;

use Preflow\Blocks\Layouts\Area;
use Preflow\Blocks\Layouts\Layout;

/** A page layout with one area that takes any block (config/blocks.php 'layouts'). */
#[Layout(key: 'page', label: 'Page', template: 'layouts/page.twig')]
final class Page
{
    #[Area(label: 'Main')]
    public array $main = [];
}
