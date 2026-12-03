<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Preview;

use Preflow\Blocks\BlockDefinition;
use Preflow\Blocks\BlockPreviewMarks;
use Preflow\Blocks\BlockRenderer;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Blocks\Tests\Fixtures\Preview\QuoteWall;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;

/**
 * block_mark(block, index) (0.102): a data-only block its parent's template prints itself (an
 * entry of a list, a card of a grid) carries the same preview marks as a component block, so a
 * click in the live preview finds the entry, not only the block around it. Only while a marked
 * (preview) block renders; a visit gets nothing.
 */
final class NestedBlockMarksTest extends BlocksAppTestCase
{
    private const string WALL = 'aaaaaaaaaaaaaaaa';
    private const string FIRST = '1111111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\" . QuoteWall::class . "::class]];\n");
    }

    public function test_a_nested_data_only_block_is_marked_in_a_preview(): void
    {
        $html = $this->renderIn($this->previewContext());

        $this->assertMatchesRegularExpression('#<div id="QuoteWall-[0-9a-f]+-' . self::WALL . '" data-block="' . self::WALL . '" data-block-label="Quote wall">#', $html);
        $this->assertStringContainsString('<li data-block="' . self::FIRST . '" data-block-label="Quote">One</li>', $html, 'its stored uid');
        // A hand-edited entry without a uid: the uid the editor gives it (BlockLists::uidOf(), by its place).
        $derived = \Preflow\Blocks\BlockLists::uidOf(['_block' => 'quote', 'text' => 'Two'], 1);
        $this->assertStringContainsString('<li data-block="' . $derived . '" data-block-label="Quote">Two</li>', $html);
    }

    public function test_nothing_is_marked_on_a_visit_or_outside_every_block(): void
    {
        $this->assertStringContainsString('<li>One</li><li>Two</li>', $this->renderIn($this->visit()));
        $this->assertSame('<b></b>', $this->render('<b{{ block_mark({_block: \'quote\', _uid: \'' . self::FIRST . '\'}) }}></b>'));
        $this->assertSame('', Contexts::run($this->previewContext(), fn (): string => $this->app()->container()->get(BlockRenderer::class)->markOf(['_block' => 'quote', '_uid' => self::FIRST], 0)), 'not inside a marked block');
    }

    public function test_an_unknown_block_or_no_block_gets_no_marks(): void
    {
        $renderer = $this->app()->container()->get(BlockRenderer::class);
        $marks = static fn (array $block): string => $renderer->markOf($block, 0);
        $html = Contexts::run($this->previewContext(), fn (): string => $renderer->renderBlock(['_uid' => self::WALL, '_block' => 'quote_wall', 'quotes' => [['_block' => 'nope', 'text' => 'X'], ['text' => 'Y']]]));

        $this->assertStringContainsString('<li>X</li><li>Y</li>', $html);
        $this->assertSame('', $marks(['_block' => 'quote']), 'outside a preview');
    }

    public function test_the_bound_marks_are_used_and_escaped(): void
    {
        $this->app()->container()->instance(BlockPreviewMarks::class, new class implements BlockPreviewMarks {
            public function attributes(BlockDefinition $definition, array $block): array
            {
                return ['data-x-block' => (string) ($block['_uid'] ?? ''), 'data-x-label' => '"' . $definition->label . '" <b>'];
            }
        });

        $html = $this->renderIn($this->previewContext());

        $this->assertStringContainsString('<li data-x-block="' . self::FIRST . '" data-x-label="&quot;Quote&quot; &lt;b&gt;">One</li>', $html);
    }

    private function renderIn(RenderContext $ctx): string
    {
        $renderer = $this->app()->container()->get(BlockRenderer::class);

        return Contexts::run($ctx, static fn (): string => $renderer->render([[
            '_uid' => self::WALL, '_block' => 'quote_wall',
            'quotes' => [['_uid' => self::FIRST, '_block' => 'quote', 'text' => 'One'], ['_block' => 'quote', 'text' => 'Two']],
        ]]));
    }

    private function previewContext(): RenderContext
    {
        return $this->visit()->asVisitor()->public()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
    }
}
