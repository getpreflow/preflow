<?php

declare(strict_types=1);

namespace Preflow\Fields\Tests\Icons;

use PHPUnit\Framework\TestCase;
use Preflow\Fields\Icons\FolderIconSet;
use Preflow\Fields\Icons\IconSet;
use Preflow\Fields\Icons\IconSets;
use Preflow\Fields\Icons\LabelsIcons;
use Preflow\Fields\Icons\Svg;

/**
 * An icon set from a folder of SVG files (0.100): the names are the files' names, sorted; an icon is
 * the file's SVG without what could run or load something (scripts, event handlers, foreignObject,
 * links that leave the document), marked decorative.
 */
final class FolderIconSetTest extends TestCase
{
    private const string SQUARE = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect x="2" y="2" width="12" height="12"/></svg>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fields_icons_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/icons', 0777, true);
        $this->write('building.svg', self::SQUARE);
        $this->write('arrow-up.svg', '<?xml version="1.0"?>' . "\n" . '<!-- A test arrow. --><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path d="M8 2 L14 10 H2 Z"/></svg>');
        $this->write('Bad Name.svg', self::SQUARE);
        $this->write('Upper.svg', self::SQUARE);
        $this->write('-dash.svg', self::SQUARE);
        $this->write('notes.txt', 'not an icon');
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    public function test_the_names_are_the_svg_files_with_a_plain_name_sorted(): void
    {
        $set = new FolderIconSet($this->dir . '/icons');

        $this->assertInstanceOf(IconSet::class, $set);
        $this->assertSame(['arrow-up', 'building'], $set->names());
    }

    public function test_an_icon_is_its_svg_marked_decorative(): void
    {
        $svg = (new FolderIconSet($this->dir . '/icons'))->svg('building');

        $this->assertStringStartsWith('<svg ', $svg);
        $this->assertStringContainsString('aria-hidden="true"', $svg);
        $this->assertStringContainsString('focusable="false"', $svg);
        $this->assertStringContainsString('<rect x="2" y="2" width="12" height="12"/>', $svg);
        $this->assertStringNotContainsString('<?xml', (new FolderIconSet($this->dir . '/icons'))->svg('arrow-up'), 'no XML declaration inside a page');
    }

    public function test_an_unknown_or_unlisted_name_is_empty(): void
    {
        $set = new FolderIconSet($this->dir . '/icons');

        $this->assertSame('', $set->svg('nope'));
        $this->assertSame('', $set->svg('Bad Name'));
        $this->assertSame('', $set->svg('../icons/building'));
        $this->assertSame('', $set->svg(''));
        $this->assertSame([], (new FolderIconSet($this->dir . '/missing'))->names(), 'a folder that is not there has no icons');
    }

    public function test_what_could_run_or_load_something_is_removed(): void
    {
        $this->write('planted.svg', '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 16 16" onload="alert(1)">'
            . '<script>alert(2)</script><SCRIPT>alert(3)</SCRIPT>'
            . '<defs><circle id="dot" cx="8" cy="8" r="2"/></defs>'
            . '<g onclick="alert(4)" OnMouseOver="alert(5)"><use href="#dot"/><use xlink:href="#dot"/></g>'
            . '<a href="https://example.org/away"><rect width="4" height="4"/></a>'
            . '<image xlink:href="https://example.org/pixel.png" width="1" height="1"/>'
            . '<a href="javascript:alert(6)"><rect width="2" height="2"/></a>'
            . '<animate attributeName="href" values="javascript:alert(7)"/>'
            . '<foreignObject width="10" height="10"><div xmlns="http://www.w3.org/1999/xhtml">hi</div></foreignObject>'
            . '</svg>');
        $svg = (new FolderIconSet($this->dir . '/icons'))->svg('planted');

        $this->assertNotSame('', $svg);
        foreach (['<script', '<SCRIPT', 'alert', 'onload', 'onclick', 'OnMouseOver', 'foreignObject', 'example.org', 'javascript:', '<animate'] as $gone) {
            $this->assertStringNotContainsString($gone, $svg, $gone);
        }
        $this->assertStringContainsString('<use href="#dot"/>', $svg, 'a link inside the document stays');
        $this->assertStringContainsString('<use xlink:href="#dot"/>', $svg);
        $this->assertStringContainsString('<circle id="dot"', $svg);
    }

    public function test_styles_are_removed_a_strict_csp_blocks_them_in_inline_svg(): void
    {
        $this->write('styled.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" STYLE="color: red">'
            . '<style>rect { fill: url(https://example.org/x.svg#p); }</style>'
            . '<rect width="4" height="4" style="fill: url(https://example.org/y.svg#p)"/></svg>');
        $svg = (new FolderIconSet($this->dir . '/icons'))->svg('styled');

        $this->assertStringNotContainsString('<style', $svg);
        $this->assertStringNotContainsString('style=', $svg);
        $this->assertStringNotContainsString('STYLE=', $svg);
        $this->assertStringNotContainsString('example.org', $svg);
        $this->assertStringContainsString('<rect width="4" height="4"/>', $svg);
    }

    public function test_attributes_that_load_from_another_document_are_removed(): void
    {
        $this->write('loads.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" cursor="url(https://example.org/c.cur), auto">'
            . '<defs><linearGradient id="g"><stop offset="0"/></linearGradient><mask id="m"/></defs>'
            . '<rect width="4" height="4" fill="url(https://example.org/p.svg#p)"/>'
            . '<rect width="5" height="5" MASK="URL( \'//example.org/m.svg#m\' )" filter="url(data:image/svg+xml,x)"/>'
            . '<rect width="7" height="7" stroke="\\75 rl(https://example.org/e.svg#e)"/>'
            . '<rect width="6" height="6" fill="url(#g)" mask="url( #m )" clip-path="url(#c)"/></svg>');
        $svg = (new FolderIconSet($this->dir . '/icons'))->svg('loads');

        $this->assertStringNotContainsString('example.org', $svg);
        $this->assertStringNotContainsString('cursor=', $svg);
        $this->assertStringNotContainsString('data:', $svg);
        $this->assertStringContainsString('<rect width="4" height="4"/>', $svg);
        $this->assertStringContainsString('<rect width="5" height="5"/>', $svg);
        $this->assertStringContainsString('<rect width="7" height="7"/>', $svg, 'an escaped url() too');
        $this->assertStringContainsString('<rect width="6" height="6" fill="url(#g)" mask="url( #m )" clip-path="url(#c)"/>', $svg, 'a reference inside the document stays');
    }

    /** @return iterable<string, array{string}> a planted file whose markup leaves SVG in a browser's HTML parser, unless cleaned */
    public static function breakouts(): iterable
    {
        $ns = 'xmlns="http://www.w3.org/2000/svg"';
        yield 'p then noembed with a comment' => ["<svg {$ns}><p/><noembed><!--</noembed><img src=x onerror=alert(1)>--></noembed></svg>"];
        yield 'title in desc with a comment' => ["<svg {$ns}><desc><title><!--</title><img src=x onerror=alert(1)>--></title></desc></svg>"];
        yield 'img' => ["<svg {$ns}><rect width=\"2\" height=\"2\"/><img src=\"https://example.org/pixel.png\"/></svg>"];
        yield 'meta refresh' => ["<svg {$ns}><meta http-equiv=\"refresh\" content=\"0;url=https://example.org/\"/><rect width=\"2\" height=\"2\"/></svg>"];
        yield 'uppercase ATTRIBUTENAME' => ["<svg {$ns}><a><set ATTRIBUTENAME=\"href\" to=\"javascript:alert(1)\"/><rect width=\"2\" height=\"2\"/></a></svg>"];
        yield 'abrupt comment at the top' => ["<svg {$ns}><!--><img src=x onerror=alert(1)>--><rect width=\"2\" height=\"2\"/></svg>"];
        yield 'comment in a nested element' => ["<svg {$ns}><g><!-- </svg><img src=x onerror=alert(1)> --><rect width=\"2\" height=\"2\"/></g></svg>"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakouts')]
    public function test_in_a_browser_s_html_parser_every_element_of_an_icon_stays_svg(string $file): void
    {
        $this->write('planted.svg', $file);
        $html = IconSets::fromConfig(['sets' => ['site' => 'icons']], $this->dir)->html('planted');

        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
        $body = $doc->body;
        $this->assertNotNull($body);
        foreach ($body->querySelectorAll('*') as $element) {
            $this->assertSame('http://www.w3.org/2000/svg', $element->namespaceURI, $element->localName . ' in ' . $html);
        }
        foreach (['onerror', 'alert', 'example.org', 'javascript:', '<set', '<img', '<meta', '<title', '<desc', '<noembed', '<p'] as $gone) {
            $this->assertStringNotContainsStringIgnoringCase($gone, $html, $gone);
        }
    }

    public function test_only_svg_drawing_elements_stay_and_comments_only_at_the_top(): void
    {
        $this->write('mixed.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><!-- Licence: CC BY 4.0 --><title>Box</title>'
            . '<defs><linearGradient id="g"><stop offset="0"/></linearGradient><clipPath id="c"><circle cx="8" cy="8" r="8"/></clipPath></defs>'
            . '<g clip-path="url(#c)"><!-- inner --><path d="M0 0h4v4z"/><polygon points="0,0 1,1 0,1"/><text>words</text></g></svg>');
        $svg = (new FolderIconSet($this->dir . '/icons'))->svg('mixed');

        $this->assertStringContainsString('<!-- Licence: CC BY 4.0 -->', $svg, 'the attribution stays');
        $this->assertStringNotContainsString('inner', $svg, 'no comment below the top');
        $this->assertStringNotContainsString('<title', $svg);
        $this->assertStringNotContainsString('<text', $svg);
        $this->assertStringNotContainsString('words', $svg);
        foreach (['<linearGradient id="g"><stop offset="0"/></linearGradient>', '<clipPath id="c">', '<path d="M0 0h4v4z"/>', '<polygon '] as $kept) {
            $this->assertStringContainsString($kept, $svg);
        }
    }

    public function test_a_file_that_is_no_svg_renders_nothing(): void
    {
        $this->write('broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect></svg');
        $this->write('page.svg', '<html><body>hi</body></html>');
        $this->write('entity.svg', '<!DOCTYPE svg [<!ENTITY a "aaaa">]><svg xmlns="http://www.w3.org/2000/svg"><text>&a;</text></svg>');
        $set = new FolderIconSet($this->dir . '/icons');

        $this->assertSame('', $set->svg('broken'));
        $this->assertSame('', $set->svg('page'));
        $this->assertSame('', $set->svg('entity'), 'no entities: a file that declares some is refused');
    }

    public function test_the_sets_come_from_the_config_paths_relative_to_the_app_root_or_classes(): void
    {
        $sets = IconSets::fromConfig(['sets' => ['site' => 'icons', 'more' => SmallSet::class]], $this->dir);

        $this->assertSame(['site', 'more'], $sets->names());
        $this->assertSame(['arrow-up', 'building'], $sets->get()?->names(), 'the first set is the default');
        $this->assertSame(['arrow-up', 'building'], $sets->get('site')?->names());
        $this->assertInstanceOf(SmallSet::class, $sets->get('more'));
        $this->assertNull($sets->get('nope'));
        $this->assertNull(IconSets::fromConfig(null, $this->dir)->get(), 'no config/icons.php: no set');
        $this->assertSame([], IconSets::fromConfig(null, $this->dir)->names());
    }

    public function test_html_adds_the_class_to_the_icon_and_is_empty_for_none(): void
    {
        $sets = IconSets::fromConfig(['sets' => ['site' => 'icons']], $this->dir);

        $this->assertStringStartsWith('<svg ', $sets->html('building'));
        $this->assertStringContainsString(' class="pf-icon"', $sets->html('building'));
        $this->assertStringContainsString(' class="pf-icon icon-lg"', $sets->html('building', 'site', 'icon-lg'));
        $this->assertStringContainsString(' class="own pf-icon"', IconSets::fromConfig(['sets' => ['s' => new SmallSet()]], $this->dir)->html('dot') === '' ? '' : Svg::withClass('<svg class="own"/>', 'pf-icon'), 'after a class of its own');
        $this->assertStringContainsString('class="pf-icon x&quot;&gt;"', $sets->html('building', null, 'x">'), 'the class is escaped');
        $this->assertSame('', $sets->html(''));
        $this->assertSame('', $sets->html('nope'));
        $this->assertSame('', $sets->html('building', 'nope'));
    }

    public function test_a_config_naming_something_else_than_a_folder_or_an_icon_set_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('"sets.bad"');
        IconSets::fromConfig(['sets' => ['bad' => \stdClass::class]], $this->dir)->get('bad');
    }

    public function test_reads_labels_per_locale(): void
    {
        $this->write('labels.json', '{"building": {"en": "Building", "de": "Gebäude"}, "arrow-up": {"en": "Up"}}');
        $set = new FolderIconSet($this->dir . '/icons');

        $this->assertInstanceOf(LabelsIcons::class, $set);
        $this->assertSame('Gebäude', $set->label('building', 'de'));
        $this->assertSame('Gebäude', $set->label('building', 'de-CH'));
        $this->assertSame('Gebäude', $set->label('building', 'de_CH'));
        $this->assertNull($set->label('building', 'fr'), 'no entry for the language');
        $this->assertNull($set->label('arrow-up', 'de'));
        $this->assertSame('Up', $set->label('arrow-up', 'en-GB'));
        $this->assertSame('Gebäude', (new IconSets(['s' => $set]))->label('building', 's', 'de'));
        $this->assertNull((new IconSets(['s' => $set]))->label('building', 's', 'fr'));
    }

    public function test_a_set_without_labels_gives_null_through_icon_sets(): void
    {
        $plain = new class implements IconSet {
            public function names(): array { return ['a']; }
            public function svg(string $name): string { return ''; }
        };

        $this->assertNull((new IconSets(['p' => $plain]))->label('a', 'p', 'en'));
        $this->assertNull((new IconSets())->label('a', null, 'en'));
    }

    public function test_no_labels_file_means_no_labels(): void
    {
        $warned = [];
        $set = new FolderIconSet($this->dir . '/icons', static function (string $m) use (&$warned): void { $warned[] = $m; });

        $this->assertNull($set->label('building', 'en'));
        $this->assertSame([], $warned);
        $this->assertSame(['arrow-up', 'building'], $set->names());
    }

    public function test_a_broken_labels_file_gives_no_labels_and_one_warning(): void
    {
        $this->write('labels.json', '{"building": ');
        $warned = [];
        $set = new FolderIconSet($this->dir . '/icons', static function (string $m) use (&$warned): void { $warned[] = $m; });

        $this->assertNull($set->label('building', 'en'));
        $this->assertNull($set->label('arrow-up', 'en'));
        $this->assertCount(1, $warned);
        $this->assertStringContainsString('labels.json', $warned[0]);
        $this->assertSame(['arrow-up', 'building'], $set->names());
        $this->assertNull((new FolderIconSet($this->dir . '/icons'))->label('building', 'en'), 'no logger: silent');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrongShapes')]
    public function test_labels_of_the_wrong_shape_give_no_labels_and_one_warning(string $json): void
    {
        $this->write('labels.json', $json);
        $warned = [];
        $set = new FolderIconSet($this->dir . '/icons', static function (string $m) use (&$warned): void { $warned[] = $m; });

        $this->assertNull($set->label('building', 'en'));
        $this->assertNull($set->label('building', 'de'));
        $this->assertNull($set->label('arrow-up', 'en'));
        $this->assertCount(1, $warned);
        $this->assertStringContainsString('labels.json', $warned[0]);
    }

    /** @return array<string, array{string}> */
    public static function wrongShapes(): array
    {
        return [
            'a label instead of a language map' => ['{"building": "Gebäude"}'],
            'a list of labels' => ['["Gebäude"]'],
            'a list per icon' => ['{"building": ["Gebäude"]}'],
            'a number' => ['5'],
        ];
    }

    public function test_a_warn_closure_given_to_icon_sets_reaches_the_folder_set(): void
    {
        $this->write('labels.json', '{"building": ');
        $warned = [];
        $sets = IconSets::fromConfig(['sets' => ['site' => 'icons']], $this->dir, null, static function (string $m) use (&$warned): void { $warned[] = $m; });

        $this->assertNull($sets->label('building', null, 'en'));
        $this->assertNull($sets->label('arrow-up', null, 'en'));
        $this->assertCount(1, $warned, 'one warning however often the labels are asked for');
        $this->assertStringContainsString('labels.json', $warned[0]);
    }

    public function test_labels_for_missing_icons_are_ignored(): void
    {
        $this->write('labels.json', '{"ghost": {"en": "Ghost"}, "building": {"en": "Building"}}');
        $set = new FolderIconSet($this->dir . '/icons');

        $this->assertNull($set->label('ghost', 'en'));
        $this->assertSame('Building', $set->label('building', 'en'));
        $this->assertNotContains('ghost', $set->names());
        $this->assertNotContains('labels', $set->names(), 'labels.json is no icon');
    }

    private function write(string $name, string $content): void
    {
        file_put_contents($this->dir . '/icons/' . $name, $content);
    }
}

/** A set a site writes as a class. */
final class SmallSet implements IconSet
{
    public function names(): array
    {
        return ['dot'];
    }

    public function svg(string $name): string
    {
        return $name === 'dot' ? '<svg viewBox="0 0 2 2" aria-hidden="true" focusable="false"><circle cx="1" cy="1" r="1"/></svg>' : '';
    }
}
