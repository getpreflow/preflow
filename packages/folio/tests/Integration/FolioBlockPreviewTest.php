<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Integration;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\Purpose;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\SystemClock;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\View\TemplateEngineInterface;

/**
 * folio_block(block) marks the block as blocks() does (0.96): without the argument, marked in a
 * Purpose::Preview render and not in a site render; false never marks. Twig and Blade alike.
 */
final class FolioBlockPreviewTest extends TestCase
{
    use PublishingScaffold;

    private const array HERO = ['_uid' => 'h1', '_block' => 'hero', 'headline' => ['en' => 'Hello', 'de' => 'Hallo']];

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
    }

    protected function tearDown(): void
    {
        Contexts::reset();
        $this->removeScaffold();
    }

    public function test_folio_block_marks_in_a_preview_render(): void
    {
        $this->write('page.twig', '<main>{{ folio_block(hero) }}</main>');
        $this->write('off.twig', '<main>{{ folio_block(hero, false) }}</main>');
        $this->assertMarks('page.twig', 'off.twig', 'Twig');
    }

    public function test_folio_block_marks_in_a_blade_preview_render(): void
    {
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Pub', 'debug' => 1, 'engine' => 'blade', 'key' => 'folio-integration-test-key-0123456789abcdef'];\n");
        $this->write('page.blade.php', '<main>@folio_block($hero)</main>');
        $this->write('off.blade.php', '<main>@folio_block($hero, false)</main>');
        $this->assertMarks('page.blade.php', 'off.blade.php', 'Blade');
    }

    private function assertMarks(string $page, string $off, string $engine): void
    {
        $app = $this->app();
        $site = RenderContext::fromRequest(new ServerRequest('GET', '/'), $app->site(), new SystemClock());
        $preview = $site->asVisitor()->public()->workingCopies()->capturing()->skippingWrites()->because(Purpose::Preview);
        $render = static fn (RenderContext $ctx, string $template): string => Contexts::run($ctx, static fn (): string => $app->container()->get(TemplateEngineInterface::class)->render($template, ['hero' => self::HERO]));

        $marked = $render($preview, $page);
        $this->assertStringContainsString('data-folio-block="h1"', $marked, "{$engine}: marked in a preview");
        $this->assertStringContainsString('Hello', $marked, "{$engine}: in the content locale");
        $this->assertStringNotContainsString('data-folio-block', $render($site, $page), "{$engine}: not in a site render");
        $this->assertStringNotContainsString('data-folio-block', $render($preview, $off), "{$engine}: false never marks");
    }
}
