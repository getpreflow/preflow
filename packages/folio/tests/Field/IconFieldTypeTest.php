<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Field;

use PHPUnit\Framework\TestCase;
use Preflow\Fields\Icons\IconSets;
use Preflow\Folio\Field\FieldContext;
use Preflow\Folio\Field\Types\IconFieldType;
use Preflow\Folio\Tests\Support\TempRoots;

/**
 * The icon picker (0.100; the value, check and sets are preflow/fields'): a search and a grid of
 * radio buttons, "No icon" first, each icon with its name as the label. Without script the radios
 * are the whole control; fields.js only filters them.
 */
final class IconFieldTypeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempRoots::directory('folio_icons_');
        mkdir($this->dir . '/icons', 0777, true);
        file_put_contents($this->dir . '/icons/building.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect x="3" y="1" width="10" height="14"/></svg>');
        file_put_contents($this->dir . '/icons/arrow-up.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path d="M8 2 L14 10 H2 Z"/></svg>');
    }

    protected function tearDown(): void
    {
        TempRoots::remove($this->dir);
    }

    public function test_the_picker_has_a_radio_per_icon_with_the_stored_one_checked(): void
    {
        $html = $this->type()->renderEditor(new FieldContext(name: 'symbol', label: 'Symbol', value: 'building', config: ['set' => 'site']));

        $this->assertStringContainsString('<fieldset class="form-group folio-icon"', $html);
        $this->assertStringContainsString('<legend>Symbol</legend>', $html);
        $this->assertStringContainsString('type="search"', $html);
        $this->assertStringContainsString('data-folio-icon-search', $html);
        $this->assertSame(3, substr_count($html, 'type="radio" name="symbol"'), 'None and two icons');
        $this->assertMatchesRegularExpression('/value="building" checked>/', $html);
        $this->assertStringNotContainsString('value="" checked', $html);
        $this->assertStringContainsString('<span class="folio-icon-name">arrow-up</span>', $html, 'the name is the label');
        $this->assertStringContainsString('class="pf-icon folio-icon-glyph"', $html);
        $this->assertLessThan(strpos($html, 'value="arrow-up"'), strpos($html, 'value=""'), 'None first');
        $this->assertStringNotContainsString('style=', $html, 'no inline styles (CSP)');
        $this->assertStringNotContainsString('<script', $html, 'no inline script (CSP)');
    }

    public function test_no_icon_is_checked_for_an_empty_value_and_a_stored_name_the_set_lacks_stays_visible(): void
    {
        $empty = $this->type()->renderEditor(new FieldContext(name: 'symbol', value: null));
        $this->assertStringContainsString('value="" checked', $empty);

        $missing = $this->type()->renderEditor(new FieldContext(name: 'symbol', value: 'gone'));
        $this->assertStringContainsString('value="gone" checked', $missing);
        $this->assertStringContainsString('gone (not in the icon set)', $missing);
    }

    public function test_without_a_set_the_picker_says_so(): void
    {
        $type = new IconFieldType(static fn (): IconSets => IconSets::fromConfig(null, '/'));
        $html = $type->renderEditor(new FieldContext(name: 'symbol'));

        $this->assertStringContainsString('No icon set is configured.', $html);
        $this->assertSame(1, substr_count($html, 'type="radio"'), 'only "No icon"');
    }

    public function test_posting_a_name_stores_the_name(): void
    {
        $type = $this->type();

        $this->assertSame('building', $type->toStorage($type->normalizeInput('building', ['set' => 'site'])));
        $this->assertSame('building', $type->normalizeInput(' building ', []));
        $this->assertNull($type->normalizeInput('', []));
        $this->assertNull($type->normalizeInput(null, []));
        $this->assertSame('building', $type->fromStorage('building'));
        $this->assertSame('building', $type->renderAdmin('building', []));
        $this->assertSame([], $type->rules([]), 'the check is the core\'s (ValidIcon)');
        $this->assertContains('fields.js', $type->assets());
    }

    private function type(): IconFieldType
    {
        return new IconFieldType(fn (): IconSets => IconSets::fromConfig(['sets' => ['site' => 'icons']], $this->dir));
    }
}
