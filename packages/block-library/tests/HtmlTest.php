<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\BlockLibrary\Html;

final class HtmlTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function blank(): iterable
    {
        yield 'empty' => [''];
        yield 'empty paragraph' => ['<p></p>'];
        yield 'nbsp entity' => ['<p>&nbsp;</p>'];
        yield 'line break' => ['<p><br></p>'];
        yield 'spaces and a no-break space' => ["<p> \u{00A0}</p>"];
        yield 'zero width' => ["<p>\u{200B}</p>"];
        yield 'numeric nbsp' => ['<p>&#160;</p><p>&#xA0;</p>'];
    }

    /** @return iterable<string, array{string}> */
    public static function filled(): iterable
    {
        yield 'image' => ['<p><img src="x" alt=""></p>'];
        yield 'rule' => ['<hr>'];
        yield 'text' => ['<p>a</p>'];
        yield 'zero' => ['<p>0</p>'];
        yield 'video' => ['<video src="x"></video>'];
        yield 'iframe' => ['<iframe src="x"></iframe>'];
    }

    #[DataProvider('blank')]
    public function test_blank(string $html): void
    {
        $this->assertTrue(Html::isBlank($html));
    }

    #[DataProvider('filled')]
    public function test_not_blank(string $html): void
    {
        $this->assertFalse(Html::isBlank($html));
    }
}
