<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests;

use Preflow\Blocks\Describe\ContentDescription;
use Preflow\I18n\Translator;

/** The divider block, switched on in a site without Folio (Twig): a line (<hr>) or a space, in three sizes. */
final class DividerBlockTest extends BlockLibraryAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->switchOn();
    }

    public function test_described_with_its_options_and_defaults(): void
    {
        $divider = json_decode((string) json_encode($this->app()->container()->get(ContentDescription::class)->sections()['blocks']['divider']), true);

        $this->assertSame(['block-library.divider.label', 'block-library.groups.layout', 'block-library.divider.description', 'divider'], [$divider['label'], $divider['group'], $divider['description'], $divider['icon']]);
        $this->assertSame([
            'kind' => [
                'type' => 'select',
                'label' => 'block-library.divider.fields.kind.label',
                'help' => 'block-library.divider.fields.kind.help',
                'translatable' => false,
                'required' => false,
                'list' => false,
                'config' => [
                    'options' => ['line' => 'block-library.divider.options.kind.line', 'space' => 'block-library.divider.options.kind.space'],
                    'default' => 'line',
                ],
                'value' => 'string',
            ],
            'size' => [
                'type' => 'select',
                'label' => 'block-library.divider.fields.size.label',
                'help' => 'block-library.divider.fields.size.help',
                'translatable' => false,
                'required' => false,
                'list' => false,
                'config' => [
                    'options' => ['s' => 'block-library.divider.options.size.s', 'm' => 'block-library.divider.options.size.m', 'l' => 'block-library.divider.options.size.l'],
                    'default' => 'm',
                ],
                'value' => 'string',
            ],
        ], $divider['fields']);

        $translator = $this->app()->container()->get(Translator::class);
        $this->assertSame(['Line', 'Linie', 'Ligne'], array_map(static fn (string $locale): string => $translator->get('block-library.divider.options.kind.line', [], $locale), ['en', 'de', 'fr']));
    }

    public function test_line_is_an_hr_and_space_an_empty_hidden_div(): void
    {
        $page = [
            ['_uid' => 'd1', '_block' => 'divider', 'kind' => 'line', 'size' => 'l'],
            ['_uid' => 'd2', '_block' => 'divider', 'kind' => 'space', 'size' => 's'],
        ];

        $html = $this->render('page.twig', '<main>{{ blocks(page) }}</main>', ['page' => $page]);

        $this->assertMatchesRegularExpression(
            '#^<main><div id="Divider-[0-9a-f]+-d1"><hr class="pf-divider pf-divider--line pf-divider--l">\s*</div>'
            . '<div id="Divider-[0-9a-f]+-d2"><div class="pf-divider pf-divider--space pf-divider--s" aria-hidden="true"></div>\s*</div></main>$#',
            $html,
        );
    }

    public function test_empty_or_unknown_values_render_the_defaults(): void
    {
        $page = [
            ['_uid' => 'd1', '_block' => 'divider'],
            ['_uid' => 'd2', '_block' => 'divider', 'kind' => null, 'size' => ''],
            // A value a later release or a site's import could have stored: the default, never a class from it.
            ['_uid' => 'd3', '_block' => 'divider', 'kind' => 'dots', 'size' => 'xl" onclick="x'],
        ];

        $html = $this->render('page.twig', '{{ blocks(page) }}{{ head() }}', ['page' => $page]);

        $this->assertSame(3, substr_count($html, '<hr class="pf-divider pf-divider--line pf-divider--m">'));
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertSame(1, substr_count($html, 'The divider block (preflow/block-library)'), 'the CSS once for three dividers');
    }
}
