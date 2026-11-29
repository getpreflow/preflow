<?php

declare(strict_types=1);

namespace Preflow\Validation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Validation\Blank;

final class BlankTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function blankHtml(): iterable
    {
        yield 'empty' => [''];
        yield 'empty paragraph' => ['<p></p>'];
        yield 'nbsp entity' => ['<p>&nbsp;</p>'];
        yield 'line break' => ['<p><br></p>'];
        yield 'trix empty line' => ['<div><br></div>'];
        yield 'spaces and a no-break space' => ["<p> \u{00A0}</p>"];
        yield 'zero width' => ["<p>\u{200B}</p>"];
        yield 'non-joiner entity' => ['<p>&zwnj;</p>'];
        yield 'numeric nbsp' => ['<p>&#160;</p><p>&#xA0;</p>'];
        yield 'en space entity' => ['<p>&ensp;</p>'];
        yield 'a comment' => ['<p><!-- <img src="x"> --></p>'];
        yield 'a tag name in an attribute' => ['<p title="<img>"></p>'];
    }

    /** @return iterable<string, array{string}> */
    public static function filledHtml(): iterable
    {
        yield 'image' => ['<p><img src="x" alt=""></p>'];
        yield 'rule' => ['<hr>'];
        yield 'text' => ['<p>a</p>'];
        yield 'zero' => ['<p>0</p>'];
        yield 'video' => ['<video src="x"></video>'];
        yield 'audio' => ['<audio src="x"></audio>'];
        yield 'iframe' => ['<iframe src="x"></iframe>'];
        yield 'svg' => ['<svg viewBox="0 0 1 1"><path d="M0 0"/></svg>'];
        yield 'picture' => ['<picture><source srcset="x"></picture>'];
        yield 'escaped markup is text' => ['<p>&lt;b&gt;</p>'];
        yield 'invalid utf-8' => ["<p>\xC3</p>"];
    }

    #[DataProvider('blankHtml')]
    public function test_blank_html(string $html): void
    {
        $this->assertTrue(Blank::html($html));
    }

    #[DataProvider('filledHtml')]
    public function test_filled_html(string $html): void
    {
        $this->assertFalse(Blank::html($html));
    }

    public function test_text(): void
    {
        foreach (['', ' ', "\t\n", "\u{00A0} ", "\u{200B}", "\u{200C}\u{200D}\u{2060}", "\u{FEFF}"] as $blank) {
            $this->assertTrue(Blank::text($blank), json_encode($blank));
        }
        foreach (['0', ' a ', "\u{00A0}a", "\xC3"] as $filled) {
            $this->assertFalse(Blank::text($filled), bin2hex($filled));
        }
    }
}
