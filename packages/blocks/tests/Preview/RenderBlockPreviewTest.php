<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Preview;

use Preflow\Blocks\BlockRenderer;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;

/**
 * BlockRenderer::renderBlock() marks a block as render() does (0.96): without the flag, marked at the
 * top level of a Purpose::Preview render; false never; true always.
 */
final class RenderBlockPreviewTest extends BlocksAppTestCase
{
    private const array BLOCK = ['_uid' => 'b1', '_block' => 'banner', 'title' => 'Hello', 'children' => [['_uid' => 'b2', '_block' => 'banner', 'title' => 'Inner']]];

    public function test_render_block_marks_in_a_preview_render_without_the_flag(): void
    {
        $html = $this->renderBlock($this->previewContext(), null);

        $this->assertMatchesRegularExpression('#<div id="Banner-[0-9a-f]+-b1" data-block="b1" data-block-label="Banner">#', $html);
        $this->assertMatchesRegularExpression('#<div id="Banner-[0-9a-f]+-b2" data-block="b2" data-block-label="Banner">#', $html, 'its children too');
        $this->assertFalse($this->app()->container()->get(BlockRenderer::class)->inPreview(), 'preview ends with the render');
    }

    public function test_render_block_is_not_marked_outside_a_preview(): void
    {
        $this->assertStringNotContainsString('data-block', $this->renderBlock($this->visit(), null), 'a visit');
        $this->assertStringNotContainsString('data-block', $this->renderBlock($this->visit()->workingCopies()->skippingWrites(), null), 'a share-link preview');
    }

    public function test_render_block_false_never_marks_and_true_always_does(): void
    {
        $this->assertStringNotContainsString('data-block', $this->renderBlock($this->previewContext(), false), 'false in a preview, children included');
        $this->assertStringContainsString('data-block="b1"', $this->renderBlock($this->visit(), true), 'true on a visit');
    }

    private function renderBlock(RenderContext $ctx, ?bool $preview): string
    {
        $renderer = $this->app()->container()->get(BlockRenderer::class);

        return Contexts::run($ctx, static fn (): string => $preview === null ? $renderer->renderBlock(self::BLOCK) : $renderer->renderBlock(self::BLOCK, $preview));
    }

    private function previewContext(): RenderContext
    {
        return $this->visit()->asVisitor()->public()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
    }
}
