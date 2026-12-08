<?php

declare(strict_types=1);

namespace Preflow\View\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "^0.50 || @dev" in require matches any version (@dev is anything), so only "conflict" keeps
 * Composer from pairing view with a core release that lacks what it relies on: core 0.49
 * (SessionMiddleware::WITHOUT_SESSION, which GeoMiddleware's internal renders set) and core 0.50
 * (binds SeoConfig, SeoContext, SeoSite and SchemaRegistry and runs SeoMiddleware), core 0.54
 * (InternalRender, which the SEO audit's PageRenderer marks its renders with; ErrorHandler's production
 * page for them; binds AuditRegistry and PageRenderer). The audit also relies on routing, media and
 * devtools 0.54 honouring that marker (no not-found entry or redirect hit, no image variant made, no
 * debug toolbar), so those older releases conflict too. GeoMiddleware and MarkdownConverter parse
 * pages with Dom\HTMLDocument, so view requires ext-dom. Core 0.60 adds RequestContext->request, which
 * PageResponder reads. Core 0.66 adds ProdErrorRenderer::title() and message(), which ErrorPageRenderer uses. Media 0.67 binds PdfImageSource, which view 0.67 reads for pdf_image by asset id, so an older media conflicts. Core 0.74 binds
 * Audits and drops mail queued during internal renders (the audit's steps in a web request rely on it).
 * Core 0.78 (Http\LocaleUrls), which SeoMiddleware's home detection reads. Core 0.81 (Context\RenderResult and
 * SkippedWrite): the audit's PageRenderer takes the app's internal Audit render and reports the writes it skipped,
 * and GEO's pages render through Application::render() (PageCacheMiddleware::SERVE_STORED for llms-full.txt).
 * Core 0.83: Geo\RenderScopes is gone, which core before 0.83 binds and runs around internal renders.
 * Core 0.104 (Http\ComponentPath), which GeoMiddleware asks whether a path is a component call.
 */
final class ComposerConstraintsTest extends TestCase
{
    public function test_requires_core_with_the_apis_it_calls_and_ext_dom(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        $this->assertSame('^0.104.0 || @dev', $composer['require']['preflow/core'] ?? null);
        $this->assertSame([
            'preflow/core' => '<0.104.0',
            'preflow/routing' => '<0.54',
            'preflow/media' => '<0.67',
            'preflow/devtools' => '<0.54',
        ], $composer['conflict'] ?? null);
        $this->assertSame('*', $composer['require']['ext-dom'] ?? null);
    }
}
