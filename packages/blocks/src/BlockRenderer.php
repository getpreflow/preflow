<?php

declare(strict_types=1);

namespace Preflow\Blocks;

use Preflow\Components\ComponentRenderer;
use Preflow\Core\Container\Container;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Data\LocaleValue;

/**
 * Renders a blocks field through the blocks' own components, in the BlockLocale's
 * locale. Unknown and data-only blocks are skipped (data-only blocks are rendered by
 * their parent's template); a block that throws is contained by the component error
 * boundary. Blocks nested deeper than $maxDepth (more block levels than the editor saves)
 * still render; $note reports it once per request.
 *
 * A block its editor hid ("_hidden": true, BlockLists::isHidden(); since 0.101) is not rendered,
 * nor the blocks nested in it, in the live preview too; a block's template gets its lists without
 * the hidden blocks (BlockRegistry::shownBlock()), so a data-only child it prints itself is left
 * out as well.
 *
 * Preview mode reaches nested blocks: while a preview render runs, a block template
 * that renders its children with blocks(items) previews them too, and each block's
 * root element carries the BlockPreviewMarks attributes.
 *
 * Without an explicit $preview (since 0.95), blocks are marked when the current render context's
 * purpose is Purpose::Preview (an editor's preview of a whole page whose template calls
 * blocks(items) as on the public site); an explicit false turns the marks off there (nested blocks
 * included), and every other render (a visit, a share-link preview, a fragment, code outside every
 * render) is unmarked.
 *
 * A data-only block its parent's template prints itself (an entry of a list, a card of a grid) gets
 * the same marks through markOf() (template function block_mark(block, index); since 0.102), so a
 * click in the live preview finds the entry and not only the block around it.
 */
final class BlockRenderer
{
    private int $previewDepth = 0;

    /** How many blocks are rendering now (a blocks() call inside a block's template is one level deeper). */
    private int $depth = 0;

    private bool $notedDepth = false;

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly ComponentRenderer $renderer,
        private readonly Container $container,
        private readonly BlockLocale $locale,
        private readonly BlockTextCleaner $cleaner = new DefaultBlockTextCleaner(),
        private readonly BlockPreviewMarks $previewMarks = new DefaultBlockPreviewMarks(),
        private readonly int $maxDepth = BlocksConfig::DEFAULT_MAX_DEPTH,
        private readonly ?\Closure $note = null,
    ) {}

    /**
     * The locale blocks render in: the BlockLocale's for the current render context.
     *
     * @throws \Preflow\Core\Context\NoRenderContext outside every render
     */
    private function locale(): string
    {
        return $this->locale->localeOf(Contexts::current());
    }

    /** True when the current render is an editor's preview (Purpose::Preview); false outside every render. */
    private static function previewContext(): bool
    {
        return Contexts::peek()?->purpose === Purpose::Preview;
    }

    /** True while a preview render (of any depth) is running. */
    public function inPreview(): bool
    {
        return $this->previewDepth > 0;
    }

    /**
     * The BlockPreviewMarks attributes of a nested block its parent's template prints itself, as
     * ` name="value"` (escaped), while a marked block renders (inPreview()); '' on a visit, outside
     * every block and for a block the registry does not know. The uid is the one the editor knows the
     * block by (BlockLists::uidOf(): its "_uid", else derived from $index, its place in its list).
     *
     * @param array<mixed> $block the stored block, as the parent's list holds it
     * @param int $index its place among the arrays of its list
     * @throws \LogicException when the BlockPreviewMarks gives an attribute name that is not data-…
     * @since 0.102.0
     */
    public function markOf(array $block, int $index = 0): string
    {
        if (!$this->inPreview()) {
            return '';
        }
        $definition = $this->blocks->get(is_string($block['_block'] ?? null) ? $block['_block'] : '');
        if ($definition === null) {
            return '';
        }
        $html = '';
        foreach ($this->previewMarks->attributes($definition, ['_uid' => BlockLists::uidOf($block, $index)] + $block) as $name => $value) {
            if (preg_match('/^data-[a-z0-9]+(-[a-z0-9]+)*$/', (string) $name) !== 1) {
                throw new \LogicException(sprintf('%s gave the attribute name "%s"; preview marks are data-… attributes in lower case (data-block).', $this->previewMarks::class, $name));
            }
            $html .= ' ' . $name . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return $html;
    }

    /**
     * @param ?bool $preview null (since 0.95): outside every block, marked when the render context's purpose
     *                       is Preview; inside a block, as the block was (so an explicit false holds for its children)
     */
    public function render(mixed $blocks, ?bool $preview = null): string
    {
        $preview = ($preview ?? ($this->depth === 0 && self::previewContext())) || $this->inPreview();
        if (is_string($blocks) && $blocks !== '') {
            $blocks = json_decode($blocks, true);
        }
        if (!is_array($blocks)) {
            return '';
        }
        // Each block's values in the render's locale, by its fields as a record's are, nested blocks
        // included (since 0.95). A blocks() call inside a block's template gets values its block's props
        // already hold in that locale, so they are not read as maps a second time (a translatable
        // object would be): only an object whose keys are all configured locales resolves there, as before.
        $blocks = $this->depth === 0
            ? $this->blocks->localized($blocks, $this->locale->locales(), $this->locale())
            : LocaleValue::resolveTree($blocks, $this->locale->locales(), $this->locale());

        $out = '';
        foreach ($blocks as $block) {
            if (is_array($block)) {
                $out .= $this->renderBlock($block, $preview);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $block
     * @param ?bool $preview null (since 0.96, was false): as render() reads it — outside every block, marked
     *                       when the render context's purpose is Preview; inside a block, as the block was;
     *                       false: not marked unless inside a marked block; true: marked
     */
    public function renderBlock(array $block, ?bool $preview = null): string
    {
        $preview = ($preview ?? ($this->depth === 0 && self::previewContext())) || $this->inPreview();
        $definition = $this->blocks->get((string) ($block['_block'] ?? ''));
        if ($definition === null || !$definition->isComponent || BlockLists::isHidden($block)) {
            return '';
        }
        if ($this->depth >= $this->maxDepth && !$this->notedDepth && $this->note !== null) {
            // Rendered as before 0.70 (no limit); the editor keeps max_depth for what it saves.
            $this->notedDepth = true;
            ($this->note)(sprintf(
                'Blocks are nested %d levels deep, deeper than max_depth (%d): block "%s" (%s). They render; the editor saves at most max_depth levels (config/blocks.php).',
                $this->depth + 1,
                $this->maxDepth,
                $definition->key,
                (string) ($block['_uid'] ?? ''),
            ));
        }

        // Values reach the block's template cleaned (rich text sanitized) and with a field its show_when
        // hides read as null (since 0.91.0), nested blocks included; the stored block is unchanged.
        // Since 0.101 the hidden blocks are left out of its lists (shownBlock()).
        $block = $this->cleaner->block($this->blocks->visibleBlock($this->blocks->shownBlock($block)));

        try {
            $component = $this->container->make($definition->class);
            // "key" gives each instance its own DOM id (two heroes on one page).
            $component->setProps([...$block, 'key' => (string) ($block['_uid'] ?? '')]);
        } catch (\Throwable) {
            // Could not be built (unresolvable dependency, bad data): skip this block,
            // never the page. Render-time errors are handled by the error boundary, except
            // an HttpException (since 0.63.2): that is the page's status (a block whose
            // record is gone should render an empty state instead of throwing a 404).
            // A page missing a block is not stored by the page cache.
            if (class_exists(\Preflow\Core\PageCache\PageCache::class) && $this->container->bound(\Preflow\Core\PageCache\PageCache::class)) {
                $this->container->get(\Preflow\Core\PageCache\PageCache::class)->refuse('block-error');
            }

            return '';
        }

        $this->depth++;
        try {
            if (!$preview) {
                return $this->renderer->render($component);
            }

            // Preview: mark the component's own root element (no extra wrapper, so
            // the page's layout and selectors behave exactly as on the public site).
            foreach ($this->previewMarks->attributes($definition, $block) as $name => $value) {
                $component->setRootAttribute($name, $value);
            }
            $this->previewDepth++;
            try {
                return $this->renderer->render($component);
            } finally {
                $this->previewDepth--;
            }
        } finally {
            $this->depth--;
        }
    }
}
