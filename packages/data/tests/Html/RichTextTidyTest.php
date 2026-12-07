<?php

declare(strict_types=1);

namespace Preflow\Data\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Preflow\Data\Html\RichTextTidy;

/**
 * What an editor left in rich text (0.102.2): empty paragraphs at the start and end, and
 * paragraphs written as <div>…<br><br></div>. RichTextTidy removes those and changes nothing else.
 */
final class RichTextTidyTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>}> input, tidied, reasons */
    public static function cases(): iterable
    {
        // Samples of stored rich text as editors left it.
        yield 'a leading empty line in a div paragraph' => [
            '<div><br />Text eins.<br /><br /></div><div>Text zwei.<br /><br /></div>',
            '<p>Text eins.</p><p>Text zwei.</p>',
            [RichTextTidy::LEADING, RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'a leading empty line in a p' => ['<p><br>Text</p>', '<p>Text</p>', [RichTextTidy::LEADING]];
        yield 'a leading empty line inside emphasis' => [
            '<div><em><br />Kursiv</em> weiter<br /><br /></div>',
            '<p><em>Kursiv</em> weiter</p>',
            [RichTextTidy::LEADING, RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'a trailing empty paragraph after a list' => [
            '<ul><li>Eins</li></ul><p><br></p>',
            '<ul><li>Eins</li></ul>',
            [RichTextTidy::TRAILING],
        ];
        yield 'several trailing empty paragraphs, one in bold' => [
            '<ul><li>Eins</li></ul><p><strong><br></strong></p><p></p><p><br></p>',
            '<ul><li>Eins</li></ul>',
            [RichTextTidy::TRAILING],
        ];
        yield 'a bold line that used to be a heading stays a bold paragraph' => [
            '<div><strong>Zielgruppe<br /></strong><br /></div><div>Alle.<br /><br /></div>',
            '<p><strong>Zielgruppe</strong></p><p>Alle.</p>',
            [RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'line breaks inside a paragraph stay' => [
            '<div>Zeile eins<br />Zeile zwei<br /><br /></div>',
            '<p>Zeile eins<br>Zeile zwei</p>',
            [RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'leading empty paragraphs of every kind' => [
            "<p>&nbsp;</p>\n<p></p><p> <br> </p><p>Text</p>",
            '<p>Text</p>',
            [RichTextTidy::LEADING],
        ];
        yield 'a trailing break in the last paragraph' => ['<p>Text<br></p>', '<p>Text</p>', [RichTextTidy::TRAILING]];
        yield 'only an empty paragraph' => ['<p><br></p>', '', [RichTextTidy::LEADING]];
        yield 'only an empty div' => ['<div><br /></div>', '', [RichTextTidy::LEADING]];
        yield 'an empty paragraph in the middle stays' => [
            '<div>Eins<br /><br /></div><div><br /></div><div>Zwei<br /><br /></div>',
            '<p>Eins</p><p><br></p><p>Zwei</p>',
            [RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'entities and UTF-8 are kept' => [
            '<div>A &amp; B &lt;script&gt; Grüsse&nbsp;aus Zürich – „ok“<br /><br /></div>',
            '<p>A &amp; B &lt;script&gt; Grüsse&nbsp;aus Zürich – „ok“</p>',
            [RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'links and their attributes are kept' => [
            '<div><a href="/kontakt" title="Kontakt &amp; mehr">Kontakt</a><br /><br /></div>',
            '<p><a href="/kontakt" title="Kontakt &amp; mehr">Kontakt</a></p>',
            [RichTextTidy::DIV_PARAGRAPHS],
        ];
        yield 'nested lists stay as they are' => [
            '<p><br></p><ul><li>Eins<ul><li>Eins a</li><li><br></li></ul></li></ul><ol><li>Zwei</li></ol>',
            '<ul><li>Eins<ul><li>Eins a</li><li><br></li></ul></li></ul><ol><li>Zwei</li></ol>',
            [RichTextTidy::LEADING],
        ];
    }

    /** @param list<string> $reasons */
    #[DataProvider('cases')]
    public function test_it_tidies(string $html, string $tidied, array $reasons): void
    {
        $this->assertSame($tidied, RichTextTidy::tidy($html));
        $this->assertSame($reasons, RichTextTidy::reasons($html));
    }

    /** @param list<string> $reasons */
    #[DataProvider('cases')]
    public function test_a_second_tidy_changes_nothing(string $html, string $tidied, array $reasons): void
    {
        $this->assertSame($tidied, RichTextTidy::tidy($tidied));
        $this->assertSame([], RichTextTidy::reasons($tidied));
    }

    /** @return iterable<string, array{string}> */
    public static function untouched(): iterable
    {
        yield 'clean paragraphs, byte for byte' => ['<p>Eins<br />zwei</p><p>Drei &amp; &#039;vier&#039;&nbsp;</p>'];
        yield 'headings, quotes and code' => ['<h1>Titel</h1><blockquote>Zitat</blockquote><pre>code\n  more</pre><p>Text</p>'];
        yield 'a div with attributes' => ['<div class="box"><br />Text<br /><br /></div>'];
        yield 'a div that holds blocks' => ['<div><ul><li>Eins</li></ul><br /></div><p>Text</p>'];
        yield 'a heading with a break first' => ['<h1><br>Titel</h1>'];
        yield 'an empty paragraph with attributes' => ['<p class="spacer"></p><p>Text</p>'];
        yield 'an empty link' => ['<p><a href="/x"></a></p><p>Text</p>'];
        yield 'plain text' => ['Nur Text<br>'];
        yield 'an image paragraph' => ['<p><img src="/a.png" alt=""></p>'];
        yield 'empty' => [''];
        yield 'whitespace' => ["  \n"];
        yield 'a no-break space in the text' => ["<p>Text\u{a0}</p>"];
    }

    #[DataProvider('untouched')]
    public function test_it_leaves_other_html_as_it_is(string $html): void
    {
        $this->assertSame($html, RichTextTidy::tidy($html));
        $this->assertSame([], RichTextTidy::reasons($html));
    }

    public function test_whitespace_between_kept_blocks_stays(): void
    {
        $this->assertSame("<p>Eins</p>\n<p>Zwei</p>", RichTextTidy::tidy("<p><br></p>\n<p>Eins</p>\n<p>Zwei</p>\n<p><br></p>\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function nothingToLookAt(): iterable
    {
        yield 'paragraphs' => ['<P>Eins &amp; zwei</P><p>Drei &#039;vier&#039;</p>'];
        yield 'a list' => ['<ul><li>Eins</li></ul>'];
        yield 'a heading and a quote' => ['<h1>Titel</h1><blockquote>Zitat</blockquote>'];
        yield 'a pre' => ["<pre>\n\ncode</pre>"];
    }

    /** The cheap check (no parse) passes HTML through that holds nothing a tidy could change. */
    #[DataProvider('nothingToLookAt')]
    public function test_html_without_anything_to_tidy_needs_no_parse(string $html): void
    {
        $this->assertFalse(RichTextTidy::mayChange($html));
        $this->assertSame($html, RichTextTidy::tidy($html));
    }

    /** @return iterable<string, array{string}> */
    public static function worthALook(): iterable
    {
        yield 'a div' => ['<DIV>x</DIV>'];
        yield 'a break' => ['<p>x<BR></p>'];
        yield 'a no-break space entity' => ['<p>&NBSP;</p><p>x</p>'];
        yield 'a numeric one' => ['<p>&#160;</p><p>x</p>'];
        yield 'a hex one' => ['<p>&#xA0;</p><p>x</p>'];
        yield 'the character' => ["<p>\u{a0}</p><p>x</p>"];
        yield 'an empty paragraph' => ['<p></p><p>x</p>'];
        yield 'an empty paragraph with formatting and attributes' => ['<p class="a"> <strong></strong> </p><p>x</p>'];
        yield 'a stray closing tag (the parser makes an empty paragraph of it)' => ['<p>x</p></p>'];
    }

    #[DataProvider('worthALook')]
    public function test_html_that_may_hold_leftovers_is_parsed(string $html): void
    {
        $this->assertTrue(RichTextTidy::mayChange($html));
    }

    public function test_a_pre_keeps_its_leading_line_break_when_the_value_is_tidied(): void
    {
        $this->assertSame("<p>a</p><pre>\n\nx</pre>", RichTextTidy::tidy("<p>a</p><pre>\n\nx</pre><p><br></p>"));
        // One line break right after <pre> is no content in HTML (the browser drops it): the text is "x" either way.
        $this->assertSame("<pre>x</pre>", RichTextTidy::tidy("<p><br></p><pre>\nx</pre>"));
    }

    /** stored(): what a write stores, tidied and in the cleaner's form, its bytes kept by a second call. */
    public function test_stored_is_the_write_step(): void
    {
        $cleaner = \Preflow\Data\Html\SymfonyHtmlCleaner::standard();

        $stored = RichTextTidy::stored($cleaner, "<div><br>it's<br>so<br><br></div><p><br></p>");

        $this->assertSame('<p>it&#039;s<br />so</p>', $stored);
        $this->assertSame($stored, RichTextTidy::stored($cleaner, $stored));
        $this->assertSame('', RichTextTidy::stored($cleaner, ''));
        $this->assertSame(
            $cleaner->clean("<p>a</p><pre>\n\nx</pre>"),
            RichTextTidy::stored($cleaner, "<p>a</p><pre>\n\nx</pre><p><br></p>"),
            'a pre loses no more than the cleaner alone takes',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function whitespaceReferences(): iterable
    {
        foreach (['&#32;', '&#x20;', '&#9;', '&#10;', '&#13;', '&#X20;'] as $ref) {
            yield $ref => [$ref];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whitespaceReferences')]
    public function test_may_change_sees_whitespace_character_references_at_the_edges(string $ref): void
    {
        $html = "<p>{$ref}</p><p>Text</p>";

        $this->assertTrue(RichTextTidy::mayChange($html));
        $this->assertSame('<p>Text</p>', RichTextTidy::tidy($html));
        $this->assertSame('<p>Te&#32;xt</p>', RichTextTidy::tidy('<p>Te&#32;xt</p>'));
    }
}
